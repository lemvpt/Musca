<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\Favourites;
use Musca\SourceResolver;

App::boot(true);
$user = App::requireAuth();

$action = $_GET['action'] ?? 'list';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$favs = new Favourites(App::$pdo, (int)$user['id']);

// Every favourite of the signed-in user, newest first.
if ($action === 'list' && $method === 'GET') {
    App::jsonResponse(['ok' => true, 'items' => $favs->all()]);
}

// Save a playlist track as a favourite.
if ($action === 'add' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $fav = $favs->addFromPlaylistTrack((int)($body['track_id'] ?? 0));
    if ($fav === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Track not found'], 404);
    }
    App::jsonResponse(['ok' => true, 'item' => $fav]);
}

// Remove by favourite id, or by song (artist + title) from a playlist track or the player.
if ($action === 'remove' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $id = (int)($body['id'] ?? 0);
    $done = $id > 0
        ? $favs->remove($id)
        : $favs->removeByKey(Favourites::key((string)($body['artist'] ?? ''), (string)($body['title'] ?? '')));
    App::jsonResponse(['ok' => true, 'removed' => $done]);
}

// Find a playable source again for a favourite.
if ($action === 'resolve' && $method === 'POST') {
    App::requireCsrf();
    session_write_close();
    $body = App::readJsonBody();
    $fav = $favs->resolve((int)($body['id'] ?? 0), new SourceResolver(App::$pdo, App::$settings));
    App::jsonResponse($fav ? ['ok' => true, 'item' => $fav] : ['ok' => false, 'error' => 'No playable source found']);
}

if ($action === 'set_source' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    App::jsonResponse(['ok' => $favs->setSource((int)($body['id'] ?? 0), (string)($body['source_id'] ?? ''))]);
}

// All favourites as a CSV file.
if ($action === 'csv' && $method === 'GET') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="musca-favourites-' . gmdate('Y-m-d') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF"); // BOM so spreadsheet apps read UTF-8
    fputcsv($out, ['Added', 'Title', 'Artist', 'Album', 'Year', 'Duration', 'Source', 'Source URL'], ',', '"', '');
    // Spreadsheet apps run cells starting with = + - @ as formulas: prefix those with an apostrophe.
    $safe = static fn($v): string => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    foreach ($favs->all() as $f) {
        $d = (int)$f['duration_sec'];
        fputcsv($out, array_map($safe, [
            substr((string)$f['created_at'], 0, 10),
            $f['title'],
            $f['artist_name'],
            $f['album_name'] ?? '',
            $f['release_year'] ?? '',
            $d > 0 ? sprintf('%d:%02d', intdiv($d, 60), $d % 60) : '',
            $f['source_type'] ?? '',
            $f['source_url'] ?? '',
        ]), ',', '"', '');
    }
    fclose($out);
    exit;
}

App::jsonResponse(['ok' => false, 'error' => 'Unknown action'], 400);
