<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\JellyfinClient;

App::boot(true);
App::requireAuth();

$action = $_GET['action'] ?? 'summary';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$jellyfin = new JellyfinClient(App::$pdo, App::$settings);

if ($action === 'summary' && $method === 'GET') {
    $q = trim((string)($_GET['q'] ?? ''));
    $tab = ($_GET['tab'] ?? 'artists') === 'tracks' ? 'tracks' : 'artists';
    $sort = ($_GET['sort'] ?? 'tracks') === 'plays' ? 'plays' : 'tracks';
    $lastfmCount = (int)App::$pdo->query('SELECT COUNT(*) FROM lastfm_artists')->fetchColumn();
    if ($lastfmCount === 0) {
        $sort = 'tracks';
    }
    // Most played (Last.fm) first, then artists with most songs.
    $artistOrder = $sort === 'plays'
        ? 'COALESCE(l.playcount, 0) DESC, a.track_count DESC, a.name ASC'
        : 'a.track_count DESC, a.name ASC';
    $page = max(1, (int)($_GET['page'] ?? 1));
    $perPage = 50;
    $offset = ($page - 1) * $perPage;

    $trackTotal = (int)App::$pdo->query('SELECT COUNT(*) FROM library_tracks')->fetchColumn();
    $artistTotal = (int)App::$pdo->query('SELECT COUNT(*) FROM library_artists')->fetchColumn();
    $lastSync = App::$settings->get('last_library_sync_at', '');
    $interval = (int)(App::$config['index_refresh_interval'] ?? 604800);
    $nextSync = $lastSync !== '' ? gmdate('c', strtotime($lastSync) + $interval) : null;

    $logs = App::$pdo->query(
        'SELECT id, sync_type, status, items_indexed, artists_indexed, message, started_at, finished_at
         FROM sync_logs ORDER BY id DESC LIMIT 10'
    )->fetchAll();

    $items = [];
    $filteredTotal = 0;

    if ($tab === 'artists') {
        if ($q !== '') {
            $like = '%' . mb_strtolower($q, 'UTF-8') . '%';
            $cnt = App::$pdo->prepare('SELECT COUNT(*) FROM library_artists WHERE LOWER(name) LIKE :q OR LOWER(genres_json) LIKE :q2');
            $cnt->execute([':q' => $like, ':q2' => $like]);
            $filteredTotal = (int)$cnt->fetchColumn();

            $st = App::$pdo->prepare(
                "SELECT a.id, a.name, a.genres_json, a.track_count, a.updated_at, COALESCE(l.playcount, 0) AS playcount
                 FROM library_artists a
                 LEFT JOIN lastfm_artists l ON l.normalized_name = a.normalized_name
                 WHERE LOWER(a.name) LIKE :q OR LOWER(a.genres_json) LIKE :q2
                 ORDER BY $artistOrder
                 LIMIT :lim OFFSET :off"
            );
            $st->bindValue(':q', $like);
            $st->bindValue(':q2', $like);
            $st->bindValue(':lim', $perPage, \PDO::PARAM_INT);
            $st->bindValue(':off', $offset, \PDO::PARAM_INT);
            $st->execute();
            $items = $st->fetchAll();
        } else {
            $filteredTotal = $artistTotal;
            $st = App::$pdo->prepare(
                "SELECT a.id, a.name, a.genres_json, a.track_count, a.updated_at, COALESCE(l.playcount, 0) AS playcount
                 FROM library_artists a
                 LEFT JOIN lastfm_artists l ON l.normalized_name = a.normalized_name
                 ORDER BY $artistOrder
                 LIMIT :lim OFFSET :off"
            );
            $st->bindValue(':lim', $perPage, \PDO::PARAM_INT);
            $st->bindValue(':off', $offset, \PDO::PARAM_INT);
            $st->execute();
            $items = $st->fetchAll();
        }
    } else {
        if ($q !== '') {
            $like = '%' . mb_strtolower($q, 'UTF-8') . '%';
            $cnt = App::$pdo->prepare('SELECT COUNT(*) FROM library_tracks WHERE LOWER(title) LIKE :q OR LOWER(artist_name) LIKE :q2 OR LOWER(album_name) LIKE :q3');
            $cnt->execute([':q' => $like, ':q2' => $like, ':q3' => $like]);
            $filteredTotal = (int)$cnt->fetchColumn();

            $st = App::$pdo->prepare(
                'SELECT id, title, artist_name, album_name, genres_json, duration_sec, production_year
                 FROM library_tracks
                 WHERE LOWER(title) LIKE :q OR LOWER(artist_name) LIKE :q2 OR LOWER(album_name) LIKE :q3
                 ORDER BY artist_name ASC, album_name ASC, title ASC
                 LIMIT :lim OFFSET :off'
            );
            $st->bindValue(':q', $like);
            $st->bindValue(':q2', $like);
            $st->bindValue(':q3', $like);
            $st->bindValue(':lim', $perPage, \PDO::PARAM_INT);
            $st->bindValue(':off', $offset, \PDO::PARAM_INT);
            $st->execute();
            $items = $st->fetchAll();
        } else {
            $filteredTotal = $trackTotal;
            $st = App::$pdo->prepare(
                'SELECT id, title, artist_name, album_name, genres_json, duration_sec, production_year
                 FROM library_tracks
                 ORDER BY artist_name ASC, album_name ASC, title ASC
                 LIMIT :lim OFFSET :off'
            );
            $st->bindValue(':lim', $perPage, \PDO::PARAM_INT);
            $st->bindValue(':off', $offset, \PDO::PARAM_INT);
            $st->execute();
            $items = $st->fetchAll();
        }
    }

    App::jsonResponse([
        'ok' => true,
        'stats' => [
            'tracks' => $trackTotal,
            'artists' => $artistTotal,
            'last_sync_at' => $lastSync ?: null,
            'next_sync_at' => $nextSync,
            'needs_weekly_sync' => $jellyfin->needsWeeklySync($interval),
            'lastfm_artists' => $lastfmCount,
        ],
        'sort' => $sort,
        'logs' => $logs,
        'tab' => $tab,
        'page' => $page,
        'per_page' => $perPage,
        'filtered_total' => $filteredTotal,
        'items' => $items,
    ]);
}

if ($action === 'logs' && $method === 'GET') {
    App::requireAdmin();
    $logs = App::$pdo->query(
        'SELECT id, sync_type, status, items_indexed, artists_indexed, message, started_at, finished_at
         FROM sync_logs ORDER BY id DESC LIMIT 50'
    )->fetchAll();
    App::jsonResponse(['ok' => true, 'logs' => $logs, 'errors' => \Musca\ServiceLog::recent(100)]);
}

// Clear the service errors and the sync log: everything, or entries older than a day.
if ($action === 'logs_clear' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $body = App::readJsonBody();
    if (($body['scope'] ?? '') === 'all') {
        $errors = App::$pdo->exec('DELETE FROM service_log');
        $syncs = App::$pdo->exec("DELETE FROM sync_logs WHERE status <> 'running'");
    } else {
        $cutoff = gmdate('c', time() - 86400);
        $e = App::$pdo->prepare('DELETE FROM service_log WHERE last_at < :c');
        $e->execute([':c' => $cutoff]);
        $s = App::$pdo->prepare("DELETE FROM sync_logs WHERE started_at < :c AND status <> 'running'");
        $s->execute([':c' => $cutoff]);
        $errors = $e->rowCount();
        $syncs = $s->rowCount();
    }
    App::jsonResponse(['ok' => true, 'removed' => (int)$errors + (int)$syncs]);
}

if ($action === 'history' && $method === 'GET') {
    $engine = new \Musca\RecommendationEngine(App::$pdo, App::$settings, new \Musca\SourceResolver(App::$pdo, App::$settings));
    App::jsonResponse([
        'ok' => true,
        'history' => $engine->listPlaylists(),
    ]);
}

// Every playlist with its tracks as one CSV file (tracks still waiting for the playback test are left out).
if ($action === 'history_csv' && $method === 'GET') {
    $rows = App::$pdo->query(
        "SELECT p.id AS playlist_id, p.playlist_date, p.created_at, p.engine_used,
                t.position, t.title, t.artist_name, t.album_name, t.duration_sec, t.is_new_artist,
                t.seed_artist, t.recommendation_reason, t.source_type, t.source_url, t.play_state
         FROM playlists p
         JOIN playlist_tracks t ON t.playlist_id = p.id
         WHERE t.play_state <> 'pending'
         ORDER BY p.id ASC, t.position ASC"
    );
    $numbers = [];
    foreach (App::$pdo->query('SELECT id FROM playlists ORDER BY id ASC')->fetchAll(\PDO::FETCH_COLUMN) as $i => $id) {
        $numbers[(int)$id] = $i + 1;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="musca-playlists-' . gmdate('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so spreadsheet apps read UTF-8
    fputcsv($out, ['Playlist', 'Date', 'Created', 'Engine', 'Position', 'Title', 'Artist', 'Album',
        'Duration', 'New artist', 'Seed artist', 'Reason', 'Source', 'Source URL', 'Playable'], ',', '"', '');
    // Spreadsheet apps run cells starting with = + - @ as formulas: prefix those with an apostrophe.
    $safe = static fn($v): string => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    foreach ($rows as $r) {
        $d = (int)$r['duration_sec'];
        fputcsv($out, array_map($safe, [
            $numbers[(int)$r['playlist_id']] ?? $r['playlist_id'],
            $r['playlist_date'],
            $r['created_at'],
            $r['engine_used'],
            $r['position'],
            $r['title'],
            $r['artist_name'],
            $r['album_name'] ?? '',
            $d > 0 ? sprintf('%d:%02d', intdiv($d, 60), $d % 60) : '',
            (int)$r['is_new_artist'] === 1 ? 'yes' : 'no',
            $r['seed_artist'] ?? '',
            $r['recommendation_reason'] ?? '',
            $r['source_type'] ?? '',
            $r['source_url'] ?? '',
            $r['play_state'] === 'unplayable' ? 'no' : ($r['play_state'] === 'blocked' ? 'blacklisted' : 'yes'),
        ]), ',', '"', '');
    }
    fclose($out);
    exit;
}

if ($action === 'sync' && $method === 'POST') {
    App::requireCsrf();
    @set_time_limit(300);
    $res = $jellyfin->syncLibrary();
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
