<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;

App::boot(true);

$action = $_GET['action'] ?? '';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($action === 'me' && $method === 'GET') {
    $hasUsers = App::$auth->hasAnyUsers();
    $user = App::$auth->currentUser();
    App::jsonResponse([
        'ok' => true,
        'has_users' => $hasUsers,
        'user' => $user,
        'csrf_token' => App::$auth->csrfToken(),
    ]);
}

if ($action === 'setup_admin' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $res = App::$auth->setupInitialAdmin(
        (string)($body['username'] ?? ''),
        (string)($body['password'] ?? '')
    );
    if (!$res['ok']) {
        App::jsonResponse($res, 400);
    }
    App::jsonResponse([
        'ok' => true,
        'user' => App::$auth->currentUser(),
        'csrf_token' => App::$auth->csrfToken(),
    ]);
}

if ($action === 'login' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $res = App::$auth->login(
        (string)($body['username'] ?? ''),
        (string)($body['password'] ?? ''),
        $ip
    );
    if (!$res['ok']) {
        App::jsonResponse($res, 401);
    }
    App::jsonResponse([
        'ok' => true,
        'user' => $res['user'],
        'csrf_token' => App::$auth->csrfToken(),
    ]);
}

if ($action === 'logout' && $method === 'POST') {
    App::requireCsrf();
    App::$auth->logout();
    App::jsonResponse(['ok' => true]);
}

if ($action === 'users' && $method === 'GET') {
    App::requireAdmin();
    App::jsonResponse([
        'ok' => true,
        'users' => App::$auth->listUsers(),
    ]);
}

if ($action === 'create_user' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $body = App::readJsonBody();
    $res = App::$auth->createUser(
        (string)($body['username'] ?? ''),
        (string)($body['password'] ?? ''),
        (string)($body['role'] ?? 'user'),
        false
    );
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

if ($action === 'toggle_user' && $method === 'POST') {
    $admin = App::requireAdmin();
    App::requireCsrf();
    $body = App::readJsonBody();
    $res = App::$auth->toggleUser((int)($body['id'] ?? 0), (int)$admin['id']);
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

if ($action === 'delete_user' && $method === 'POST') {
    $admin = App::requireAdmin();
    App::requireCsrf();
    $body = App::readJsonBody();
    $res = App::$auth->deleteUser((int)($body['id'] ?? 0), (int)$admin['id']);
    App::jsonResponse($res, $res['ok'] ? 200 : 400);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
