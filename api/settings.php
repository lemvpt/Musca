<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\JellyfinClient;
use Musca\LastFm;
use Musca\LidarrClient;
use Musca\YouTubeAccount;

App::boot(true);

$action = $_GET['action'] ?? 'get';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'get' && $method === 'GET') {
    App::requireAdmin();
    $lastfm = new LastFm(App::$pdo, App::$settings);
    App::jsonResponse([
        'ok' => true,
        'settings' => App::$settings->getSafeForUi(),
        'lastfm' => $lastfm->status(),
        'youtube' => (new YouTubeAccount(App::$pdo, App::$settings))->status(),
    ]);
}

if ($action === 'save' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $body = App::readJsonBody();
    // Set by the server only.
    unset($body['lastfm_synced_at'], $body['youtube_refresh_token'], $body['youtube_refresh_token_clear'],
        $body['youtube_channel_title'], $body['youtube_oauth_error'], $body['youtube_export_since']);
    // Turning sending on: only playlists made from now on are sent automatically.
    if (($body['youtube_export_enabled'] ?? null) === '1' && App::$settings->get('youtube_export_enabled') !== '1') {
        App::$settings->set('youtube_export_since', gmdate('c'));
    }
    if (isset($body['lastfm_username'])) {
        $body['lastfm_username'] = preg_replace('/[^A-Za-z0-9_\-]/', '', (string)$body['lastfm_username']);
    }
    $lastfm = new LastFm(App::$pdo, App::$settings);
    $oldUser = $lastfm->username();
    $oldPeriod = $lastfm->period();
    App::$settings->saveFromPayload($body);
    $periodChanged = $lastfm->period() !== $oldPeriod;

    // A new Last.fm username (or a newly added key) loads that profile's top artists right away.
    $syncResult = null;
    $newUser = $lastfm->username();
    if ($newUser === '') {
        if ($oldUser !== '') {
            $lastfm->clear();
        }
    } elseif (strcasecmp($newUser, $oldUser) !== 0 || $periodChanged || $lastfm->status()['count'] === 0) {
        if (strcasecmp($newUser, $oldUser) !== 0) {
            $lastfm->clear();
        }
        $syncResult = $lastfm->sync();
    }

    App::jsonResponse([
        'ok' => true,
        'settings' => App::$settings->getSafeForUi(),
        'lastfm' => $lastfm->status(),
        'lastfm_sync' => $syncResult,
        'youtube' => (new YouTubeAccount(App::$pdo, App::$settings))->status(),
    ]);
}

if ($action === 'lastfm_sync' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $lastfm = new LastFm(App::$pdo, App::$settings);
    $res = $lastfm->sync();
    $res['lastfm'] = $lastfm->status();
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

if ($action === 'test_lidarr' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $res = (new LidarrClient(App::$settings))->test();
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

if ($action === 'test_jellyfin' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $jellyfin = new JellyfinClient(App::$pdo, App::$settings);
    $res = $jellyfin->testConnection();
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
