<?php
declare(strict_types=1);

namespace Musca;

use PDO;

final class RecommendationEngine
{
    private PDO $pdo;
    private SettingsRepo $settings;
    private SourceResolver $resolver;

    public function __construct(
        PDO $pdo,
        SettingsRepo $settings,
        SourceResolver $resolver
    ) {
        $this->pdo = $pdo;
        $this->settings = $settings;
        $this->resolver = $resolver;
    }

    public function getOrCreateDailyPlaylist(?string $date = null, bool $forceRegenerate = false): array
    {
        $date = $date ?: gmdate('Y-m-d');

        if (!$forceRegenerate) {
            $existing = $this->fetchPlaylistByDate($date);
            if ($existing !== null) {
                return $existing;
            }
        }

        return $this->generatePlaylist($date, $forceRegenerate);
    }

    public function fetchPlaylistByDate(string $date): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM playlists WHERE playlist_date = :d ORDER BY id DESC LIMIT 1');
        $stmt->execute([':d' => $date]);
        $playlist = $stmt->fetch();
        return $playlist ? $this->hydratePlaylist($playlist) : null;
    }

    public function fetchPlaylistById(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM playlists WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $playlist = $stmt->fetch();
        return $playlist ? $this->hydratePlaylist($playlist) : null;
    }

    public function fetchLatestPlaylist(): ?array
    {
        $playlist = $this->pdo->query('SELECT * FROM playlists ORDER BY id DESC LIMIT 1')->fetch();
        return $playlist ? $this->hydratePlaylist($playlist) : null;
    }

    private function hydratePlaylist(array $playlist): array
    {
        $tStmt = $this->pdo->prepare(
            'SELECT * FROM playlist_tracks WHERE playlist_id = :pid ORDER BY position ASC'
        );
        $tStmt->execute([':pid' => (int)$playlist['id']]);
        $playlist['tracks'] = $tStmt->fetchAll();
        // Seeds saved with the playlist, plus any that only show on its songs (older top-ups didn't save theirs).
        $seeds = json_decode((string)($playlist['seeds_json'] ?? '[]'), true) ?: [];
        $seen = [];
        foreach ($seeds as $sd) {
            $seen[App::normalizeText((string)$sd)] = true;
        }
        foreach ($playlist['tracks'] as $t) {
            $sd = trim((string)($t['seed_artist'] ?? ''));
            if ($sd !== '' && !isset($seen[App::normalizeText($sd)])) {
                $seen[App::normalizeText($sd)] = true;
                $seeds[] = $sd;
            }
        }
        $playlist['seeds'] = $seeds;
        $playlist['history_index'] = (int)($playlist['number'] ?? 0);
        return $playlist;
    }

    /** Every generated playlist, newest first, with the number it was given when generated. */
    public function listPlaylists(int $limit = 0): array
    {
        $sql = 'SELECT p.id, p.number AS history_index, p.playlist_date, p.title, p.engine_used, p.created_at,
                       (SELECT COUNT(*) FROM playlist_tracks pt WHERE pt.playlist_id = p.id AND pt.play_state = \'ok\') AS track_count
                FROM playlists p
                ORDER BY p.id DESC';
        if ($limit > 0) {
            $sql .= ' LIMIT ' . (int)$limit;
        }
        $rows = $this->pdo->query($sql)->fetchAll();
        foreach ($rows as &$r) {
            $r['history_index'] = (int)$r['history_index'];
        }
        unset($r);
        return $rows;
    }

    /**
     * The browser playback test found that an alternate video plays where the primary didn't:
     * switch the track to it. Only ids from the track's own alternates list are accepted.
     */
    public function switchToAlternate(int $trackId, string $videoId): ?array
    {
        $st = $this->pdo->prepare('SELECT * FROM playlist_tracks WHERE id = :id LIMIT 1');
        $st->execute([':id' => $trackId]);
        $track = $st->fetch();
        if (!$track) {
            return null;
        }
        $alts = json_decode((string)($track['alt_sources'] ?? ''), true) ?: [];
        $chosen = null;
        $rest = [];
        foreach ($alts as $a) {
            if ($chosen === null && ($a['id'] ?? '') === $videoId) {
                $chosen = $a;
            } else {
                $rest[] = $a;
            }
        }
        if ($chosen === null) {
            return null;
        }
        $type = ($chosen['t'] ?? 'youtube') === 'ytmusic' ? 'ytmusic' : 'youtube';
        $art = $track['artwork_url'];
        if (!$art || str_contains((string)$art, 'ytimg.com')) {
            $art = $chosen['art'] ?? $art;
        }
        $this->pdo->prepare(
            'UPDATE playlist_tracks SET source_type = :t, source_id = :sid, source_url = :u, artwork_url = :art, alt_sources = :alt WHERE id = :id'
        )->execute([
            ':t' => $type,
            ':sid' => $videoId,
            ':u' => SourceResolver::youtubeUrl($type, $videoId),
            ':art' => $art,
            ':alt' => $rest ? json_encode($rest, JSON_UNESCAPED_SLASHES) : null,
            ':id' => $trackId,
        ]);
        $st->execute([':id' => $trackId]);
        return $st->fetch() ?: null;
    }

    /**
     * Number for a new playlist: one more than every playlist ever created, deleted ones included,
     * so numbers only go up and are never reused. The count is kept in 'playlists_created'; the
     * highest playlist id and number also count, which covers playlists deleted before it existed.
     */
    private function nextPlaylistNumber(): int
    {
        $created = max(
            (int)$this->settings->get('playlists_created', '0'),
            (int)$this->settings->get('playlist_number_last', '0'),
            (int)$this->pdo->query('SELECT COALESCE(MAX(number), 0) FROM playlists')->fetchColumn(),
            (int)$this->pdo->query('SELECT COALESCE(MAX(id), 0) FROM playlists')->fetchColumn()
        );
        $this->settings->set('playlists_created', (string)($created + 1));
        return $created + 1;
    }

    /**
     * Delete a playlist and its tracks. Returns the deleted playlist's date, or null if not found.
     * Other playlists keep their numbers; the deleted number is never given out again (see nextPlaylistNumber).
     */
    public function deletePlaylist(int $id): ?string
    {
        $st = $this->pdo->prepare('SELECT playlist_date FROM playlists WHERE id = :id');
        $st->execute([':id' => $id]);
        $date = $st->fetchColumn();
        if ($date === false) {
            return null;
        }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('DELETE FROM playlist_tracks WHERE playlist_id = :id')->execute([':id' => $id]);
            $this->pdo->prepare('DELETE FROM playlists WHERE id = :id')->execute([':id' => $id]);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
        return (string)$date;
    }

    public static function trackKey(string $artist, string $title): string
    {
        return App::normalizeText($artist) . '::' . App::normalizeText($title);
    }

    public function markUnplayable(string $artist, string $title, string $reason): void
    {
        $key = self::trackKey($artist, $title);
        if ($key === '::') {
            return;
        }
        $this->pdo->prepare('DELETE FROM unplayable_tracks WHERE track_key = :k')->execute([':k' => $key]);
        $this->pdo->prepare(
            'INSERT INTO unplayable_tracks (track_key, artist_name, title, reason, created_at) VALUES (:k, :a, :t, :r, :c)'
        )->execute([
            ':k' => mb_substr($key, 0, 250),
            ':a' => mb_substr($artist, 0, 250),
            ':t' => mb_substr($title, 0, 250),
            ':r' => mb_substr($reason, 0, 250),
            ':c' => gmdate('c'),
        ]);
    }

    /** Tracks that failed playback in the last 30 days are not suggested again. */
    /**
     * Blacklist a playlist track ('track') or its artist ('artist'). Blacklisted tracks and artists are
     * never suggested again; matching tracks already in playlists are marked 'blocked' (shown disabled, skipped).
     * Returns the ids of the playlist tracks that were marked.
     */
    public function blacklist(int $trackId, string $scope): ?array
    {
        $st = $this->pdo->prepare('SELECT id, artist_name, title FROM playlist_tracks WHERE id = :id LIMIT 1');
        $st->execute([':id' => $trackId]);
        $row = $st->fetch();
        if (!$row) {
            return null;
        }
        return $this->blacklistByName((string)$row['artist_name'], (string)$row['title'], $scope);
    }

    /** Same as blacklist(), for a song known by name only (e.g. played from the favourites). */
    public function blacklistByName(string $artist, string $title, string $scope): ?array
    {
        if (App::normalizeText($artist) === '' || ($scope !== 'artist' && App::normalizeText($title) === '')) {
            return null;
        }
        $normArtist = App::normalizeText($artist);
        $isArtist = $scope === 'artist' && $normArtist !== '';
        $key = $isArtist ? 'artist:' . $normArtist : 'track:' . self::trackKey($artist, $title);

        $this->pdo->prepare('DELETE FROM blacklist WHERE item_key = :k')->execute([':k' => mb_substr($key, 0, 250)]);
        $this->pdo->prepare(
            'INSERT INTO blacklist (item_key, kind, artist_name, title, created_at) VALUES (:k, :kind, :a, :t, :c)'
        )->execute([
            ':k' => mb_substr($key, 0, 250),
            ':kind' => $isArtist ? 'artist' : 'track',
            ':a' => mb_substr($artist, 0, 250),
            ':t' => $isArtist ? null : mb_substr($title, 0, 250),
            ':c' => gmdate('c'),
        ]);

        // Mark every copy in every playlist (same track, or any track by the artist).
        $ids = [];
        $all = $this->pdo->query('SELECT id, artist_name, title FROM playlist_tracks');
        $trackKey = self::trackKey($artist, $title);
        foreach ($all as $t) {
            $na = App::normalizeText((string)$t['artist_name']);
            if ($isArtist ? $na === $normArtist : self::trackKey((string)$t['artist_name'], (string)$t['title']) === $trackKey) {
                $ids[] = (int)$t['id'];
            }
        }
        $upd = $this->pdo->prepare("UPDATE playlist_tracks SET play_state = 'blocked' WHERE id = :id");
        foreach ($ids as $id) {
            $upd->execute([':id' => $id]);
        }
        return $ids;
    }

    public function listBlacklist(): array
    {
        return $this->pdo->query(
            'SELECT item_key, kind, artist_name, title, created_at FROM blacklist ORDER BY created_at DESC'
        )->fetchAll();
    }

    /**
     * Remove a blacklist entry. Playlist tracks it disabled become playable again, unless another
     * entry still covers them (e.g. the track was disabled and its artist banned).
     */
    public function unblacklist(string $key): bool
    {
        $st = $this->pdo->prepare('DELETE FROM blacklist WHERE item_key = :k');
        $st->execute([':k' => $key]);
        if ($st->rowCount() === 0) {
            return false;
        }
        [$tracks, $artists] = $this->loadBlacklist();
        $upd = $this->pdo->prepare("UPDATE playlist_tracks SET play_state = 'ok' WHERE id = :id");
        foreach ($this->pdo->query("SELECT id, artist_name, title FROM playlist_tracks WHERE play_state = 'blocked'")->fetchAll() as $t) {
            $na = App::normalizeText((string)$t['artist_name']);
            if (!isset($artists[$na]) && !isset($tracks[self::trackKey((string)$t['artist_name'], (string)$t['title'])])) {
                $upd->execute([':id' => (int)$t['id']]);
            }
        }
        return true;
    }

    /** @return array{0: array<string,bool>, 1: array<string,bool>} blacklisted track keys, blacklisted artists */
    private function loadBlacklist(): array
    {
        $tracks = [];
        $artists = [];
        foreach ($this->pdo->query('SELECT item_key, kind FROM blacklist')->fetchAll() as $r) {
            $k = (string)$r['item_key'];
            if ($r['kind'] === 'artist') {
                $artists[substr($k, strlen('artist:'))] = true;
            } elseif ($r['kind'] === 'track') {
                $tracks[substr($k, strlen('track:'))] = true;
            }
        }
        return [$tracks, $artists];
    }

    /** Stop using an artist as a seed for future playlists. Returns the blacklist key, or null. */
    public function excludeSeed(string $name): ?string
    {
        $name = trim($name);
        $norm = App::normalizeText($name);
        if ($norm === '') {
            return null;
        }
        $key = mb_substr('seed:' . $norm, 0, 250);
        $this->pdo->prepare('DELETE FROM blacklist WHERE item_key = :k')->execute([':k' => $key]);
        $this->pdo->prepare(
            'INSERT INTO blacklist (item_key, kind, artist_name, title, created_at) VALUES (:k, :kind, :a, NULL, :c)'
        )->execute([':k' => $key, ':kind' => 'seed', ':a' => mb_substr($name, 0, 250), ':c' => gmdate('c')]);
        return $key;
    }

    /** Remove every blacklist entry; all disabled playlist tracks become playable again. */
    public function clearBlacklist(): int
    {
        $n = (int)$this->pdo->exec('DELETE FROM blacklist');
        $this->pdo->exec("UPDATE playlist_tracks SET play_state = 'ok' WHERE play_state = 'blocked'");
        return $n;
    }

    /** @return array<string,bool> normalised names of artists excluded as seeds */
    private function loadSeedBans(): array
    {
        $set = [];
        foreach ($this->pdo->query("SELECT item_key FROM blacklist WHERE kind = 'seed'")->fetchAll() as $r) {
            $set[substr((string)$r['item_key'], strlen('seed:'))] = true;
        }
        return $set;
    }

    private function loadUnplayableSet(): array
    {
        $st = $this->pdo->prepare('SELECT track_key FROM unplayable_tracks WHERE created_at >= :since');
        $st->execute([':since' => gmdate('c', time() - 30 * 86400)]);
        $set = [];
        foreach ($st->fetchAll() as $r) {
            $set[(string)$r['track_key']] = true;
        }
        return $set;
    }

    /**
     * Random songs from all playlists. A song that is in several playlists counts once; banned,
     * disabled and unplayable ones are left out.
     * @param int[] $queuedIds playlist track ids that must not come back
     * @param int[] $recentIds playlist track ids to avoid while there are others
     * @return array{tracks: array<int,array>, total: int}
     */
    public function shuffleTracks(int $count, array $queuedIds, array $recentIds): array
    {
        [$badTracks, $badArtists] = $this->loadBlacklist();
        $unplayable = $this->loadUnplayableSet();
        $queuedIds = array_fill_keys($queuedIds, true);
        $recentIds = array_fill_keys($recentIds, true);
        $queued = [];
        $recent = [];
        $songs = [];
        $rows = $this->pdo->query('SELECT id, artist_name, title, play_state FROM playlist_tracks')->fetchAll();
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $key = self::songKey((string)$r['artist_name'], (string)$r['title']);
            if (isset($queuedIds[$id])) {
                $queued[$key] = true;
            }
            if (isset($recentIds[$id])) {
                $recent[$key] = true;
            }
            $trackKey = self::trackKey((string)$r['artist_name'], (string)$r['title']);
            if ($r['play_state'] !== 'ok' || isset($badTracks[$trackKey]) || isset($unplayable[$trackKey])
                || isset($badArtists[App::normalizeText((string)$r['artist_name'])])) {
                continue;
            }
            $songs[$key] = $id;
        }
        $total = count($songs);
        $fresh = [];
        $again = [];
        foreach ($songs as $key => $id) {
            if (isset($queued[$key])) {
                continue;
            }
            if (isset($recent[$key])) {
                $again[] = $id;
            } else {
                $fresh[] = $id;
            }
        }
        shuffle($fresh);
        shuffle($again);
        $pick = array_slice(array_merge($fresh, $again), 0, $count);
        if (!$pick) {
            return ['tracks' => [], 'total' => $total];
        }
        $byId = [];
        $in = implode(',', $pick);
        foreach ($this->pdo->query(
            "SELECT t.*, p.number AS playlist_number FROM playlist_tracks t
             JOIN playlists p ON p.id = t.playlist_id WHERE t.id IN ($in)"
        )->fetchAll() as $t) {
            $byId[(int)$t['id']] = $t;
        }
        $tracks = [];
        foreach ($pick as $id) {
            if (isset($byId[$id])) {
                $tracks[] = $byId[$id];
            }
        }
        return ['tracks' => $tracks, 'total' => $total];
    }

    public function getLatestGeneratedAt(): ?string
    {
        $val = $this->pdo->query('SELECT created_at FROM playlists ORDER BY created_at DESC LIMIT 1')->fetchColumn();
        return $val ? (string)$val : null;
    }

    public function listAvailableDates(int $limit = 30): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT playlist_date, title, engine_used, created_at FROM playlists ORDER BY playlist_date DESC LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public function dailyLimit(): int
    {
        return max(5, min(40, (int)$this->settings->get('daily_track_count', '20')));
    }

    /**
     * Each web request must finish well inside Cloudflare's 100 s limit, so generation and every
     * top-up get this many seconds; the browser keeps calling top_up until the playlist is full.
     */
    public const STEP_BUDGET = 60;

    public function generatePlaylist(string $date, bool $replaceExisting = false): array
    {
        $limit = $this->dailyLimit();
        $res = $this->collectPlayable($limit, [], [], self::STEP_BUDGET);
        if (!empty($res['error'])) {
            return ['ok' => false, 'error' => $res['error']];
        }

        $engineLabel = $res['engines'] ? implode(' + ', $res['engines']) : 'Discovery Engine';
        $notes = $this->buildNotes($res, $limit);
        $now = gmdate('c');

        $this->pdo->beginTransaction();
        try {
            if ($replaceExisting) {
                $old = $this->pdo->prepare('SELECT id FROM playlists WHERE playlist_date = :d');
                $old->execute([':d' => $date]);
                foreach ($old->fetchAll() as $oldRow) {
                    $this->pdo->prepare('DELETE FROM playlist_tracks WHERE playlist_id = :pid')->execute([':pid' => (int)$oldRow['id']]);
                    $this->pdo->prepare('DELETE FROM playlists WHERE id = :pid')->execute([':pid' => (int)$oldRow['id']]);
                }
            }

            $number = $this->nextPlaylistNumber();
            $this->pdo->prepare(
                'INSERT INTO playlists (playlist_date, title, engine_used, seeds_json, notes, created_at, number)
                 VALUES (:d, :t, :e, :s, :n, :c, :num)'
            )->execute([
                ':num' => $number,
                ':d' => $date,
                ':t' => 'Daily Discovery — ' . $date,
                ':e' => mb_substr($engineLabel, 0, 64),
                ':s' => json_encode($res['seeds'], JSON_UNESCAPED_UNICODE),
                ':n' => $notes,
                ':c' => $now,
            ]);
            $playlistId = (int)$this->pdo->lastInsertId();
            $this->insertTracks($playlistId, $res['selected'], 1, $now);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            return ['ok' => false, 'error' => $e->getMessage()];
        }

        $playlist = $this->fetchPlaylistById($playlistId);
        return $playlist ? array_merge(['ok' => true, 'target_count' => $limit], $playlist) : ['ok' => false, 'error' => 'Failed to load generated playlist.'];
    }

    /**
     * Refills a playlist up to the configured size after tracks failed the in-browser playback test.
     */
    public function topUpPlaylist(int $playlistId): array
    {
        $playlist = $this->fetchPlaylistById($playlistId);
        if ($playlist === null) {
            return ['ok' => false, 'error' => 'Playlist not found.'];
        }
        $limit = $this->dailyLimit();
        $live = count(array_filter($playlist['tracks'], static fn($t) => !in_array($t['play_state'] ?? 'ok', ['unplayable', 'blocked'], true)));
        $need = $limit - $live;
        if ($need <= 0) {
            return array_merge(['ok' => true, 'added' => 0, 'target_count' => $limit], $playlist);
        }

        $keys = [];
        $artistCounts = [];
        $maxPos = 0;
        foreach ($playlist['tracks'] as $t) {
            $na = App::normalizeText((string)$t['artist_name']);
            $keys[$na . '::' . App::normalizeText((string)$t['title'])] = true;
            $artistCounts[$na] = ($artistCounts[$na] ?? 0) + 1;
            $maxPos = max($maxPos, (int)$t['position']);
        }

        $res = $this->collectPlayable($need, $keys, $artistCounts, self::STEP_BUDGET);
        if (!empty($res['error']) && empty($res['selected'])) {
            return array_merge(['ok' => true, 'added' => 0, 'target_count' => $limit, 'warning' => $res['error'], 'out_of_time' => $res['out_of_time'] ?? false], $playlist);
        }

        $this->insertTracks($playlistId, $res['selected'], $maxPos + 1, gmdate('c'));
        $this->addSeeds($playlistId, $res['seeds'] ?? []);
        $count = $live + count($res['selected']);
        $notes = $count < $limit ? ('Only ' . $count . ' of ' . $limit . ' playable tracks found') : null;
        $this->pdo->prepare('UPDATE playlists SET notes = :n WHERE id = :id')->execute([':n' => $notes, ':id' => $playlistId]);

        $playlist = $this->fetchPlaylistById($playlistId);
        return array_merge(['ok' => true, 'added' => count($res['selected']), 'target_count' => $limit, 'out_of_time' => $res['out_of_time'] ?? false], $playlist ?? []);
    }

    /** Add the seed artists a top-up used to the playlist's saved seeds (no duplicates). */
    private function addSeeds(int $playlistId, array $newSeeds): void
    {
        if (!$newSeeds) {
            return;
        }
        $st = $this->pdo->prepare('SELECT seeds_json FROM playlists WHERE id = :id');
        $st->execute([':id' => $playlistId]);
        $seeds = json_decode((string)$st->fetchColumn(), true) ?: [];
        $seen = [];
        foreach ($seeds as $sd) {
            $seen[App::normalizeText((string)$sd)] = true;
        }
        foreach ($newSeeds as $sd) {
            $k = App::normalizeText((string)$sd);
            if ($k !== '' && !isset($seen[$k])) {
                $seen[$k] = true;
                $seeds[] = (string)$sd;
            }
        }
        $this->pdo->prepare('UPDATE playlists SET seeds_json = :s WHERE id = :id')->execute([
            ':s' => json_encode($seeds, JSON_UNESCAPED_UNICODE),
            ':id' => $playlistId,
        ]);
    }

    /**
     * Results of the browser playback test for newly added tracks: tracks that played become
     * part of the playlist, tracks that failed are dropped (and blocklisted when the player refused them).
     *
     * @param int[] $okIds
     * @param array<int, array{id:int, reason?:string, blocklist?:bool}> $failed
     */
    public function applyVerification(int $playlistId, array $okIds, array $failed): void
    {
        $ok = $this->pdo->prepare("UPDATE playlist_tracks SET play_state = 'ok' WHERE id = :id AND playlist_id = :pid AND play_state = 'pending'");
        foreach ($okIds as $id) {
            $ok->execute([':id' => (int)$id, ':pid' => $playlistId]);
        }
        $get = $this->pdo->prepare("SELECT artist_name, title FROM playlist_tracks WHERE id = :id AND playlist_id = :pid AND play_state = 'pending'");
        $del = $this->pdo->prepare('DELETE FROM playlist_tracks WHERE id = :id AND playlist_id = :pid');
        foreach ($failed as $f) {
            $id = (int)($f['id'] ?? 0);
            $get->execute([':id' => $id, ':pid' => $playlistId]);
            $row = $get->fetch();
            if (!$row) {
                continue;
            }
            if (!empty($f['blocklist'])) {
                $this->markUnplayable((string)$row['artist_name'], (string)$row['title'],
                    mb_substr(trim((string)($f['reason'] ?? 'Failed playback test')), 0, 120));
            }
            $del->execute([':id' => $id, ':pid' => $playlistId]);
        }
        $pos = $this->pdo->prepare('SELECT id FROM playlist_tracks WHERE playlist_id = :pid ORDER BY position ASC');
        $pos->execute([':pid' => $playlistId]);
        $upd = $this->pdo->prepare('UPDATE playlist_tracks SET position = :p WHERE id = :id');
        foreach ($pos->fetchAll(PDO::FETCH_COLUMN) as $i => $id) {
            $upd->execute([':p' => $i + 1, ':id' => (int)$id]);
        }
    }

    private function buildNotes(array $res, int $limit): ?string
    {
        $notes = [];
        if ($res['service_errors'] >= 5) {
            $notes[] = 'Source lookup stopped early (YouTube quota or connectivity)';
        }
        if (count($res['selected']) < $limit) {
            $notes[] = 'Only ' . count($res['selected']) . ' of ' . $limit . ' playable tracks found';
        }
        return $notes ? implode(' | ', $notes) : null;
    }

    private function insertTracks(int $playlistId, array $tracks, int $startPos, string $now): void
    {
        $insTr = $this->pdo->prepare(
            'INSERT INTO playlist_tracks
                (playlist_id, position, title, artist_name, album_name, duration_sec, is_new_artist, seed_artist, recommendation_reason, source_type, source_id, source_url, spotify_uri, artwork_url, alt_sources, resolved_at, play_state)
             VALUES
                (:pid, :pos, :title, :artist, :album, :dur, :new_a, :seed, :reason, :stype, :sid, :surl, :sp, :art, :alt, :res, \'pending\')'
        );
        foreach (array_values($tracks) as $idx => $tr) {
            $insTr->execute([
                ':pid' => $playlistId,
                ':pos' => $startPos + $idx,
                ':title' => mb_substr((string)$tr['title'], 0, 250),
                ':artist' => mb_substr((string)$tr['artist_name'], 0, 250),
                ':album' => !empty($tr['album_name']) ? mb_substr((string)$tr['album_name'], 0, 250) : null,
                ':dur' => (int)($tr['duration_sec'] ?? 0),
                ':new_a' => (int)($tr['is_new_artist'] ?? 1),
                ':seed' => $tr['seed_artist'] ?? null,
                ':reason' => $tr['reason'] ?? null,
                ':stype' => $tr['source_type'],
                ':sid' => $tr['source_id'],
                ':surl' => $tr['source_url'],
                ':sp' => $tr['spotify_uri'],
                ':art' => $tr['artwork_url'],
                ':alt' => !empty($tr['alt_sources']) ? json_encode($tr['alt_sources'], JSON_UNESCAPED_SLASHES) : null,
                ':res' => $now,
            ]);
        }
    }

    /**
     * Gathers candidates from the discovery engines and keeps only tracks with a source that passes
     * the server-side playback check, until $need tracks are found (or time / candidates run out).
     */
    private function collectPlayable(int $need, array $excludeKeys, array $artistCounts, int $timeBudget = self::STEP_BUDGET): array
    {
        $out = ['selected' => [], 'engines' => [], 'seeds' => [], 'skipped' => 0, 'service_errors' => 0, 'error' => null];
        $excludeKnownArtists = ($this->settings->get('exclude_known_artists', '1') === '1');
        $mode = $this->settings->get('discovery_mode', 'auto');
        $startedAt = time();

        (new LastFm($this->pdo, $this->settings))->refreshIfStale();
        $seedArtists = $this->pickSeedArtists(5);
        if (count($seedArtists) === 0) {
            $out['error'] = 'Your Jellyfin library index is empty. Sync your Jellyfin music library first.';
            return $out;
        }
        if (!$this->resolver->hasPlayableSourceConfigured()) {
            $out['error'] = 'No playback source configured. Add a YouTube Data API v3 key (or a ytmusicapi bridge) in Settings so tracks can be tested for playback.';
            return $out;
        }

        $knownArtists = $this->loadKnownArtistsSet();
        $knownTracks = $this->loadKnownTracksSet();
        $unplayable = $this->loadUnplayableSet();
        [$bannedTracks, $bannedArtists] = $this->loadBlacklist();
        // Songs already in any playlist (by name, ignoring version tags, and by video) are never repeated.
        [$usedSongs, $usedVideos] = $this->loadUsedSongs();

        $engines = [];
        $lastfmKey = $this->settings->get('lastfm_api_key');
        if (($mode === 'auto' || $mode === 'lastfm') && $lastfmKey !== '') {
            $engines['Last.fm Similarity'] = fn(array $seeds, int $n): array => $this->recommendViaLastFm($lastfmKey, $seeds, $n);
        }
        if ($mode === 'auto' || $mode === 'deezer') {
            $engines['Deezer Related Artists'] = fn(array $seeds, int $n): array => $this->recommendViaDeezer($seeds, $n);
        }
        if ($mode === 'auto' || $mode === 'open') {
            $engines['ListenBrainz / MusicBrainz'] = fn(array $seeds, int $n): array => $this->recommendViaOpenMusic($seeds, $n);
        }

        $selected = [];
        $attempted = $excludeKeys;  // track keys already in the playlist or already verified
        $pool = [];
        $enginesUsed = [];
        $skipped = 0;
        $serviceErrors = 0;
        $timeLeft = static fn(): bool => (time() - $startedAt) < $timeBudget;

        $fill = function (array $candidates, bool $strict) use (
            &$selected, &$attempted, &$artistCounts, &$skipped, &$serviceErrors, &$usedVideos, $need, $excludeKnownArtists,
            $knownArtists, $knownTracks, $unplayable, $bannedTracks, $bannedArtists, $usedSongs, $timeLeft
        ): void {
            foreach ($candidates as $cand) {
                if (count($selected) >= $need || !$timeLeft() || $serviceErrors >= 5) {
                    return;
                }
                $normArtist = App::normalizeText((string)($cand['artist_name'] ?? ''));
                $normTitle = App::normalizeText((string)($cand['title'] ?? ''));
                if ($normArtist === '' || $normTitle === '') {
                    continue;
                }
                $trackKey = $normArtist . '::' . $normTitle;
                if (isset($attempted[$trackKey]) || isset($knownTracks[$trackKey]) || isset($unplayable[$trackKey])
                    || isset($bannedTracks[$trackKey]) || isset($bannedArtists[$normArtist])
                    || isset($usedSongs[self::songKey((string)$cand['artist_name'], (string)$cand['title'])])) {
                    continue;
                }
                if ($strict && $excludeKnownArtists && isset($knownArtists[$normArtist])) {
                    continue;
                }
                if (($artistCounts[$normArtist] ?? 0) >= 2) {
                    continue;
                }

                $attempted[$trackKey] = true;
                $resolved = $this->resolver->resolvePlayable($cand);
                if ($resolved === null) {
                    if ($this->resolver->lastFailure === 'service_error') {
                        // Source lookup itself failed: retry this track another day, don't blocklist it.
                        $serviceErrors++;
                        unset($attempted[$trackKey]);
                        continue;
                    }
                    $serviceErrors = 0;
                    $skipped++;
                    $reason = $this->resolver->lastFailure === 'unplayable'
                        ? 'Failed playback check at generation'
                        : 'No source found at generation';
                    $this->markUnplayable((string)$cand['artist_name'], (string)$cand['title'], $reason);
                    continue;
                }
                $serviceErrors = 0;
                $videoId = (string)($resolved['source_id'] ?? '');
                if ($videoId !== '' && isset($usedVideos[$videoId])) {
                    continue;  // same recording as a song in an earlier playlist
                }
                if ($videoId !== '') {
                    $usedVideos[$videoId] = true;
                }

                $cand['is_new_artist'] = isset($knownArtists[$normArtist]) ? 0 : 1;
                $cand['source_type'] = $resolved['source_type'];
                $cand['source_id'] = $resolved['source_id'];
                $cand['source_url'] = $resolved['source_url'];
                $cand['spotify_uri'] = $resolved['spotify_uri'];
                $cand['artwork_url'] = $resolved['artwork_url'] ?? ($cand['artwork_url'] ?? null);
                $cand['alt_sources'] = $resolved['alt_sources'] ?? [];
                // Last.fm's top tracks carry no length: use the video's, else ask Deezer.
                if ((int)($resolved['duration_sec'] ?? 0) > 0) {
                    $cand['duration_sec'] = (int)$resolved['duration_sec'];
                } elseif ((int)($cand['duration_sec'] ?? 0) <= 0) {
                    $cand['duration_sec'] = $this->resolver->lookupSeconds((string)$cand['artist_name'], (string)$cand['title']);
                }
                $artistCounts[$normArtist] = ($artistCounts[$normArtist] ?? 0) + 1;
                $selected[] = $cand;
            }
        };

        // Up to 3 rounds with fresh seed artists until enough playable tracks are found.
        $usedSeeds = [];
        for ($round = 0; $round < 3 && count($selected) < $need && $timeLeft() && $serviceErrors < 5; $round++) {
            $seeds = $round === 0 ? $seedArtists : $this->pickSeedArtists(5, $usedSeeds);
            if (!$seeds) {
                break;
            }
            foreach ($seeds as $sd) {
                $usedSeeds[(string)$sd['name']] = true;
            }
            foreach ($engines as $label => $fetch) {
                if (count($selected) >= $need || !$timeLeft() || $serviceErrors >= 5) {
                    break;
                }
                $cands = $fetch($seeds, max(10, ($need - count($selected)) * 3));
                if (!$cands) {
                    continue;
                }
                $enginesUsed[$label] = true;
                $pool = array_merge($pool, $cands);
                $fill($cands, true);
            }
        }

        // Relaxed pass: allow new songs by artists already in Jellyfin if still short.
        if (count($selected) < $need && $excludeKnownArtists && $timeLeft() && $serviceErrors < 5) {
            $fill($pool, false);
        }

        $out['selected'] = $selected;
        $out['engines'] = array_keys($enginesUsed);
        $out['seeds'] = array_map('strval', array_keys($usedSeeds));
        $out['skipped'] = $skipped;
        $out['service_errors'] = $serviceErrors;
        $out['out_of_time'] = !$timeLeft();

        if (!$selected) {
            $out['error'] = $serviceErrors >= 5
                ? 'The playback source lookup keeps failing (YouTube API key invalid or daily quota exhausted?). Try again later.'
                : 'Could not find any playable recommendations. Check internet connectivity, the YouTube API key or Last.fm settings.';
        }
        return $out;
    }

    private function recommendViaLastFm(string $apiKey, array $seedArtists, int $limit): array
    {
        $similarArtists = [];
        foreach ($seedArtists as $seed) {
            $url = 'https://ws.audioscrobbler.com/2.0/?' . http_build_query([
                'method' => 'artist.getSimilar',
                'artist' => $seed['name'],
                'api_key' => $apiKey,
                'format' => 'json',
                'limit' => 6,
            ]);
            $res = HttpClient::getJson($url, [], 10);
            $list = $res['json']['similarartists']['artist'] ?? [];
            if (is_array($list)) {
                foreach ($list as $sim) {
                    if (!empty($sim['name'])) {
                        $similarArtists[] = [
                            'name' => (string)$sim['name'],
                            'seed' => $seed['name'],
                        ];
                    }
                }
            }
        }

        shuffle($similarArtists);
        $out = [];
        foreach (array_slice($similarArtists, 0, 14) as $sim) {
            $url = 'https://ws.audioscrobbler.com/2.0/?' . http_build_query([
                'method' => 'artist.getTopTracks',
                'artist' => $sim['name'],
                'api_key' => $apiKey,
                'format' => 'json',
                'limit' => 3,
            ]);
            $res = HttpClient::getJson($url, [], 10);
            $tracks = $res['json']['toptracks']['track'] ?? [];
            if (is_array($tracks)) {
                foreach ($tracks as $tr) {
                    if (!empty($tr['name'])) {
                        $out[] = [
                            'title' => (string)$tr['name'],
                            'artist_name' => $sim['name'],
                            'album_name' => null,
                            'duration_sec' => isset($tr['duration']) ? (int)$tr['duration'] : 0,
                            'spotify_uri' => null,
                            'artwork_url' => null,
                            'seed_artist' => $sim['seed'],
                            'reason' => 'Similar to ' . $sim['seed'] . ' (Last.fm)',
                        ];
                    }
                }
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private function recommendViaDeezer(array $seedArtists, int $limit): array
    {
        $relatedPool = [];
        foreach ($seedArtists as $seed) {
            $search = HttpClient::getJson(
                'https://api.deezer.com/search/artist?' . http_build_query(['q' => $seed['name'], 'limit' => 1]),
                [],
                8
            );
            $artistId = $search['json']['data'][0]['id'] ?? null;
            if (!$artistId) {
                continue;
            }
            $rel = HttpClient::getJson("https://api.deezer.com/artist/{$artistId}/related?limit=8", [], 8);
            foreach (($rel['json']['data'] ?? []) as $sim) {
                if (!empty($sim['id']) && !empty($sim['name'])) {
                    $relatedPool[] = [
                        'id' => (int)$sim['id'],
                        'name' => (string)$sim['name'],
                        'seed' => $seed['name'],
                    ];
                }
            }
        }

        shuffle($relatedPool);
        $out = [];
        foreach (array_slice($relatedPool, 0, 14) as $sim) {
            $top = HttpClient::getJson("https://api.deezer.com/artist/{$sim['id']}/top?limit=3", [], 8);
            foreach (($top['json']['data'] ?? []) as $tr) {
                if (empty($tr['title'])) {
                    continue;
                }
                $out[] = [
                    'title' => (string)$tr['title'],
                    'artist_name' => (string)($tr['artist']['name'] ?? $sim['name']),
                    'album_name' => $tr['album']['title'] ?? null,
                    'duration_sec' => (int)($tr['duration'] ?? 0),
                    'spotify_uri' => null,
                    'source_hint_url' => $tr['link'] ?? null,
                    'artwork_url' => $tr['album']['cover_big'] ?? ($tr['album']['cover_medium'] ?? null),
                    'seed_artist' => $sim['seed'],
                    'reason' => 'Similar to ' . $sim['seed'],
                ];
            }
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private function recommendViaOpenMusic(array $seedArtists, int $limit): array
    {
        $similarArtists = [];

        foreach (array_slice($seedArtists, 0, 3) as $seed) {
            $mbid = trim((string)($seed['musicbrainz_id'] ?? ''));
            if ($mbid === '') {
                $mbSearch = HttpClient::getJson(
                    'https://musicbrainz.org/ws/2/artist/?' . http_build_query([
                        'query' => 'artist:"' . str_replace('"', '', $seed['name']) . '"',
                        'fmt' => 'json',
                        'limit' => 1,
                    ]),
                    ['User-Agent' => 'Musca/1.0 (contact@localhost)'],
                    10
                );
                if (!empty($mbSearch['json']['artists'][0]['id'])) {
                    $mbid = (string)$mbSearch['json']['artists'][0]['id'];
                }
            }

            if ($mbid !== '') {
                $lbUrl = 'https://labs.api.listenbrainz.org/similar-artists/json?' . http_build_query([
                    'artist_mbids' => $mbid,
                    'algorithm' => 'session_based_days_7500_session_300_contribution_5_threshold_10_limit_100_filter_True_skip_30',
                ]);
                $lbRes = HttpClient::getJson($lbUrl, [], 10);
                if ($lbRes['status'] === 200 && is_array($lbRes['json'])) {
                    foreach (array_slice($lbRes['json'], 0, 8) as $sim) {
                        if (!empty($sim['name'])) {
                            $similarArtists[] = [
                                'name' => (string)$sim['name'],
                                'mbid' => $sim['artist_mbid'] ?? '',
                                'seed' => $seed['name'],
                            ];
                        }
                    }
                }
            }
        }

        if (count($similarArtists) === 0) {
            $genres = [];
            foreach ($seedArtists as $a) {
                $gList = json_decode((string)($a['genres_json'] ?? '[]'), true) ?: [];
                foreach ($gList as $g) {
                    $genres[] = (string)$g;
                }
            }
            $tag = $genres[0] ?? 'electronic';
            $mbTag = HttpClient::getJson(
                'https://musicbrainz.org/ws/2/artist/?' . http_build_query([
                    'query' => 'tag:"' . str_replace('"', '', strtolower($tag)) . '"',
                    'fmt' => 'json',
                    'limit' => 12,
                ]),
                ['User-Agent' => 'Musca/1.0 (contact@localhost)'],
                10
            );
            foreach (($mbTag['json']['artists'] ?? []) as $art) {
                if (!empty($art['name'])) {
                    $similarArtists[] = [
                        'name' => (string)$art['name'],
                        'mbid' => (string)($art['id'] ?? ''),
                        'seed' => $tag,
                    ];
                }
            }
        }

        shuffle($similarArtists);
        $out = [];
        foreach (array_slice($similarArtists, 0, 12) as $sim) {
            $query = !empty($sim['mbid'])
                ? ('arid:' . $sim['mbid'])
                : ('artist:"' . str_replace('"', '', $sim['name']) . '"');

            $recRes = HttpClient::getJson(
                'https://musicbrainz.org/ws/2/recording/?' . http_build_query([
                    'query' => $query,
                    'fmt' => 'json',
                    'limit' => 3,
                ]),
                ['User-Agent' => 'Musca/1.0 (contact@localhost)'],
                10
            );

            $recordings = $recRes['json']['recordings'] ?? [];
            if (is_array($recordings)) {
                foreach ($recordings as $rec) {
                    if (!empty($rec['title'])) {
                        $out[] = [
                            'title' => (string)$rec['title'],
                            'artist_name' => $sim['name'],
                            'album_name' => $rec['releases'][0]['title'] ?? null,
                            'duration_sec' => isset($rec['length']) ? (int)round($rec['length'] / 1000) : 0,
                            'spotify_uri' => null,
                            'artwork_url' => null,
                            'seed_artist' => $sim['seed'],
                            'reason' => 'Similar to ' . $sim['seed'] . ' (ListenBrainz/MB)',
                        ];
                    }
                }
            }

            if (count($out) >= $limit) {
                break;
            }
            usleep(350000);
        }

        return $out;
    }

    private function pickSeedArtists(int $count, array $exclude = []): array
    {
        // Last.fm bias: 50% or 100% of seeds come from the user's most played
        // artists (weighted by play count); the rest from the Jellyfin index.
        // Artists excluded as seeds: their normalised names join the exclude list.
        $exclude += $this->loadSeedBans();
        $lastfm = new LastFm($this->pdo, $this->settings);
        $bias = $lastfm->bias();
        $fromLastFm = [];
        if ($bias > 0) {
            // Fractional shares (e.g. 50% of 5) round up or down at random, so it averages out exactly.
            $share = $count * $bias / 100;
            $n = (int)floor($share) + ((mt_rand() / mt_getrandmax()) < ($share - floor($share)) ? 1 : 0);
            $fromLastFm = $lastfm->pickWeighted($n, $exclude);
            foreach ($fromLastFm as $a) {
                $exclude[(string)$a['name']] = true;
            }
        }
        $remaining = $count - count($fromLastFm);
        if ($remaining <= 0) {
            return $fromLastFm;
        }
        return array_merge($fromLastFm, $this->pickLibrarySeeds($remaining, $exclude));
    }

    private function pickLibrarySeeds(int $count, array $exclude = []): array
    {
        $rows = $this->pdo->query(
            'SELECT id, name, normalized_name, genres_json, musicbrainz_id, track_count
             FROM library_artists
             ORDER BY track_count DESC
             LIMIT 150'
        )->fetchAll();

        if ($exclude) {
            $rows = array_values(array_filter($rows, static fn(array $r): bool =>
                !isset($exclude[(string)$r['name']]) && !isset($exclude[(string)$r['normalized_name']])));
        }
        if (!$rows) {
            return [];
        }
        shuffle($rows);
        return array_slice($rows, 0, $count);
    }

    /**
     * Same song for repeat checks: artist plus title without version tags such as
     * "(Remastered 2011)", "[Live]" or "- Radio Edit".
     */
    public static function songKey(string $artist, string $title): string
    {
        $base = preg_replace('/\s*[\(\[][^\)\]]*[\)\]]/u', '', $title) ?? $title;
        $base = preg_replace('/\s+[-–—]\s+.*$/u', '', $base) ?? $base;
        $base = App::normalizeText($base);
        if ($base === '') {
            $base = App::normalizeText($title);
        }
        return App::normalizeText($artist) . '::' . $base;
    }

    /** @return array{0: array<string,bool>, 1: array<string,bool>} song keys and video ids used in any playlist */
    private function loadUsedSongs(): array
    {
        $songs = [];
        $videos = [];
        foreach ($this->pdo->query('SELECT artist_name, title, source_id FROM playlist_tracks') as $r) {
            $songs[self::songKey((string)$r['artist_name'], (string)$r['title'])] = true;
            if ((string)($r['source_id'] ?? '') !== '') {
                $videos[(string)$r['source_id']] = true;
            }
        }
        return [$songs, $videos];
    }

    private function loadKnownArtistsSet(): array
    {
        $rows = $this->pdo->query('SELECT normalized_name FROM library_artists')->fetchAll();
        $set = [];
        foreach ($rows as $r) {
            $set[(string)$r['normalized_name']] = true;
        }
        return $set;
    }

    private function loadKnownTracksSet(): array
    {
        $rows = $this->pdo->query('SELECT normalized_artist, normalized_title FROM library_tracks')->fetchAll();
        $set = [];
        foreach ($rows as $r) {
            $set[(string)$r['normalized_artist'] . '::' . (string)$r['normalized_title']] = true;
        }
        return $set;
    }
}
