<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\RecommendationEngine;
use Musca\SourceResolver;

App::boot(true);
App::requireAuth();

$action = $_GET['action'] ?? 'draw';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// Random songs from all playlists, for the shuffle queue. The page says what it already has:
// "queued" songs are never repeated, "recent" ones only when there is nothing else left.
if ($action === 'draw' && $method === 'POST') {
    App::requireCsrf();
    session_write_close();
    $body = App::readJsonBody();
    $ids = static fn($v): array => array_slice(array_values(array_filter(
        array_map('intval', is_array($v) ? $v : []),
        static fn(int $i): bool => $i > 0
    )), 0, 300);
    $engine = new RecommendationEngine(App::$pdo, App::$settings, new SourceResolver(App::$pdo, App::$settings));
    $res = $engine->shuffleTracks(
        min(60, max(1, (int)($body['count'] ?? 20))),
        $ids($body['queued'] ?? []),
        $ids($body['recent'] ?? [])
    );
    App::jsonResponse(['ok' => true] + $res);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
