<?php
declare(strict_types=1);

namespace Musca;

use PDO;

/**
 * Last.fm listening profile: pulls a user's all-time top artists (with play
 * counts) through the official API and keeps them in `lastfm_artists`, keyed by
 * the same normalised name the Jellyfin index uses, so the two can be joined.
 */
final class LastFm
{
    private const API = 'https://ws.audioscrobbler.com/2.0/';
    private const PAGE_SIZE = 1000;  // API maximum per page
    private const MAX_PAGES = 3;     // up to 3,000 artists
    private const STALE_AFTER = 86400; // refresh at most once a day automatically

    private PDO $pdo;
    private SettingsRepo $settings;

    public function __construct(PDO $pdo, SettingsRepo $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
    }

    public function username(): string
    {
        return trim($this->settings->get('lastfm_username', ''));
    }

    /** Bias toward Last.fm top artists when picking seeds: 0-100 percent, in 10% steps. */
    public function bias(): int
    {
        $b = (int)$this->settings->get('lastfm_bias', '0');
        return max(0, min(100, (int)(round($b / 10) * 10)));
    }

    /** Time range for "most played": overall (all time), 12month (last year) or 1month (last month). */
    public function period(): string
    {
        $p = $this->settings->get('lastfm_period', 'overall');
        return in_array($p, ['overall', '12month', '1month'], true) ? $p : 'overall';
    }

    public function status(): array
    {
        return [
            'username' => $this->username(),
            'period' => $this->period(),
            'count' => (int)$this->pdo->query('SELECT COUNT(*) FROM lastfm_artists')->fetchColumn(),
            'synced_at' => $this->settings->get('lastfm_synced_at', '') ?: null,
            'has_key' => $this->settings->get('lastfm_api_key', '') !== '',
        ];
    }

    public function clear(): void
    {
        $this->pdo->exec('DELETE FROM lastfm_artists');
        $this->settings->set('lastfm_synced_at', '');
    }

    /** Fetch the user's top artists and replace the stored list. */
    public function sync(int $timeout = 20): array
    {
        $user = $this->username();
        if ($user === '') {
            return ['ok' => false, 'error' => 'Enter a Last.fm username first.'];
        }
        $key = $this->settings->get('lastfm_api_key', '');
        if ($key === '') {
            return ['ok' => false, 'error' => 'A Last.fm API key is needed to read listening history. Add one on this tab.'];
        }

        $rows = [];
        $rank = 0;
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $res = HttpClient::getJson(self::API . '?' . http_build_query([
                'method' => 'user.gettopartists',
                'user' => $user,
                'period' => $this->period(),
                'limit' => self::PAGE_SIZE,
                'page' => $page,
                'api_key' => $key,
                'format' => 'json',
            ]), [], $timeout);

            $json = $res['json'] ?? null;
            if (!is_array($json)) {
                return ['ok' => false, 'error' => 'Could not reach Last.fm' . ($res['error'] ? ': ' . $res['error'] : '.')];
            }
            if (isset($json['error'])) {
                $code = (int)$json['error'];
                $msg = match ($code) {
                    6 => 'Last.fm user "' . $user . '" was not found.',
                    10, 26 => 'The Last.fm API key was rejected.',
                    17 => 'This Last.fm profile hides its listening history.',
                    29 => 'Last.fm rate limit reached; try again in a minute.',
                    default => 'Last.fm error: ' . (string)($json['message'] ?? $code),
                };
                return ['ok' => false, 'error' => $msg];
            }

            $artists = $json['topartists']['artist'] ?? [];
            foreach ($artists as $a) {
                $name = trim((string)($a['name'] ?? ''));
                $norm = App::normalizeText($name);
                if ($name === '' || $norm === '' || isset($rows[$norm])) {
                    continue;
                }
                // Keep the key inside the row too: PHP turns numeric keys like "311" into integers.
                $rows[$norm] = [
                    'norm' => $norm,
                    'name' => $name,
                    'plays' => (int)($a['playcount'] ?? 0),
                    'rank' => ++$rank,
                    'mbid' => (string)($a['mbid'] ?? ''),
                ];
            }

            $totalPages = (int)($json['topartists']['@attr']['totalPages'] ?? 1);
            if ($page >= $totalPages || count($artists) < self::PAGE_SIZE) {
                break;
            }
        }

        $now = gmdate('c');
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('DELETE FROM lastfm_artists');
            $ins = $this->pdo->prepare(
                'INSERT INTO lastfm_artists (normalized_name, name, playcount, rank_pos, musicbrainz_id, fetched_at)
                 VALUES (:n, :name, :p, :r, :m, :t)'
            );
            foreach ($rows as $r) {
                $ins->execute([
                    ':n' => mb_substr((string)$r['norm'], 0, 250),
                    ':name' => mb_substr($r['name'], 0, 250),
                    ':p' => $r['plays'],
                    ':r' => $r['rank'],
                    ':m' => $r['mbid'] !== '' ? $r['mbid'] : null,
                    ':t' => $now,
                ]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            return ['ok' => false, 'error' => 'Could not store Last.fm data: ' . $e->getMessage()];
        }
        $this->settings->set('lastfm_synced_at', $now);

        return ['ok' => true, 'count' => count($rows)];
    }

    /** Re-sync quietly when a username is set and the data is over a day old. */
    public function refreshIfStale(): void
    {
        if ($this->username() === '' || $this->settings->get('lastfm_api_key', '') === '') {
            return;
        }
        $at = strtotime($this->settings->get('lastfm_synced_at', '')) ?: 0;
        if (time() - $at > self::STALE_AFTER) {
            $this->sync(10);
        }
    }

    /**
     * Pick up to $count seed artists from the top Last.fm artists, weighted by
     * play count (more plays = more likely), skipping names in $exclude.
     * Rows carry Jellyfin genres / MusicBrainz ids when the artist is in the index.
     */
    public function pickWeighted(int $count, array $exclude = []): array
    {
        if ($count <= 0) {
            return [];
        }
        $rows = $this->pdo->query(
            'SELECT l.name AS lf_name, l.playcount, l.musicbrainz_id AS lf_mbid,
                    a.name AS lib_name, a.genres_json, a.musicbrainz_id AS lib_mbid, a.track_count
             FROM lastfm_artists l
             LEFT JOIN library_artists a ON a.normalized_name = l.normalized_name
             ORDER BY l.rank_pos ASC
             LIMIT 150'
        )->fetchAll();

        $pool = [];
        foreach ($rows as $r) {
            $name = (string)($r['lib_name'] ?: $r['lf_name']);
            if (isset($exclude[$name]) || isset($exclude[App::normalizeText($name)])) {
                continue;
            }
            $pool[] = [
                'name' => $name,
                'genres_json' => $r['genres_json'] ?? '[]',
                'musicbrainz_id' => $r['lib_mbid'] ?: $r['lf_mbid'],
                'track_count' => (int)($r['track_count'] ?? 0),
                'weight' => max(1, (int)$r['playcount']),
            ];
        }

        $picked = [];
        while (count($picked) < $count && $pool) {
            $total = array_sum(array_column($pool, 'weight'));
            $hit = mt_rand(1, max(1, $total));
            foreach ($pool as $i => $p) {
                $hit -= $p['weight'];
                if ($hit <= 0) {
                    unset($p['weight']);
                    $picked[] = $p;
                    array_splice($pool, $i, 1);
                    break;
                }
            }
        }
        return $picked;
    }
}
