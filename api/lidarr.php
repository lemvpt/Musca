<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\LidarrClient;

App::boot(true);
App::requireAdmin(); // adding to Lidarr changes the admin's own server

$action = $_GET['action'] ?? 'status';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$lidarr = new LidarrClient(App::$settings);

if ($action === 'status' && $method === 'GET') {
    App::jsonResponse(['ok' => true] + $lidarr->status());
}

if ($action === 'library' && $method === 'GET') {
    $res = $lidarr->libraryArtists();
    App::jsonResponse($res, $res['ok'] ? 200 : 502);
}

if ($action === 'add' && $method === 'POST') {
    App::requireCsrf();
    @set_time_limit(90);
    $body = App::readJsonBody();
    $res = $lidarr->addArtist(mb_substr((string)($body['artist'] ?? ''), 0, 255));
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
