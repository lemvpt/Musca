<?php
declare(strict_types=1);

namespace Musca;

use PDO;

/**
 * Health checks for everything the recommendation pipeline depends on.
 * Each group returns a list of checks: label, status (ok|warn|fail|info|skip),
 * detail (what was found) and fix (what to do when it isn't ok).
 */
final class Diagnostics
{
    /** A long-lived, embeddable public video used to test YouTube access. */
    public const TEST_VIDEO = 'M7lc1UVf-VE';
    private const TEST_ARTIST = 'Radiohead';

    private PDO $pdo;
    private SettingsRepo $settings;
    private array $config;
    private array $checks = [];

    public function __construct(PDO $pdo, SettingsRepo $settings, array $config)
    {
        $this->pdo = $pdo;
        $this->settings = $settings;
        $this->config = $config;
    }

    public const GROUPS = [
        'server' => 'Web server',
        'jellyfin' => 'Jellyfin',
        'youtube' => 'YouTube & playback',
        'lastfm' => 'Last.fm',
        'engines' => 'Recommendation engines',
    ];

    public function run(string $group): array
    {
        $this->checks = [];
        match ($group) {
            'server' => $this->server(),
            'jellyfin' => $this->jellyfin(),
            'youtube' => $this->youtube(),
            'lastfm' => $this->lastfm(),
            'engines' => $this->engines(),
            default => null,
        };
        return $this->checks;
    }

    // ---------------------------------------------------------------- helpers

    private function add(string $status, string $label, string $detail = '', string $fix = ''): void
    {
        $this->checks[] = ['status' => $status, 'label' => $label, 'detail' => $detail, 'fix' => $fix];
    }

    private function ok(string $l, string $d = ''): void { $this->add('ok', $l, $d); }
    private function warn(string $l, string $d, string $f = ''): void { $this->add('warn', $l, $d, $f); }
    private function fail(string $l, string $d, string $f = ''): void { $this->add('fail', $l, $d, $f); }
    private function info(string $l, string $d = ''): void { $this->add('info', $l, $d); }
    private function skip(string $l, string $d): void { $this->add('skip', $l, $d); }

    /** True when a secret row holds a value (whether or not it can still be decrypted). */
    private function secretStored(string $key): bool
    {
        $st = $this->pdo->prepare('SELECT setting_value FROM settings WHERE setting_key = :k');
        $st->execute([':k' => $key]);
        return trim((string)$st->fetchColumn()) !== '';
    }

    /** Checks a stored secret is readable; returns the value or '' (and records a failure). */
    private function secret(string $key, string $label): string
    {
        $val = trim($this->settings->get($key, ''));
        if ($val === '' && $this->secretStored($key)) {
            $this->fail($label, 'A value is stored but cannot be decrypted.',
                'The app encryption key changed since it was saved. Enter the value again and save.');
        }
        return $val;
    }

    private static function httpProblem(array $res): string
    {
        if ($res['status'] === 0) {
            return 'no response (' . ($res['error'] ?: 'network error') . ')';
        }
        return 'HTTP ' . $res['status'];
    }

    private static function ago(string $iso): string
    {
        $t = strtotime($iso);
        if (!$t) {
            return 'unknown';
        }
        $d = time() - $t;
        if ($d < 3600) return max(1, (int)floor($d / 60)) . ' min ago';
        if ($d < 86400) return (int)floor($d / 3600) . ' h ago';
        return (int)floor($d / 86400) . ' days ago';
    }

    // ------------------------------------------------------------- web server

    private function server(): void
    {
        // PHP & extensions
        if (PHP_VERSION_ID >= 80100) {
            $this->ok('PHP version', PHP_VERSION);
        } else {
            $this->fail('PHP version', PHP_VERSION . ' (8.1 or newer needed)', 'Upgrade PHP to 8.1+ in the hosting panel.');
        }

        $driver = Database::driver();
        $needed = ['curl' => 'outbound requests to Jellyfin, YouTube and the music services',
            'openssl' => 'encrypting stored keys', 'mbstring' => 'text handling', 'json' => 'API responses',
            $driver === 'sqlite' ? 'pdo_sqlite' : 'pdo_mysql' => 'the database'];
        $missing = [];
        foreach ($needed as $ext => $why) {
            if (!extension_loaded($ext)) {
                $missing[] = "$ext ($why)";
            }
        }
        $missing
            ? $this->fail('PHP extensions', 'Missing: ' . implode(', ', $missing), 'Enable these extensions in php.ini or the hosting panel, then restart PHP.')
            : $this->ok('PHP extensions', implode(', ', array_keys($needed)));

        if (extension_loaded('curl')) {
            $v = curl_version();
            $this->ok('cURL', ($v['version'] ?? '') . ' · ' . ($v['ssl_version'] ?? ''));
        }

        // Time limits: each generation step looks for tracks for STEP_BUDGET seconds, plus lookups in flight
        $step = RecommendationEngine::STEP_BUDGET;
        $disabled = array_map('trim', explode(',', (string)ini_get('disable_functions')));
        $max = (int)ini_get('max_execution_time');
        if (in_array('set_time_limit', $disabled, true) && $max > 0 && $max < $step + 30) {
            $this->warn('PHP time limit', "max_execution_time is {$max}s and set_time_limit() is disabled.",
                'Raise max_execution_time to 150 s (each generation step runs for about ' . $step . ' s).');
        } else {
            $this->ok('PHP time limit', $max === 0 ? 'unlimited' : "{$max}s, raised to 150 s during generation");
        }

        // Proxy timeouts (Cloudflare cuts requests at 100 s)
        $behindCf = isset($_SERVER['HTTP_CF_RAY']) || isset($_SERVER['HTTP_CF_CONNECTING_IP']);
        if ($behindCf) {
            $this->ok('Proxy timeout', "Behind Cloudflare (100 s request limit). Generation runs in steps of about {$step} s, so it fits.");
        } else {
            $this->info('Proxy timeout', 'No Cloudflare proxy detected.');
        }

        $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        $https
            ? $this->ok('HTTPS', 'Served over HTTPS; session cookie marked secure.')
            : $this->warn('HTTPS', 'The app is served over plain HTTP.', 'Serve the site over HTTPS so sign-in cookies and keys are not sent in the clear.');

        // Sign-in: how long a browser stays signed in
        $life = App::sessionLifetime();
        $gc = (int)ini_get('session.gc_maxlifetime');
        $days = static fn(int $s): string => $s >= 86400 ? round($s / 86400, 1) . ' days' : round($s / 60) . ' min';
        if (App::$sessionDir !== '') {
            $gc >= $life
                ? $this->ok('Session lifetime', 'Signed in for ' . $days($life) . ' after the last visit. Sessions are kept in the private data folder (sessions/), cleared after ' . $days($gc) . '.')
                : $this->warn('Session lifetime', 'Sessions are cleared after ' . $days($gc) . ' without a visit, shorter than the ' . $days($life) . ' cookie.',
                    'ini_set() of session.gc_maxlifetime is blocked on this server; ask the host to raise it, or rely on "remember me".');
        } else {
            $this->warn('Session lifetime', 'Sessions use the server\'s shared folder (' . ((string)ini_get('session.save_path') ?: 'default') . '), which may be cleared after ' . $days($gc) . ' without a visit.',
                'Make the data folder writable so Musca can keep its own sessions/ folder.');
        }
        $remember = max(86400, (int)($this->config['session']['remember_lifetime'] ?? 86400 * 60));
        $this->ok('Remember me', 'Browsers are signed back in for up to ' . $days($remember) . ' after their last visit, even if their session was cleared. '
            . App::$auth->rememberTokenCount() . ' signed-in browser' . (App::$auth->rememberTokenCount() === 1 ? '' : 's') . '.');

        $mem = (string)ini_get('memory_limit');
        $bytes = self::iniBytes($mem);
        ($bytes !== -1 && $bytes < 128 * 1024 * 1024)
            ? $this->warn('PHP memory limit', $mem, 'Raise memory_limit to at least 128M; syncing a large Jellyfin library needs it.')
            : $this->ok('PHP memory limit', $mem);

        // Data folder & database
        $dir = (string)($this->config['data_dir'] ?? '');
        if ($dir === '' || !is_dir($dir)) {
            $this->fail('Data folder', 'Not found.', 'Check data_dir in config/config.php.');
        } elseif (!is_writable($dir)) {
            $this->fail('Data folder', basename($dir) . ' is not writable.', 'Give the web server user write access to the data folder.');
        } else {
            $free = @disk_free_space($dir);
            $freeTxt = $free !== false ? sprintf('%.1f GB free', $free / 1073741824) : 'free space unknown';
            ($free !== false && $free < 200 * 1048576)
                ? $this->warn('Data folder', basename($dir) . " is writable, but only $freeTxt.", 'Free up disk space on the server.')
                : $this->ok('Data folder', basename($dir) . " is writable · $freeTxt");
        }

        try {
            $this->pdo->beginTransaction();
            $this->pdo->exec('CREATE TABLE diag_write_test (x INT)');
            $this->pdo->exec('INSERT INTO diag_write_test (x) VALUES (1)');
            $this->pdo->rollBack();
            $size = $driver === 'sqlite' && is_file((string)($this->config['db']['sqlite_path'] ?? ''))
                ? sprintf(' · %.1f MB', filesize((string)$this->config['db']['sqlite_path']) / 1048576) : '';
            $this->ok('Database', strtoupper($driver) . " read/write OK$size");
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            $this->fail('Database', 'Write test failed: ' . $e->getMessage(), 'Check the database file and folder permissions.');
        }

        if ($driver === 'sqlite') {
            try {
                $r = (string)$this->pdo->query('PRAGMA quick_check')->fetchColumn();
                $r === 'ok'
                    ? $this->ok('Database integrity', 'quick_check passed')
                    : $this->fail('Database integrity', $r, 'Restore the database from a backup.');
            } catch (\Throwable $e) {
                $this->warn('Database integrity', 'Could not run quick_check: ' . $e->getMessage());
            }
        }

        // Encryption of stored keys
        try {
            $c = new Crypto($this->config);
            $c->decrypt($c->encrypt('musca')) === 'musca'
                ? $this->ok('Encryption key', 'Stored keys can be encrypted and decrypted.')
                : $this->fail('Encryption key', 'Round-trip test failed.', 'Check the .app_key file in the data folder.');
        } catch (\Throwable $e) {
            $this->fail('Encryption key', $e->getMessage(), 'Check the .app_key file in the data folder is present and readable.');
        }

        $admins = (int)$this->pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_active = 1")->fetchColumn();
        $users = (int)$this->pdo->query('SELECT COUNT(*) FROM users WHERE is_active = 1')->fetchColumn();
        $this->info('Accounts', "$users active " . ($users === 1 ? 'user' : 'users') . ", $admins admin" . ($admins === 1 ? '' : 's'));
    }

    private static function iniBytes(string $v): int
    {
        $v = trim($v);
        if ($v === '' || $v === '-1') {
            return -1;
        }
        $n = (int)$v;
        return match (strtolower(substr($v, -1))) {
            'g' => $n * 1073741824,
            'm' => $n * 1048576,
            'k' => $n * 1024,
            default => $n,
        };
    }

    // --------------------------------------------------------------- jellyfin

    private function jellyfin(): void
    {
        $jf = new JellyfinClient($this->pdo, $this->settings);
        $cfg = $jf->configured();
        $key = $this->secret('jellyfin_api_key', 'API key');

        if ($cfg['url'] === '') {
            $this->fail('Server URL', 'Not set.', 'Settings → Services → Jellyfin: enter the server address, e.g. https://jellyfin.example.com.');
        } else {
            $this->ok('Server URL', $cfg['url']);
        }
        if ($key === '' && !$this->secretStored('jellyfin_api_key')) {
            $this->fail('API key', 'Not set.', 'In Jellyfin: Dashboard → API Keys → +, then paste the key in Settings → Services → Jellyfin.');
        }
        if ($cfg['url'] === '' || $key === '') {
            $this->skip('Connection', 'Needs a server URL and API key.');
            $this->indexChecks();
            return;
        }

        $res = $jf->apiGet('/System/Info', [], 12);
        if ($res['status'] === 200 && is_array($res['json'])) {
            $this->ok('Connection', ($res['json']['ServerName'] ?? 'Jellyfin') . ' · version ' . ($res['json']['Version'] ?? '?'));
            if (!empty($key)) {
                $this->ok('API key', 'Accepted by the server.');
            }
        } elseif (in_array($res['status'], [401, 403], true)) {
            $this->fail('Connection', 'The server rejected the API key (' . self::httpProblem($res) . ').', 'Create a new API key in Jellyfin (Dashboard → API Keys) and save it here.');
            $this->indexChecks();
            return;
        } else {
            $this->fail('Connection', 'Could not reach ' . $cfg['url'] . ': ' . self::httpProblem($res) . '.',
                'Check the URL is reachable from this web server (not only from your home network), the port is open, and the HTTPS certificate is valid.');
            $this->indexChecks();
            return;
        }

        // User and library scope
        $userId = trim($this->settings->get('jellyfin_user_id', ''));
        if ($userId !== '') {
            $u = $jf->apiGet('/Users/' . rawurlencode($userId), [], 10);
            $u['status'] === 200
                ? $this->ok('User ID', (string)($u['json']['Name'] ?? $userId))
                : $this->fail('User ID', "User $userId not found (" . self::httpProblem($u) . ').', 'Clear the User ID field to use the server-wide library, or copy the ID from Jellyfin → Dashboard → Users.');
        } else {
            $def = $jf->defaultUserId();
            $def !== ''
                ? $this->info('User ID', 'Not set; the server-wide library is used.')
                : $this->warn('User ID', 'Not set, and no user could be listed with this key.', 'Use an admin API key, or enter a User ID.');
        }

        $query = ['IncludeItemTypes' => 'Audio', 'Recursive' => 'true', 'Limit' => 0];
        $lib = trim($this->settings->get('jellyfin_library_id', ''));
        if ($lib !== '') {
            $query['ParentId'] = $lib;
        }
        $items = $jf->apiGet($userId !== '' ? '/Users/' . rawurlencode($userId) . '/Items' : '/Items', $query, 20);
        if ($items['status'] === 200 && isset($items['json']['TotalRecordCount'])) {
            $n = (int)$items['json']['TotalRecordCount'];
            $n > 0
                ? $this->ok('Music on server', number_format($n) . ' audio tracks visible' . ($lib !== '' ? ' in the chosen library folder' : ''))
                : $this->fail('Music on server', 'The server reports 0 audio tracks' . ($lib !== '' ? ' in the chosen library folder' : '') . '.',
                    $lib !== '' ? 'Check the Music Library Parent ID, or clear it to use every library.' : 'Make sure Jellyfin has a Music library and has finished scanning it.');
        } else {
            $this->warn('Music on server', 'Could not count tracks: ' . self::httpProblem($items) . '.');
        }

        $this->indexChecks();
    }

    private function indexChecks(): void
    {
        $tracks = (int)$this->pdo->query('SELECT COUNT(*) FROM library_tracks')->fetchColumn();
        $artists = (int)$this->pdo->query('SELECT COUNT(*) FROM library_artists')->fetchColumn();
        $last = $this->settings->get('last_library_sync_at', '');

        if ($tracks === 0) {
            $this->fail('Local index', 'Empty: no tracks indexed yet.', 'Settings → Library → Sync Now.');
        } else {
            $this->ok('Local index', number_format($tracks) . ' tracks · ' . number_format($artists) . ' artists');
        }

        if ($last === '') {
            $this->warn('Last sync', 'Never synced.', 'Settings → Library → Sync Now.');
        } else {
            $age = time() - (strtotime($last) ?: 0);
            $age > 8 * 86400
                ? $this->warn('Last sync', self::ago($last) . '; the weekly auto-sync has not run.', 'Open the app (the sync runs on visit) or press Sync Now in Settings → Library.')
                : $this->ok('Last sync', self::ago($last));
        }

        $log = $this->pdo->query('SELECT status, message, started_at FROM sync_logs ORDER BY id DESC LIMIT 1')->fetch();
        if ($log && strtolower((string)$log['status']) !== 'success') {
            $this->warn('Last sync result', strtoupper((string)$log['status']) . ': ' . (string)$log['message'], 'See Settings → Logs, fix the cause, then sync again.');
        } elseif ($log) {
            $this->ok('Last sync result', (string)$log['message']);
        }
    }

    // ---------------------------------------------------------------- youtube

    private function youtube(): void
    {
        $key = $this->secret('youtube_api_key', 'YouTube Data API key');
        $bridge = rtrim(trim($this->settings->get('ytmusic_bridge_url', '')), '/');

        if ($key === '' && $bridge === '') {
            $this->fail('Playback source', 'Neither a YouTube Data API key nor a ytmusicapi bridge is set, so tracks cannot be matched to videos.',
                'Settings → Services → Youtube: add a YouTube Data API v3 key (Google Cloud Console → APIs & Services → Credentials).');
        }

        // 1. YouTube Data API v3 key (videos.list costs 1 quota unit)
        if ($key !== '') {
            $res = HttpClient::getJson('https://www.googleapis.com/youtube/v3/videos?' . http_build_query([
                'part' => 'status', 'id' => self::TEST_VIDEO, 'key' => $key,
            ]), [], 10);
            $reason = (string)($res['json']['error']['errors'][0]['reason'] ?? '');
            $msg = (string)($res['json']['error']['message'] ?? '');
            if ($res['status'] === 200 && !empty($res['json']['items'])) {
                $this->ok('YouTube Data API key', 'Valid; video lookups work.');
            } elseif ($reason === 'quotaExceeded' || $reason === 'dailyLimitExceeded') {
                $this->fail('YouTube Data API key', 'Daily quota used up (10,000 units). It resets at midnight Pacific time.',
                    'Wait for the reset, lower the Daily Playlist Size, or request more quota in Google Cloud Console.');
            } elseif ($reason === 'keyInvalid' || str_contains($msg, 'API key not valid')) {
                $this->fail('YouTube Data API key', 'Google says the key is not valid.', 'Create a new key in Google Cloud Console → Credentials and save it here.');
            } elseif ($reason === 'accessNotConfigured' || str_contains($msg, 'has not been used') || str_contains($msg, 'disabled')) {
                $this->fail('YouTube Data API key', 'The YouTube Data API v3 is not enabled for this key\'s project.', 'Google Cloud Console → APIs & Services → Library → YouTube Data API v3 → Enable.');
            } elseif (in_array($reason, ['ipRefererBlocked', 'forbidden'], true) || str_contains($msg, 'referer') || str_contains($msg, 'IP address')) {
                $this->fail('YouTube Data API key', 'The key is restricted and refuses requests from this server: ' . $msg,
                    'In Google Cloud Console, edit the key: set Application restrictions to None or to this server\'s IP address (HTTP-referrer restrictions don\'t work for server requests).');
            } else {
                $this->fail('YouTube Data API key', 'Test request failed: ' . ($msg ?: self::httpProblem($res)) . '.', 'Check the key in Google Cloud Console.');
            }
            $size = max(5, (int)($this->settings->get('daily_track_count', '20') ?: 20));
            $this->info('YouTube quota use', 'About ' . number_format($size * 103) . ' of 10,000 daily units per playlist of ' . $size . ' tracks (each track search costs 100 units).');
        } elseif (!$this->secretStored('youtube_api_key')) {
            $this->skip('YouTube Data API key', 'Not set.');
        }

        // 2. ytmusicapi bridge (YouTube Music matching)
        if ($bridge !== '') {
            $token = $this->secret('ytmusic_bridge_token', 'Bridge token');
            $headers = $token !== '' ? ['Authorization' => 'Bearer ' . $token] : [];
            $res = HttpClient::postJson($bridge . '/search', ['query' => 'Radiohead Creep', 'artist' => 'Radiohead', 'title' => 'Creep'], $headers, 10);
            if ($res['status'] === 200 && !empty($res['json']['videoId'])) {
                $this->ok('YouTube Music bridge', 'Answered a test search with a video.');
            } elseif (in_array($res['status'], [401, 403], true)) {
                $this->fail('YouTube Music bridge', 'Refused the request (' . self::httpProblem($res) . ').', 'Check the Bridge Bearer Token matches the bridge\'s configuration.');
            } else {
                $this->fail('YouTube Music bridge', 'Test search failed: ' . self::httpProblem($res) . '.', 'Check the bridge is running and reachable from this server at ' . $bridge . '/search.');
            }
            $this->secretStored('ytmusic_cookie')
                ? $this->info('YouTube Music cookie', 'Stored; sent to the bridge with each search.')
                : $this->info('YouTube Music cookie', 'Not set; the bridge searches without your account.');
        } else {
            $this->skip('YouTube Music bridge', 'Not configured (optional).');
        }

        // 3. Embeddability check used for every candidate (no key needed)
        $oe = HttpClient::getJson('https://www.youtube.com/oembed?' . http_build_query([
            'url' => 'https://www.youtube.com/watch?v=' . self::TEST_VIDEO, 'format' => 'json',
        ]), [], 8);
        $oe['status'] === 200
            ? $this->ok('YouTube embed check (oEmbed)', 'Reachable; used to skip videos that refuse embedding.')
            : $this->warn('YouTube embed check (oEmbed)', 'Not reachable from this server: ' . self::httpProblem($oe) . '.', 'Unplayable videos will be caught later by the in-browser test instead.');

        // 4. Spotify fallback
        $sp = HttpClient::getJson('https://open.spotify.com/oembed?' . http_build_query(['url' => 'https://open.spotify.com/track/4uLU6hMCjMI75M1A2tKUQC']), [], 8);
        $odesli = HttpClient::getJson('https://api.song.link/v1-alpha.1/links?' . http_build_query(['url' => 'https://www.deezer.com/track/3135556']), [], 8);
        if ($odesli['status'] === 200 && $sp['status'] === 200) {
            $this->ok('Spotify fallback', 'song.link and Spotify embeds reachable.');
        } else {
            $this->warn('Spotify fallback', 'Unavailable: song.link answered ' . self::httpProblem($odesli) . ', Spotify embed check ' . self::httpProblem($sp) . '.',
                'Only matters when no YouTube video plays; those tracks are skipped instead. No action needed if YouTube works.');
        }
    }

    // ----------------------------------------------------------------- lastfm

    private function lastfm(): void
    {
        $lf = new LastFm($this->pdo, $this->settings);
        $user = $lf->username();
        $key = $this->secret('lastfm_api_key', 'API key');
        $mode = $this->settings->get('discovery_mode', 'auto') ?: 'auto';
        $st = $lf->status();

        if ($key === '' && !$this->secretStored('lastfm_api_key')) {
            ($mode === 'lastfm' || $lf->bias() > 0)
                ? $this->fail('API key', 'Not set, but ' . ($mode === 'lastfm' ? 'the Last.fm engine is selected' : 'a Last.fm bias is on') . '.', 'Get a free key at last.fm/api/account/create and save it in Settings → Services → Last.fm.')
                : $this->skip('API key', 'Not set (optional; needed for the Last.fm engine and listening history).');
        }

        if ($key !== '') {
            $res = HttpClient::getJson('https://ws.audioscrobbler.com/2.0/?' . http_build_query([
                'method' => 'artist.getinfo', 'artist' => self::TEST_ARTIST, 'api_key' => $key, 'format' => 'json',
            ]), [], 10);
            $err = (int)($res['json']['error'] ?? 0);
            if ($res['status'] === 200 && isset($res['json']['artist'])) {
                $this->ok('API key', 'Valid.');
            } elseif (in_array($err, [10, 26], true)) {
                $this->fail('API key', 'Last.fm rejected the key (' . ($res['json']['message'] ?? 'invalid') . ').', 'Check the key at last.fm/api/accounts, or create a new one.');
            } elseif ($err === 29) {
                $this->warn('API key', 'Rate limited by Last.fm right now.', 'Wait a minute and run the checks again.');
            } else {
                $this->fail('API key', 'Test request failed: ' . (($res['json']['message'] ?? '') ?: self::httpProblem($res)) . '.', 'Check this server can reach ws.audioscrobbler.com.');
            }
        }

        if ($user === '') {
            $lf->bias() > 0
                ? $this->fail('Username', 'Not set, but a recommendation bias is on.', 'Enter your Last.fm username in Settings → Services → Last.fm, or set the bias to Off.')
                : $this->skip('Username', 'Not set (optional).');
            return;
        }

        if ($key !== '') {
            $res = HttpClient::getJson('https://ws.audioscrobbler.com/2.0/?' . http_build_query([
                'method' => 'user.gettopartists', 'user' => $user, 'period' => $lf->period(), 'limit' => 1, 'api_key' => $key, 'format' => 'json',
            ]), [], 10);
            $err = (int)($res['json']['error'] ?? 0);
            if ($res['status'] === 200 && isset($res['json']['topartists'])) {
                $total = (int)($res['json']['topartists']['@attr']['total'] ?? 0);
                $total > 0
                    ? $this->ok('Profile', "$user · " . number_format($total) . ' artists played in this time range')
                    : $this->warn('Profile', "$user has no plays in the chosen time range.", 'Pick a longer range (Most Played Over) or check scrobbling is on.');
            } elseif ($err === 6) {
                $this->fail('Profile', "User \"$user\" not found.", 'Check the spelling of the Last.fm username.');
            } elseif ($err === 17) {
                $this->fail('Profile', "$user hides their listening history.", 'On last.fm: Settings → Privacy → turn off "Hide recent listening information".');
            } else {
                $this->fail('Profile', 'Could not read the profile: ' . (($res['json']['message'] ?? '') ?: self::httpProblem($res)) . '.');
            }
        }

        if ($st['count'] === 0) {
            $this->warn('Most played artists', 'None loaded yet.', 'Settings → Services → Last.fm → Refresh.');
        } else {
            $old = $st['synced_at'] && (time() - (strtotime((string)$st['synced_at']) ?: 0)) > 3 * 86400;
            $txt = number_format($st['count']) . ' artists · updated ' . ($st['synced_at'] ? self::ago((string)$st['synced_at']) : 'never');
            $old ? $this->warn('Most played artists', $txt, 'The daily refresh has not run; press Refresh in Settings → Services → Last.fm.')
                 : $this->ok('Most played artists', $txt);

            $matched = (int)$this->pdo->query('SELECT COUNT(*) FROM lastfm_artists l JOIN library_artists a ON a.normalized_name = l.normalized_name')->fetchColumn();
            $this->info('Matched to Jellyfin', number_format($matched) . ' of the loaded artists are in your Jellyfin index.');
        }

        $this->info('Recommendation bias', $lf->bias() > 0 ? $lf->bias() . '% of seed artists come from your most played.' : 'Off.');
    }

    // ---------------------------------------------------------------- engines

    private function engines(): void
    {
        $mode = $this->settings->get('discovery_mode', 'auto') ?: 'auto';
        $labels = ['auto' => 'Auto (Last.fm → Deezer → ListenBrainz/MusicBrainz)', 'deezer' => 'Deezer', 'lastfm' => 'Last.fm', 'open' => 'ListenBrainz + MusicBrainz'];
        $this->info('Engine setting', $labels[$mode] ?? $mode);
        $working = 0;

        // Deezer related artists
        $dz = HttpClient::getJson('https://api.deezer.com/search/artist?' . http_build_query(['q' => self::TEST_ARTIST, 'limit' => 1]), [], 8);
        $id = (int)($dz['json']['data'][0]['id'] ?? 0);
        if ($id > 0) {
            $rel = HttpClient::getJson('https://api.deezer.com/artist/' . $id . '/related?limit=5', [], 8);
            $n = count($rel['json']['data'] ?? []);
            if ($n > 0) {
                $working++;
                $this->ok('Deezer', "Related artists lookup works ($n results for " . self::TEST_ARTIST . ').');
            } else {
                $this->fail('Deezer', 'Artist found but related artists failed: ' . self::httpProblem($rel) . '.', 'Usually temporary; Deezer may be rate limiting this server.');
            }
        } else {
            $this->fail('Deezer', 'Search failed: ' . self::httpProblem($dz) . (isset($dz['json']['error']) ? ' · ' . json_encode($dz['json']['error']) : '') . '.',
                'Check this server can reach api.deezer.com (some hosts block outbound requests).');
        }

        // Last.fm similar artists
        $key = trim($this->settings->get('lastfm_api_key', ''));
        if ($key !== '') {
            $sim = HttpClient::getJson('https://ws.audioscrobbler.com/2.0/?' . http_build_query([
                'method' => 'artist.getsimilar', 'artist' => self::TEST_ARTIST, 'limit' => 5, 'api_key' => $key, 'format' => 'json',
            ]), [], 10);
            $n = count($sim['json']['similarartists']['artist'] ?? []);
            if ($n > 0) {
                $working++;
                $this->ok('Last.fm similar artists', "Works ($n results).");
            } else {
                $this->fail('Last.fm similar artists', 'Failed: ' . (($sim['json']['message'] ?? '') ?: self::httpProblem($sim)) . '.', 'See the Last.fm group above.');
            }
        } else {
            $mode === 'lastfm'
                ? $this->fail('Last.fm similar artists', 'Selected as the engine, but no Last.fm API key is set.', 'Add a key in Settings → Services → Last.fm, or pick another engine in Discovery.')
                : $this->skip('Last.fm similar artists', 'No API key; Auto mode skips it.');
        }

        // MusicBrainz + ListenBrainz
        $ua = ['User-Agent' => 'Musca/1.0 (diagnostics)'];
        $mb = HttpClient::getJson('https://musicbrainz.org/ws/2/artist/?' . http_build_query(['query' => 'artist:"' . self::TEST_ARTIST . '"', 'fmt' => 'json', 'limit' => 1]), $ua, 10);
        $mbid = (string)($mb['json']['artists'][0]['id'] ?? '');
        if ($mbid !== '') {
            $lb = HttpClient::getJson('https://labs.api.listenbrainz.org/similar-artists/json?' . http_build_query([
                'artist_mbids' => $mbid, 'algorithm' => 'session_based_days_7500_session_300_contribution_5_threshold_10_limit_100_filter_True_skip_30',
            ]), $ua, 12);
            if ($lb['status'] === 200 && is_array($lb['json'])) {
                $working++;
                $this->ok('MusicBrainz + ListenBrainz', 'Artist lookup and similar artists work.');
            } else {
                $this->warn('MusicBrainz + ListenBrainz', 'MusicBrainz works; ListenBrainz similar artists failed: ' . self::httpProblem($lb) . '. Genre-tag fallback is used instead.');
                $working++;
            }
        } elseif ($mb['status'] === 503) {
            // MusicBrainz answers 503 when it is rate limiting (busy, or too many requests from this server's IP).
            $this->warn('MusicBrainz + ListenBrainz', 'MusicBrainz is rate limiting this server right now (HTTP 503).',
                'Usually temporary; run the checks again in a minute. Deezer and Last.fm cover recommendations meanwhile.');
            $working++;
        } else {
            $this->fail('MusicBrainz + ListenBrainz', 'MusicBrainz search failed: ' . self::httpProblem($mb) . '.', 'Check this server can reach musicbrainz.org.');
        }

        if ($working === 0) {
            $this->fail('Engines available', 'No recommendation source works, so playlists cannot be generated.', 'Fix the network or key problems above.');
        }

        // Seeds and settings
        $artists = (int)$this->pdo->query('SELECT COUNT(*) FROM library_artists')->fetchColumn();
        $artists >= 5
            ? $this->ok('Seed artists', number_format($artists) . ' artists available to seed recommendations')
            : $this->fail('Seed artists', "Only $artists artists in the index (5 needed per playlist).", 'Sync the Jellyfin library in Settings → Library.');

        $size = (int)($this->settings->get('daily_track_count', '20') ?: 20);
        $this->info('Playlist size', "$size tracks · " . ($this->settings->get('exclude_known_artists', '1') === '0' ? 'known artists allowed' : 'new artists prioritised'));

        $bst = $this->pdo->prepare('SELECT COUNT(*) FROM unplayable_tracks WHERE created_at >= :since');
        $bst->execute([':since' => gmdate('c', time() - 30 * 86400)]);
        $blocked = (int)$bst->fetchColumn();
        $this->info('Skipped tracks', number_format($blocked) . ' tracks are on the unplayable list (not suggested again for 30 days).');

        $pl = $this->pdo->query('SELECT p.id, p.created_at, (SELECT COUNT(*) FROM playlist_tracks t WHERE t.playlist_id = p.id) AS n FROM playlists p ORDER BY p.id DESC LIMIT 1')->fetch();
        if (!$pl) {
            $this->warn('Latest playlist', 'None generated yet.', 'Press Generate on the playlist screen.');
        } else {
            $n = (int)$pl['n'];
            $txt = "$n of $size tracks · generated " . self::ago((string)$pl['created_at']);
            $n < $size
                ? $this->warn('Latest playlist', $txt, 'Fewer playable tracks were found than requested. Check the YouTube group; press Generate to try again.')
                : $this->ok('Latest playlist', $txt);
        }
    }
}
