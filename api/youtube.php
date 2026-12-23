<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\RecommendationEngine;
use Musca\SourceResolver;
use Musca\YouTubeAccount;

App::boot(true);

$action = $_GET['action'] ?? 'status';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$yt = new YouTubeAccount(App::$pdo, App::$settings);

/** Back to Settings › Services › Youtube, with a short result code the page reads once. */
function backToSettings(string $result): never
{
    header('Location: ' . App::basePath() . '?yt=' . rawurlencode($result) . '#settings');
    exit;
}

// Step 1: send the admin to Google's sign-in page.
if ($action === 'connect' && $method === 'GET') {
    App::requireAdmin();
    if (!$yt->hasClient()) {
        backToSettings('no_client');
    }
    $state = bin2hex(random_bytes(16));
    $_SESSION['yt_oauth_state'] = $state;
    header('Location: ' . $yt->authUrl($state));
    exit;
}

// Step 2: Google sends the admin back here with a one-time code.
if ($action === 'callback' && $method === 'GET') {
    // Sign-in started in the Mac app: Google blocks app windows, so this page is open in the normal
    // browser, which isn't signed in to Musca. This page hands the answer back; the app reopens this address in
    // its own window, where the session and its state are checked below as usual.
    $state = (string)($_GET['state'] ?? '');
    if (str_starts_with($state, 'app.')) {
        header('Cache-Control: no-store');
        header('Content-Type: text/html; charset=utf-8');
        header('Referrer-Policy: no-referrer');
        $open = htmlspecialchars('musca://youtube?' . http_build_query([
            'state' => substr($state, 4),
            'code' => (string)($_GET['code'] ?? ''),
            'error' => (string)($_GET['error'] ?? ''),
        ], '', '&', PHP_QUERY_RFC3986), ENT_QUOTES);
        echo <<<HTML
            <!DOCTYPE html>
            <html lang="en"><head><meta charset="utf-8"><title>Return to Musca</title>
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <style>
              html { color-scheme: dark; background: #080808 repeating-linear-gradient(#080808 0 1px, #080809 1px 2px); color: #f2f2f2; font: 14px -apple-system, BlinkMacSystemFont, sans-serif; }
              body { min-height: 100vh; margin: 0; display: grid; place-content: center; justify-items: center; gap: 18px; text-align: center; }
              p { margin: 0; color: #8a8a8a; }
              a { padding: 10px 18px; border-radius: 3px; background: #f2f2f2; color: #080808; text-decoration: none; }
            </style></head>
            <body><a id="open" href="{$open}">Return to Musca</a><p>You can close this tab afterwards.</p>
            <script>location.href = document.getElementById('open').href;</script></body></html>
            HTML;
        exit;
    }
    $user = App::$auth->currentUser();
    $expected = (string)($_SESSION['yt_oauth_state'] ?? '');
    unset($_SESSION['yt_oauth_state']);
    if (!$user || ($user['role'] ?? '') !== 'admin') {
        backToSettings('signed_out');
    }
    if ($expected === '' || !hash_equals($expected, (string)($_GET['state'] ?? ''))) {
        backToSettings('bad_state');
    }
    if (!empty($_GET['error'])) {
        backToSettings('denied');
    }
    $res = $yt->finishConnect((string)($_GET['code'] ?? ''));
    if (!$res['ok']) {
        App::$settings->set('youtube_oauth_error', mb_substr($res['error'], 0, 250));
        backToSettings('failed');
    }
    backToSettings('connected');
}

if ($action === 'status' && $method === 'GET') {
    App::requireAdmin();
    App::jsonResponse(['ok' => true] + $yt->status());
}

if ($action === 'disconnect' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $yt->disconnect();
    App::jsonResponse(['ok' => true] + $yt->status());
}

// Give the playlists already on YouTube the current naming ("Musca #03").
if ($action === 'rename_all' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    @set_time_limit(120);
    $res = $yt->renameAll();
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

// Copy one playlist to the connected YouTube account (any signed-in user; the account is shared).
if ($action === 'sync' && $method === 'POST') {
    App::requireAuth();
    App::requireCsrf();
    @set_time_limit(120);
    $body = App::readJsonBody();
    $engine = new RecommendationEngine(App::$pdo, App::$settings, new SourceResolver(App::$pdo, App::$settings));
    $playlist = $engine->fetchPlaylistById((int)($body['id'] ?? 0));
    if ($playlist === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Playlist not found'], 404);
    }
    $mode = ($body['mode'] ?? 'send') === 'prune' ? 'prune' : 'send';
    $res = $yt->syncPlaylist($playlist, 60, $mode);
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
