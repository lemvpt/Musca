<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\Diagnostics;

App::boot(true);
App::requireAdmin();
// Release the session lock so the check groups can run in parallel.
session_write_close();
@set_time_limit(90);

$group = (string)($_GET['group'] ?? '');

if ($group === 'meta') {
    App::jsonResponse([
        'ok' => true,
        'groups' => Diagnostics::GROUPS,
        'data_folder' => basename((string)(App::$config['data_dir'] ?? 'data')),
        'test_video' => Diagnostics::TEST_VIDEO,
    ]);
}

if (!isset(Diagnostics::GROUPS[$group])) {
    App::jsonResponse(['ok' => false, 'error' => 'Unknown check group'], 404);
}

$diag = new Diagnostics(App::$pdo, App::$settings, App::$config);
try {
    $checks = $diag->run($group);
} catch (\Throwable $e) {
    $checks = [[
        'status' => 'fail',
        'label' => 'Checks crashed',
        'detail' => $e->getMessage(),
        'fix' => 'This is a bug in the diagnostics; the other groups are unaffected.',
    ]];
}
App::jsonResponse(['ok' => true, 'group' => $group, 'title' => Diagnostics::GROUPS[$group], 'checks' => $checks]);
