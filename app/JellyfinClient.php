<?php
declare(strict_types=1);

namespace Musca;

use PDO;
use Throwable;

final class JellyfinClient
{
    private PDO $pdo;
    private SettingsRepo $settings;

    public function __construct(PDO $pdo, SettingsRepo $settings)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
    }

    public function needsWeeklySync(int $intervalSeconds = 604800): bool
    {
        $last = $this->settings->get('last_library_sync_at', '');
        if ($last === '') {
            return true;
        }
        $ts = strtotime($last);
        if ($ts === false) {
            return true;
        }
        return (time() - $ts) >= $intervalSeconds;
    }

    private function normalizeBaseUrl(string $rawUrl): string
    {
        $url = rtrim(trim($rawUrl), '/');
        if (str_ends_with($url, '/web')) {
            $url = substr($url, 0, -4);
        }
        return rtrim($url, '/');
    }

    private function authHeaders(string $apiKey): array
    {
        $safeToken = str_replace(['"', "\r", "\n"], '', trim($apiKey));
        $authValue = sprintf(
            'MediaBrowser Client="Musca", Device="Web", DeviceId="musca-web", Version="1.0.0", Token="%s"',
            $safeToken
        );
        return [
            'Authorization' => $authValue,
            'X-Emby-Authorization' => $authValue,
            'X-Emby-Token' => $safeToken,
            'X-MediaBrowser-Token' => $safeToken,
        ];
    }

    /**
     * Queries Jellyfin using standard MediaBrowser Authorization headers,
     * falling back to ?api_key=... if a reverse proxy strips auth headers (HTTP 401).
     */
    private function jellyfinGet(string $baseUrl, string $path, array $query, string $apiKey, int $timeout = 20): array
    {
        $path = '/' . ltrim($path, '/');
        $url = $baseUrl . $path . ($query ? ('?' . http_build_query($query)) : '');
        // A 401 here may only mean a proxy dropped the auth headers: the retry below decides.
        $res = HttpClient::quietly(fn() => HttpClient::getJson($url, $this->authHeaders($apiKey), $timeout));
        if ($res['status'] !== 401 && ServiceLog::isProblem($url, (int)$res['status'], $res['error'])) {
            ServiceLog::record($url, (int)$res['status'], $res['error'], $res['json']);
        }

        if ($res['status'] === 401) {
            $queryWithKey = array_merge($query, ['api_key' => trim($apiKey)]);
            $fallbackUrl = $baseUrl . $path . '?' . http_build_query($queryWithKey);
            $res = HttpClient::getJson($fallbackUrl, ['Accept' => 'application/json'], $timeout);
        }

        return $res;
    }

    private function resolveDefaultUserId(string $baseUrl, string $apiKey): string
    {
        $res = $this->jellyfinGet($baseUrl, '/Users', [], $apiKey, 15);
        if ($res['status'] === 200 && is_array($res['json'])) {
            foreach ($res['json'] as $u) {
                if (!empty($u['Id']) && !empty($u['Policy']['IsAdministrator'])) {
                    return (string)$u['Id'];
                }
            }
            if (!empty($res['json'][0]['Id'])) {
                return (string)$res['json'][0]['Id'];
            }
        }
        return '';
    }

    /** Configured server URL (normalised) and API key, for diagnostics. */
    public function configured(): array
    {
        return [
            'url' => $this->normalizeBaseUrl($this->settings->get('jellyfin_url')),
            'key' => trim($this->settings->get('jellyfin_api_key')),
        ];
    }

    /** Authenticated GET against the configured server (diagnostics). */
    public function apiGet(string $path, array $query = [], int $timeout = 12): array
    {
        $c = $this->configured();
        return $this->jellyfinGet($c['url'], $path, $query, $c['key'], $timeout);
    }

    public function defaultUserId(): string
    {
        $c = $this->configured();
        return $this->resolveDefaultUserId($c['url'], $c['key']);
    }

    public function testConnection(): array
    {
        $baseUrl = $this->normalizeBaseUrl($this->settings->get('jellyfin_url'));
        $apiKey = trim($this->settings->get('jellyfin_api_key'));

        if ($baseUrl === '' || $apiKey === '') {
            return ['ok' => false, 'error' => 'Jellyfin Server URL and API Key are required.'];
        }

        $res = $this->jellyfinGet($baseUrl, '/System/Info', [], $apiKey, 15);

        if ($res['status'] !== 200 || !is_array($res['json'])) {
            $detail = $res['error'] ?: ('HTTP ' . $res['status']);
            return ['ok' => false, 'error' => 'Jellyfin connection failed: ' . $detail];
        }

        return [
            'ok' => true,
            'server_name' => $res['json']['ServerName'] ?? 'Jellyfin',
            'version' => $res['json']['Version'] ?? '',
        ];
    }

    public function syncLibrary(): array
    {
        $baseUrl = $this->normalizeBaseUrl($this->settings->get('jellyfin_url'));
        $apiKey = trim($this->settings->get('jellyfin_api_key'));
        $userId = trim($this->settings->get('jellyfin_user_id'));
        $libraryId = trim($this->settings->get('jellyfin_library_id'));

        if ($baseUrl === '' || $apiKey === '') {
            return ['ok' => false, 'error' => 'Jellyfin URL and API key must be configured first.'];
        }

        $startedAt = gmdate('c');
        $this->pdo->prepare(
            'INSERT INTO sync_logs (sync_type, status, started_at, message) VALUES (:t, :s, :st, :m)'
        )->execute([
            ':t' => 'jellyfin_library',
            ':s' => 'running',
            ':st' => $startedAt,
            ':m' => 'Indexing Jellyfin audio collection...',
        ]);
        $logId = (int)$this->pdo->lastInsertId();

        try {
            // If no User ID is configured, try resolving a user ID (required by some Jellyfin 10.10+ / user-scoped API setups)
            if ($userId === '') {
                $userId = $this->resolveDefaultUserId($baseUrl, $apiKey);
            }

            $startIndex = 0;
            $limit = 500;
            $totalFetched = 0;
            $seenIds = [];
            $artistBuckets = [];
            $now = gmdate('c');

            $upsertTrack = $this->pdo->prepare(
                'INSERT INTO library_tracks
                    (jellyfin_id, title, artist_name, normalized_artist, normalized_title, album_name, genres_json, duration_sec, production_year, musicbrainz_track_id, musicbrainz_artist_id, updated_at)
                 VALUES
                    (:jid, :title, :artist, :na, :nt, :album, :genres, :dur, :yr, :mb_t, :mb_a, :upd)
                 ON CONFLICT(jellyfin_id) DO UPDATE SET
                    title = excluded.title,
                    artist_name = excluded.artist_name,
                    normalized_artist = excluded.normalized_artist,
                    normalized_title = excluded.normalized_title,
                    album_name = excluded.album_name,
                    genres_json = excluded.genres_json,
                    duration_sec = excluded.duration_sec,
                    production_year = excluded.production_year,
                    musicbrainz_track_id = excluded.musicbrainz_track_id,
                    musicbrainz_artist_id = excluded.musicbrainz_artist_id,
                    updated_at = excluded.updated_at'
            );

            $isMysql = (Database::driver() === 'mysql');
            if ($isMysql) {
                $upsertTrack = $this->pdo->prepare(
                    'INSERT INTO library_tracks
                        (jellyfin_id, title, artist_name, normalized_artist, normalized_title, album_name, genres_json, duration_sec, production_year, musicbrainz_track_id, musicbrainz_artist_id, updated_at)
                     VALUES
                        (:jid, :title, :artist, :na, :nt, :album, :genres, :dur, :yr, :mb_t, :mb_a, :upd)
                     ON DUPLICATE KEY UPDATE
                        title = VALUES(title),
                        artist_name = VALUES(artist_name),
                        normalized_artist = VALUES(normalized_artist),
                        normalized_title = VALUES(normalized_title),
                        album_name = VALUES(album_name),
                        genres_json = VALUES(genres_json),
                        duration_sec = VALUES(duration_sec),
                        production_year = VALUES(production_year),
                        musicbrainz_track_id = VALUES(musicbrainz_track_id),
                        musicbrainz_artist_id = VALUES(musicbrainz_artist_id),
                        updated_at = VALUES(updated_at)'
                );
            }

            $this->pdo->beginTransaction();

            while (true) {
                $params = [
                    'IncludeItemTypes' => 'Audio',
                    'Recursive' => 'true',
                    'Fields' => 'Genres,Artists,AlbumArtist,ProviderIds,RunTimeTicks,ProductionYear',
                    'StartIndex' => $startIndex,
                    'Limit' => $limit,
                    'SortBy' => 'SortName',
                    'SortOrder' => 'Ascending',
                ];
                if ($userId !== '') {
                    $params['UserId'] = $userId;
                }
                if ($libraryId !== '') {
                    $params['ParentId'] = $libraryId;
                }

                $res = $this->jellyfinGet($baseUrl, '/Items', $params, $apiKey, 30);

                // Fallback for older Jellyfin versions if /Items?UserId=... returned 404/400
                if (($res['status'] === 404 || $res['status'] === 400) && $userId !== '') {
                    $legacyParams = $params;
                    unset($legacyParams['UserId']);
                    $res = $this->jellyfinGet($baseUrl, '/Users/' . rawurlencode($userId) . '/Items', $legacyParams, $apiKey, 30);
                }

                if ($res['status'] !== 200 || !is_array($res['json'])) {
                    $bodyHint = trim(strip_tags(substr((string)$res['body'], 0, 140)));
                    $detail = $res['error'] ?: ('HTTP ' . $res['status'] . ($bodyHint !== '' ? (' — ' . $bodyHint) : ''));
                    throw new \RuntimeException('Jellyfin API error: ' . $detail);
                }

                $items = $res['json']['Items'] ?? [];
                if (!is_array($items) || count($items) === 0) {
                    break;
                }

                foreach ($items as $item) {
                    $jid = (string)($item['Id'] ?? '');
                    $title = trim((string)($item['Name'] ?? ''));
                    if ($jid === '' || $title === '') {
                        continue;
                    }

                    $artists = $item['Artists'] ?? [];
                    $artistName = '';
                    if (is_array($artists) && count($artists) > 0) {
                        $artistName = trim((string)$artists[0]);
                    }
                    if ($artistName === '' && !empty($item['AlbumArtist'])) {
                        $artistName = trim((string)$item['AlbumArtist']);
                    }
                    if ($artistName === '') {
                        $artistName = 'Unknown Artist';
                    }

                    $albumName = trim((string)($item['Album'] ?? ''));
                    $genres = is_array($item['Genres'] ?? null) ? array_values(array_unique(array_filter($item['Genres']))) : [];
                    $ticks = (int)($item['RunTimeTicks'] ?? 0);
                    $durationSec = $ticks > 0 ? (int)round($ticks / 10000000) : 0;
                    $year = isset($item['ProductionYear']) ? (int)$item['ProductionYear'] : null;
                    $providers = is_array($item['ProviderIds'] ?? null) ? $item['ProviderIds'] : [];
                    $mbTrack = $providers['MusicBrainzTrack'] ?? ($providers['MusicBrainzReleaseTrack'] ?? null);
                    $mbArtist = $providers['MusicBrainzArtist'] ?? ($providers['MusicBrainzAlbumArtist'] ?? null);

                    $normArtist = App::normalizeText($artistName);
                    $normTitle = App::normalizeText($title);

                    $upsertTrack->execute([
                        ':jid' => $jid,
                        ':title' => mb_substr($title, 0, 250),
                        ':artist' => mb_substr($artistName, 0, 250),
                        ':na' => mb_substr($normArtist, 0, 250),
                        ':nt' => mb_substr($normTitle, 0, 250),
                        ':album' => $albumName !== '' ? mb_substr($albumName, 0, 250) : null,
                        ':genres' => json_encode($genres, JSON_UNESCAPED_UNICODE),
                        ':dur' => $durationSec,
                        ':yr' => $year,
                        ':mb_t' => $mbTrack ? (string)$mbTrack : null,
                        ':mb_a' => $mbArtist ? (string)$mbArtist : null,
                        ':upd' => $now,
                    ]);

                    $seenIds[$jid] = true;
                    $totalFetched++;

                    if ($normArtist !== '' && $normArtist !== 'unknown artist') {
                        $bucketKey = 'a:' . $normArtist;
                        if (!isset($artistBuckets[$bucketKey])) {
                            $artistBuckets[$bucketKey] = [
                                'name' => $artistName,
                                'norm' => $normArtist,
                                'genres' => [],
                                'mbid' => $mbArtist ? (string)$mbArtist : null,
                                'count' => 0,
                            ];
                        }
                        $artistBuckets[$bucketKey]['count']++;
                        if ($mbArtist && !$artistBuckets[$bucketKey]['mbid']) {
                            $artistBuckets[$bucketKey]['mbid'] = (string)$mbArtist;
                        }
                        foreach ($genres as $g) {
                            $artistBuckets[$bucketKey]['genres'][(string)$g] = true;
                        }
                    }
                }

                $totalRecordCount = (int)($res['json']['TotalRecordCount'] ?? 0);
                $startIndex += count($items);
                if ($startIndex >= $totalRecordCount || count($items) < $limit) {
                    break;
                }
            }

            if ($totalFetched > 0) {
                $existingRows = $this->pdo->query('SELECT id, jellyfin_id FROM library_tracks')->fetchAll();
                $delStmt = $this->pdo->prepare('DELETE FROM library_tracks WHERE id = :id');
                foreach ($existingRows as $row) {
                    if (!isset($seenIds[(string)$row['jellyfin_id']])) {
                        $delStmt->execute([':id' => (int)$row['id']]);
                    }
                }
            }

            $this->pdo->exec('DELETE FROM library_artists');
            $insArtist = $this->pdo->prepare(
                'INSERT INTO library_artists (jellyfin_id, name, normalized_name, genres_json, musicbrainz_id, track_count, updated_at)
                 VALUES (:jid, :name, :norm, :genres, :mbid, :cnt, :upd)'
            );
            foreach ($artistBuckets as $bucket) {
                $normStr = (string)$bucket['norm'];
                $insArtist->execute([
                    ':jid' => 'artist:' . sha1($normStr),
                    ':name' => mb_substr((string)$bucket['name'], 0, 250),
                    ':norm' => mb_substr($normStr, 0, 250),
                    ':genres' => json_encode(array_map('strval', array_keys($bucket['genres'])), JSON_UNESCAPED_UNICODE),
                    ':mbid' => $bucket['mbid'],
                    ':cnt' => $bucket['count'],
                    ':upd' => $now,
                ]);
            }

            $this->pdo->commit();

            $this->settings->set('last_library_sync_at', $now);
            $this->pdo->prepare(
                'UPDATE sync_logs SET status = :s, items_indexed = :i, artists_indexed = :a, message = :m, finished_at = :f WHERE id = :id'
            )->execute([
                ':s' => 'success',
                ':i' => $totalFetched,
                ':a' => count($artistBuckets),
                ':m' => "Indexed {$totalFetched} tracks across " . count($artistBuckets) . ' artists.',
                ':f' => gmdate('c'),
                ':id' => $logId,
            ]);

            return [
                'ok' => true,
                'tracks' => $totalFetched,
                'artists' => count($artistBuckets),
                'synced_at' => $now,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->pdo->prepare(
                'UPDATE sync_logs SET status = :s, message = :m, finished_at = :f WHERE id = :id'
            )->execute([
                ':s' => 'error',
                ':m' => $e->getMessage(),
                ':f' => gmdate('c'),
                ':id' => $logId,
            ]);
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
