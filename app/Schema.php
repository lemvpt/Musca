<?php
declare(strict_types=1);

namespace Musca;

use PDO;

final class Schema
{
    public static function ensure(PDO $pdo, string $driver): void
    {
        $isSqlite = ($driver === 'sqlite');
        $idCol = $isSqlite
            ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
            : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $textType = $isSqlite ? 'TEXT' : 'MEDIUMTEXT';
        $varchar = static fn(int $len): string => $isSqlite ? 'TEXT' : "VARCHAR($len)";

        $statements = [
            "CREATE TABLE IF NOT EXISTS users (
                id $idCol,
                username {$varchar(64)} NOT NULL UNIQUE,
                password_hash {$varchar(255)} NOT NULL,
                role {$varchar(16)} NOT NULL DEFAULT 'user',
                is_active TINYINT NOT NULL DEFAULT 1,
                created_at {$varchar(32)} NOT NULL,
                last_login_at {$varchar(32)} NULL
            )",
            "CREATE TABLE IF NOT EXISTS settings (
                setting_key {$varchar(128)} NOT NULL PRIMARY KEY,
                setting_value $textType NOT NULL,
                is_secret TINYINT NOT NULL DEFAULT 0,
                updated_at {$varchar(32)} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS library_artists (
                id $idCol,
                jellyfin_id {$varchar(128)} NOT NULL UNIQUE,
                name {$varchar(255)} NOT NULL,
                normalized_name {$varchar(255)} NOT NULL,
                genres_json $textType NULL,
                musicbrainz_id {$varchar(64)} NULL,
                spotify_id {$varchar(64)} NULL,
                track_count INT NOT NULL DEFAULT 0,
                updated_at {$varchar(32)} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS library_tracks (
                id $idCol,
                jellyfin_id {$varchar(128)} NOT NULL UNIQUE,
                title {$varchar(255)} NOT NULL,
                artist_name {$varchar(255)} NOT NULL,
                normalized_artist {$varchar(255)} NOT NULL,
                normalized_title {$varchar(255)} NOT NULL,
                album_name {$varchar(255)} NULL,
                genres_json $textType NULL,
                duration_sec INT NOT NULL DEFAULT 0,
                production_year INT NULL,
                musicbrainz_track_id {$varchar(64)} NULL,
                musicbrainz_artist_id {$varchar(64)} NULL,
                updated_at {$varchar(32)} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS playlists (
                id $idCol,
                playlist_date {$varchar(16)} NOT NULL,
                title {$varchar(255)} NOT NULL,
                engine_used {$varchar(64)} NOT NULL,
                seeds_json $textType NULL,
                notes $textType NULL,
                created_at {$varchar(32)} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS playlist_tracks (
                id $idCol,
                playlist_id INT NOT NULL,
                position INT NOT NULL,
                title {$varchar(255)} NOT NULL,
                artist_name {$varchar(255)} NOT NULL,
                album_name {$varchar(255)} NULL,
                duration_sec INT NOT NULL DEFAULT 0,
                is_new_artist TINYINT NOT NULL DEFAULT 1,
                seed_artist {$varchar(255)} NULL,
                recommendation_reason {$varchar(255)} NULL,
                source_type {$varchar(32)} NULL,
                source_id {$varchar(128)} NULL,
                source_url {$varchar(512)} NULL,
                spotify_uri {$varchar(128)} NULL,
                artwork_url {$varchar(512)} NULL,
                resolved_at {$varchar(32)} NULL
            )",
            "CREATE TABLE IF NOT EXISTS sync_logs (
                id $idCol,
                sync_type {$varchar(32)} NOT NULL,
                status {$varchar(32)} NOT NULL,
                items_indexed INT NOT NULL DEFAULT 0,
                artists_indexed INT NOT NULL DEFAULT 0,
                message $textType NULL,
                started_at {$varchar(32)} NOT NULL,
                finished_at {$varchar(32)} NULL
            )",
            "CREATE TABLE IF NOT EXISTS service_log (
                id $idCol,
                service {$varchar(64)} NOT NULL,
                http_status INT NOT NULL DEFAULT 0,
                message {$varchar(320)} NOT NULL,
                host {$varchar(190)} NULL,
                path {$varchar(255)} NULL,
                hits INT NOT NULL DEFAULT 1,
                first_at {$varchar(32)} NOT NULL,
                last_at {$varchar(32)} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS unplayable_tracks (
                track_key {$varchar(255)} NOT NULL PRIMARY KEY,
                artist_name {$varchar(255)} NOT NULL,
                title {$varchar(255)} NOT NULL,
                reason {$varchar(255)} NULL,
                created_at {$varchar(32)} NOT NULL
            )",
            // Each user's favourite songs: a copy of the song (and where it plays), so it outlives its playlist.
            "CREATE TABLE IF NOT EXISTS favourites (
                id $idCol,
                user_id INT NOT NULL,
                track_key {$varchar(255)} NOT NULL,
                artist_name {$varchar(255)} NOT NULL,
                title {$varchar(255)} NOT NULL,
                album_name {$varchar(255)} NULL,
                release_year INT NULL,
                duration_sec INT NOT NULL DEFAULT 0,
                source_type {$varchar(32)} NULL,
                source_id {$varchar(128)} NULL,
                source_url {$varchar(512)} NULL,
                artwork_url {$varchar(512)} NULL,
                alt_sources $textType NULL,
                created_at {$varchar(32)} NOT NULL
            )",
            // User blacklist: kind 'track' (key artist::title), 'artist' (key = normalised artist, never recommended)
            // or 'seed' (key = normalised artist, never used as a seed). Never expires.
            "CREATE TABLE IF NOT EXISTS blacklist (
                item_key {$varchar(255)} NOT NULL PRIMARY KEY,
                kind {$varchar(16)} NOT NULL,
                artist_name {$varchar(255)} NOT NULL,
                title {$varchar(255)} NULL,
                created_at {$varchar(32)} NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS lastfm_artists (
                normalized_name {$varchar(255)} NOT NULL PRIMARY KEY,
                name {$varchar(255)} NOT NULL,
                playcount INT NOT NULL DEFAULT 0,
                rank_pos INT NOT NULL DEFAULT 0,
                musicbrainz_id {$varchar(64)} NULL,
                fetched_at {$varchar(32)} NOT NULL
            )",
            // "Remember me": the cookie holds selector:validator; only a hash of the validator is stored.
            "CREATE TABLE IF NOT EXISTS remember_tokens (
                selector {$varchar(32)} NOT NULL PRIMARY KEY,
                validator_hash {$varchar(64)} NOT NULL,
                user_id INT NOT NULL,
                expires_at INT NOT NULL,
                replaced_at INT NULL,
                created_at INT NOT NULL
            )",
            "CREATE TABLE IF NOT EXISTS login_attempts (
                ip_address {$varchar(64)} NOT NULL PRIMARY KEY,
                attempts INT NOT NULL DEFAULT 0,
                locked_until INT NOT NULL DEFAULT 0,
                updated_at INT NOT NULL
            )",
        ];

        foreach ($statements as $sql) {
            $pdo->exec($sql);
        }

        self::migratePlaylistHistory($pdo, $isSqlite);
        // The user's own keyboard shortcuts (action => key); NULL = the defaults.
        self::ensureColumn($pdo, $isSqlite, 'users', 'keymap_json', $textType . ' NULL');
        self::ensureColumn($pdo, $isSqlite, 'playlist_tracks', 'alt_sources', $textType . ' NULL');
        // Year of the album the track is on (from Deezer), shown beside the album name.
        self::ensureColumn($pdo, $isSqlite, 'playlist_tracks', 'release_year', 'INT NULL');
        // 1 once the album / year lookup ran for this track (found or not), so it isn't repeated.
        self::ensureColumn($pdo, $isSqlite, 'playlist_tracks', 'album_checked', "INT NOT NULL DEFAULT 0");
        // pending = waiting for the browser playback test, ok = played, unplayable = failed when played (kept, greyed out)
        self::ensureColumn($pdo, $isSqlite, 'playlist_tracks', 'play_state', $varchar(16) . " NOT NULL DEFAULT 'ok'");
        // Copy of the playlist in the connected YouTube account, for the YouTube Music app.
        self::ensureColumn($pdo, $isSqlite, 'playlists', 'yt_playlist_id', $varchar(64) . ' NULL');
        self::ensureColumn($pdo, $isSqlite, 'playlists', 'yt_synced_at', $varchar(32) . ' NULL');
        self::ensureColumn($pdo, $isSqlite, 'playlists', 'yt_lock', 'INT NULL');
        self::ensureColumn($pdo, $isSqlite, 'playlists', 'yt_create_at', 'INT NULL'); // when its YouTube copy was last asked for
        // Playlist number ("#07"), fixed when it is generated: deleting another playlist never changes it.
        self::ensureColumn($pdo, $isSqlite, 'playlists', 'number', 'INT NULL');
        // Older playlists get the number they were shown with (oldest = 1), once.
        if ((int)$pdo->query('SELECT COUNT(*) FROM playlists WHERE number IS NULL')->fetchColumn() > 0) {
            $next = (int)$pdo->query('SELECT COALESCE(MAX(number), 0) FROM playlists')->fetchColumn();
            $set = $pdo->prepare('UPDATE playlists SET number = :n WHERE id = :id');
            foreach ($pdo->query('SELECT id FROM playlists WHERE number IS NULL ORDER BY id ASC')->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                $set->execute([':n' => ++$next, ':id' => (int)$id]);
            }
        }

        // Helpful indexes (ignore if already created)
        $indexes = $isSqlite ? [
            'CREATE INDEX IF NOT EXISTS idx_playlists_date ON playlists(playlist_date)',
            'CREATE INDEX IF NOT EXISTS idx_lib_tracks_norm_artist ON library_tracks(normalized_artist)',
            'CREATE INDEX IF NOT EXISTS idx_lib_tracks_norm_title ON library_tracks(normalized_title)',
            'CREATE INDEX IF NOT EXISTS idx_lib_artists_norm ON library_artists(normalized_name)',
            'CREATE INDEX IF NOT EXISTS idx_playlist_tracks_pid ON playlist_tracks(playlist_id, position)',
            'CREATE INDEX IF NOT EXISTS idx_favourites_user ON favourites(user_id, track_key)',
        ] : [
            // MySQL 8 doesn't support CREATE INDEX IF NOT EXISTS uniformly across versions, check safely
        ];

        foreach ($indexes as $idxSql) {
            $pdo->exec($idxSql);
        }
    }

    private static function ensureColumn(PDO $pdo, bool $isSqlite, string $table, string $column, string $definition): void
    {
        try {
            if ($isSqlite) {
                foreach ($pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll() as $col) {
                    if (($col['name'] ?? '') === $column) {
                        return;
                    }
                }
            } else {
                $st = $pdo->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t AND COLUMN_NAME = :c');
                $st->execute([':t' => $table, ':c' => $column]);
                if ((int)$st->fetchColumn() > 0) {
                    return;
                }
            }
            $pdo->exec("ALTER TABLE $table ADD COLUMN $column $definition");
        } catch (\Throwable $e) {
            // Non-fatal: alternates are an optimisation.
        }
    }

    /**
     * Older installs declared playlists.playlist_date UNIQUE, so regenerating replaced the
     * day's playlist. History now keeps every generation: drop that constraint once.
     */
    private static function migratePlaylistHistory(PDO $pdo, bool $isSqlite): void
    {
        if ($isSqlite) {
            $hasUniqueDate = false;
            foreach ($pdo->query('PRAGMA index_list(playlists)')->fetchAll() as $idx) {
                if ((int)($idx['unique'] ?? 0) !== 1) {
                    continue;
                }
                $cols = $pdo->query('PRAGMA index_info(' . $pdo->quote((string)$idx['name']) . ')')->fetchAll();
                if (count($cols) === 1 && ($cols[0]['name'] ?? '') === 'playlist_date') {
                    $hasUniqueDate = true;
                    break;
                }
            }
            if (!$hasUniqueDate) {
                return;
            }
            $pdo->beginTransaction();
            try {
                $pdo->exec("CREATE TABLE playlists_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    playlist_date TEXT NOT NULL,
                    title TEXT NOT NULL,
                    engine_used TEXT NOT NULL,
                    seeds_json TEXT NULL,
                    notes TEXT NULL,
                    created_at TEXT NOT NULL
                )");
                $pdo->exec('INSERT INTO playlists_new (id, playlist_date, title, engine_used, seeds_json, notes, created_at)
                            SELECT id, playlist_date, title, engine_used, seeds_json, notes, created_at FROM playlists');
                $pdo->exec('DROP TABLE playlists');
                $pdo->exec('ALTER TABLE playlists_new RENAME TO playlists');
                $pdo->commit();
            } catch (\Throwable $e) {
                $pdo->rollBack();
            }
            return;
        }

        try {
            $st = $pdo->query("SELECT INDEX_NAME FROM information_schema.STATISTICS
                               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'playlists'
                                 AND COLUMN_NAME = 'playlist_date' AND NON_UNIQUE = 0");
            foreach ($st->fetchAll() as $row) {
                $pdo->exec('ALTER TABLE playlists DROP INDEX `' . str_replace('`', '', (string)$row['INDEX_NAME']) . '`');
            }
        } catch (\Throwable $e) {
            // Non-fatal: history falls back to one playlist per date.
        }
    }
}
