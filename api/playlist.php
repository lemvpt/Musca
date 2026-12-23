<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

use Musca\App;
use Musca\JellyfinClient;
use Musca\RecommendationEngine;
use Musca\SourceResolver;

App::boot(true);
App::requireAuth();

$action = $_GET['action'] ?? 'today';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

$resolver = new SourceResolver(App::$pdo, App::$settings);
$engine = new RecommendationEngine(App::$pdo, App::$settings, $resolver);
$jellyfin = new JellyfinClient(App::$pdo, App::$settings);

if ($action === 'today' && $method === 'GET') {
    $today = gmdate('Y-m-d');
    $playlistId = (int)($_GET['id'] ?? 0);

    $todays = $engine->fetchPlaylistByDate($today);
    if ($playlistId > 0) {
        $playlist = $engine->fetchPlaylistById($playlistId);
    } else {
        // Default view: today's latest generation, else the most recent one.
        $playlist = $todays ?? $engine->fetchLatestPlaylist();
    }
    if ($playlist !== null) {
        $playlist['target_count'] = $engine->dailyLimit();
    }

    $libraryCount = (int)App::$pdo->query('SELECT COUNT(*) FROM library_tracks')->fetchColumn();
    $jellyfinConfigured = (App::$settings->get('jellyfin_url') !== '' && App::$settings->get('jellyfin_api_key') !== '');
    $needsWeeklySync = $jellyfinConfigured && $jellyfin->needsWeeklySync((int)(App::$config['index_refresh_interval'] ?? 604800));
    // Not when today's playlist was deleted on purpose: that would bring it straight back.
    $needsDailyGen = ($playlistId === 0 && $todays === null && $libraryCount > 0
        && App::$settings->get('daily_gen_skip_date') !== $today);

    $ytAccount = new \Musca\YouTubeAccount(App::$pdo, App::$settings);
    App::jsonResponse([
        'ok' => true,
        'today' => $today,
        'playlist' => $playlist,
        'playlists' => $engine->listPlaylists(60),
        'last_generated_at' => $engine->getLatestGeneratedAt(),
        'library_count' => $libraryCount,
        'jellyfin_configured' => $jellyfinConfigured,
        'needs_weekly_sync' => $needsWeeklySync,
        'needs_daily_generation' => $needsDailyGen,
        'youtube_export' => $ytAccount->exportEnabled(),
        'youtube_export_since' => $ytAccount->exportSince(),
    ]);
}

if ($action === 'generate' && $method === 'POST') {
    App::requireCsrf();
    @set_time_limit(150);
    @ignore_user_abort(true);
    session_write_close(); // don't block other requests from this user while verifying tracks
    $today = gmdate('Y-m-d');
    $res = $engine->generatePlaylist($today, false);
    if (empty($res['ok'])) {
        App::jsonResponse($res, 400);
    }
    App::jsonResponse([
        'ok' => true,
        'playlist' => $res,
        'playlists' => $engine->listPlaylists(60),
        'last_generated_at' => $engine->getLatestGeneratedAt(),
    ]);
}

// After the browser playback test removed failing tracks, refill the playlist to the configured size.
if ($action === 'top_up' && $method === 'POST') {
    App::requireCsrf();
    @set_time_limit(150);
    @ignore_user_abort(true);
    session_write_close();
    $body = App::readJsonBody();
    $res = $engine->topUpPlaylist((int)($body['id'] ?? 0));
    if (empty($res['ok'])) {
        App::jsonResponse($res, 400);
    }
    App::jsonResponse(['ok' => true, 'playlist' => $res, 'added' => $res['added'] ?? 0, 'out_of_time' => $res['out_of_time'] ?? false, 'warning' => $res['warning'] ?? null]);
}

// Playback test: an alternate video of this track plays, use it from now on.
if ($action === 'set_source' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $updated = $engine->switchToAlternate((int)($body['id'] ?? 0), (string)($body['source_id'] ?? ''));
    if ($updated === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Unknown track or alternate'], 400);
    }
    App::jsonResponse(['ok' => true, 'track' => $updated]);
}

// Client reports a track that failed in the player: never suggest it again, drop it from the playlist.
if ($action === 'report_unplayable' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $trackId = (int)($body['id'] ?? 0);
    $st = App::$pdo->prepare('SELECT id, artist_name, title FROM playlist_tracks WHERE id = :id LIMIT 1');
    $st->execute([':id' => $trackId]);
    $row = $st->fetch();
    if (!$row) {
        App::jsonResponse(['ok' => false, 'error' => 'Track not found'], 404);
    }
    $reason = mb_substr(trim((string)($body['reason'] ?? 'Playback failed')), 0, 120);
    if ($reason === 'YouTube error 153') {
        // YouTube refused the page, not the song (sent by pages opened before the player knew the difference).
        App::jsonResponse(['ok' => true, 'ignored' => true]);
    }
    $engine->markUnplayable((string)$row['artist_name'], (string)$row['title'], $reason);
    // Keep it in the playlist, greyed out; the player skips it from now on.
    App::$pdo->prepare("UPDATE playlist_tracks SET play_state = 'unplayable' WHERE id = :id")->execute([':id' => $trackId]);
    App::jsonResponse(['ok' => true]);
}

// User blacklist: disable this track, or ban its artist. Neither is suggested again.
if ($action === 'blacklist' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $scope = ($body['scope'] ?? 'track') === 'artist' ? 'artist' : 'track';
    // A playlist track by id, or a song by name (one played from the favourites).
    $ids = (int)($body['id'] ?? 0) > 0
        ? $engine->blacklist((int)$body['id'], $scope)
        : $engine->blacklistByName(trim((string)($body['artist'] ?? '')), trim((string)($body['title'] ?? '')), $scope);
    if ($ids === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Track not found'], 404);
    }
    // Take the banned tracks out of every playlist already copied to YouTube, not only this one.
    $yt = ['removed' => 0, 'busy' => [], 'error' => null];
    $ytAccount = new \Musca\YouTubeAccount(App::$pdo, App::$settings);
    if ($ids && $ytAccount->isConnected()) {
        @set_time_limit(120);
        $in = implode(',', array_map('intval', $ids));
        $pids = App::$pdo->query(
            "SELECT DISTINCT p.id FROM playlists p JOIN playlist_tracks t ON t.playlist_id = p.id
             WHERE t.id IN ($in) AND p.yt_playlist_id IS NOT NULL AND p.yt_playlist_id <> ''"
        )->fetchAll(PDO::FETCH_COLUMN);
        foreach ($pids as $pid) {
            $pl = $engine->fetchPlaylistById((int)$pid);
            if ($pl === null) {
                continue;
            }
            $res = $ytAccount->syncPlaylist($pl, 20, 'prune');
            if (!empty($res['busy']) || ($res['ok'] && empty($res['done']))) {
                $yt['busy'][] = (int)$pid; // the page finishes these
            } elseif (!$res['ok']) {
                $yt['error'] = $res['error'] ?? 'YouTube error';
            }
            $yt['removed'] += (int)($res['removed'] ?? 0);
        }
    }
    App::jsonResponse(['ok' => true, 'scope' => $scope, 'ids' => $ids, 'youtube' => $yt]);
}

// Delete a playlist from the history (admins only), and its copy on YouTube Music.
if ($action === 'delete' && $method === 'POST') {
    App::requireAdmin();
    App::requireCsrf();
    $body = App::readJsonBody();
    $id = (int)($body['id'] ?? 0);
    $st = App::$pdo->prepare('SELECT yt_playlist_id FROM playlists WHERE id = :id');
    $st->execute([':id' => $id]);
    $ytId = (string)($st->fetchColumn() ?: '');
    // YouTube first; the playlist is deleted here even if that fails, and the page says so.
    $yt = $ytId !== '' ? (new \Musca\YouTubeAccount(App::$pdo, App::$settings))->deleteRemote($ytId) : ['ok' => true, 'deleted' => false];
    $date = $engine->deletePlaylist($id);
    if ($date === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Playlist not found'], 404);
    }
    if ($date === gmdate('Y-m-d') && $engine->fetchPlaylistByDate($date) === null) {
        App::$settings->set('daily_gen_skip_date', $date);
    }
    App::jsonResponse(['ok' => true, 'youtube' => [
        'had_copy' => $ytId !== '',
        'deleted' => !empty($yt['deleted']),
        'error' => $yt['ok'] ? null : ($yt['error'] ?? 'YouTube error'),
    ]]);
}

// Stop using an artist as a seed for future playlists.
if ($action === 'seed_exclude' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $key = $engine->excludeSeed((string)($body['name'] ?? ''));
    if ($key === null) {
        App::jsonResponse(['ok' => false, 'error' => 'No artist given'], 400);
    }
    App::jsonResponse(['ok' => true, 'key' => $key]);
}

if ($action === 'blacklist_clear' && $method === 'POST') {
    App::requireCsrf();
    $removed = $engine->clearBlacklist();
    App::jsonResponse(['ok' => true, 'removed' => $removed, 'items' => []]);
}

if ($action === 'blacklist_list' && $method === 'GET') {
    App::jsonResponse(['ok' => true, 'items' => $engine->listBlacklist()]);
}

if ($action === 'blacklist_remove' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    if (!$engine->unblacklist((string)($body['key'] ?? ''))) {
        App::jsonResponse(['ok' => false, 'error' => 'Not on the blacklist'], 404);
    }
    App::jsonResponse(['ok' => true, 'items' => $engine->listBlacklist()]);
}

// Browser playback test results for newly added tracks.
if ($action === 'verify_results' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $pid = (int)($body['id'] ?? 0);
    $okIds = array_map('intval', is_array($body['ok'] ?? null) ? $body['ok'] : []);
    $failed = is_array($body['failed'] ?? null) ? array_filter($body['failed'], 'is_array') : [];
    $failed = array_filter($failed, static fn($f) => ($f['reason'] ?? '') !== 'YouTube error 153'); // the page's fault, not the song's
    $engine->applyVerification($pid, $okIds, $failed);
    $pl = $engine->fetchPlaylistById($pid);
    if ($pl === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Playlist not found'], 404);
    }
    App::jsonResponse(['ok' => true, 'playlist' => array_merge(['target_count' => $engine->dailyLimit()], $pl)]);
}

// Album, year and length lookups for the playlist on screen, a few seconds at a time. The page
// calls this in the background after showing a playlist, so switching playlists never waits on it.
if ($action === 'fill_meta' && $method === 'POST') {
    App::requireCsrf();
    session_write_close();
    $pid = (int)(App::readJsonBody()['id'] ?? 0);
    $resolver->backfillDurations(2);
    $resolver->backfillAlbums(4, $pid);
    $st = App::$pdo->prepare('SELECT id, album_name, release_year, duration_sec, album_checked FROM playlist_tracks WHERE playlist_id = :p');
    $st->execute([':p' => $pid]);
    $rows = $st->fetchAll();
    $remaining = count(array_filter($rows, static fn($r) => (int)$r['album_checked'] === 0));
    App::jsonResponse(['ok' => true, 'id' => $pid, 'remaining' => $remaining, 'tracks' => $rows]);
}

if ($action === 'resolve_track' && $method === 'POST') {
    App::requireCsrf();
    $body = App::readJsonBody();
    $trackId = (int)($body['id'] ?? 0);
    if ($trackId <= 0) {
        App::jsonResponse(['ok' => false, 'error' => 'Invalid track ID'], 400);
    }
    $updated = $resolver->resolveAndSavePlaylistTrack($trackId);
    if ($updated === null) {
        App::jsonResponse(['ok' => false, 'error' => 'Track not found'], 404);
    }
    App::jsonResponse(['ok' => true, 'track' => $updated]);
}

App::jsonResponse(['ok' => false, 'error' => 'Not found'], 404);
