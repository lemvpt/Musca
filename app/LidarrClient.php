<?php
declare(strict_types=1);

namespace Musca;

/**
 * Talks to a self-hosted Lidarr (API v1) to add artists for monitoring.
 * The API key goes in X-Api-Key. Username / password are optional: they are sent as
 * HTTP Basic auth, for a Lidarr that sits behind a reverse proxy asking for a login.
 */
final class LidarrClient
{
    private SettingsRepo $settings;

    public function __construct(SettingsRepo $settings)
    {
        $this->settings = $settings;
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== '' && $this->settings->get('lidarr_api_key') !== '';
    }

    public function status(): array
    {
        return [
            'configured' => $this->isConfigured(),
            'url' => $this->baseUrl(),
        ];
    }

    /** Connection check plus the root folders and profiles the settings form offers. */
    public function test(): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Enter the Lidarr server URL and API key first.'];
        }
        $sys = $this->call('GET', '/system/status');
        if (!$sys['ok']) {
            return $sys;
        }
        $roots = $this->call('GET', '/rootfolder');
        $quality = $this->call('GET', '/qualityprofile');
        $meta = $this->call('GET', '/metadataprofile');

        return [
            'ok' => true,
            'version' => (string)($sys['data']['version'] ?? ''),
            'root_folders' => array_values(array_map(static fn($r) => [
                'path' => (string)($r['path'] ?? ''),
                'name' => (string)($r['name'] ?? ''),
            ], is_array($roots['data'] ?? null) ? $roots['data'] : [])),
            'quality_profiles' => self::idNames($quality['data'] ?? null),
            'metadata_profiles' => self::idNames($meta['data'] ?? null),
        ];
    }

    /** Normalised names of every artist already in Lidarr, so the player can show "in library". */
    public function libraryArtists(): array
    {
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Lidarr is not set up.'];
        }
        $res = $this->call('GET', '/artist', null, 30);
        if (!$res['ok']) {
            return $res;
        }
        $names = [];
        foreach ((array)$res['data'] as $a) {
            $n = App::normalizeText((string)($a['artistName'] ?? ''));
            if ($n !== '') {
                $names[$n] = true;
            }
        }
        return ['ok' => true, 'artists' => array_keys($names)];
    }

    /** Finds the artist in Lidarr's metadata and adds it to the library, monitored. */
    public function addArtist(string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            return ['ok' => false, 'error' => 'No artist to add.'];
        }
        if (!$this->isConfigured()) {
            return ['ok' => false, 'error' => 'Set up Lidarr in Settings › Services › Lidarr first.'];
        }

        $look = $this->call('GET', '/artist/lookup?term=' . rawurlencode($name), null, 30);
        if (!$look['ok']) {
            return $look;
        }
        $results = is_array($look['data']) ? $look['data'] : [];
        if (!$results) {
            return ['ok' => false, 'error' => "Lidarr found no artist called {$name}."];
        }
        $want = App::normalizeText($name);
        $match = null;
        foreach ($results as $r) {
            if (App::normalizeText((string)($r['artistName'] ?? '')) === $want) {
                $match = $r;
                break;
            }
        }
        if ($match === null) {
            return ['ok' => false, 'error' => "Lidarr has no exact match for {$name}. Closest: " . (string)($results[0]['artistName'] ?? '?') . '.'];
        }
        if (!empty($match['id'])) {
            return ['ok' => true, 'already' => true, 'artist' => (string)$match['artistName']];
        }

        $defaults = $this->addDefaults();
        if (!$defaults['ok']) {
            return $defaults;
        }

        $payload = $match;
        unset($payload['id']);
        $payload['qualityProfileId'] = $defaults['quality'];
        $payload['metadataProfileId'] = $defaults['metadata'];
        $payload['rootFolderPath'] = $defaults['root'];
        $payload['monitored'] = true;
        $payload['monitorNewItems'] = 'all';
        $payload['addOptions'] = [
            'monitor' => 'all',
            'searchForMissingAlbums' => $this->settings->get('lidarr_search_on_add', '1') === '1',
        ];

        $add = $this->call('POST', '/artist', $payload, 30);
        if (!$add['ok']) {
            return $add;
        }
        return ['ok' => true, 'already' => false, 'artist' => (string)($add['data']['artistName'] ?? $match['artistName'])];
    }

    /** Root folder and profiles from the settings, else the root folder's own defaults. */
    private function addDefaults(): array
    {
        $root = $this->settings->get('lidarr_root_folder');
        $quality = (int)$this->settings->get('lidarr_quality_profile');
        $meta = (int)$this->settings->get('lidarr_metadata_profile');
        if ($root !== '' && $quality > 0 && $meta > 0) {
            return ['ok' => true, 'root' => $root, 'quality' => $quality, 'metadata' => $meta];
        }

        $roots = $this->call('GET', '/rootfolder');
        if (!$roots['ok']) {
            return $roots;
        }
        $list = is_array($roots['data']) ? $roots['data'] : [];
        $chosen = null;
        foreach ($list as $r) {
            if ($root === '' || (string)($r['path'] ?? '') === $root) {
                $chosen = $r;
                break;
            }
        }
        if ($chosen === null) {
            return ['ok' => false, 'error' => 'Lidarr has no root folder. Add one in Lidarr first.'];
        }
        if ($quality <= 0) {
            $quality = (int)($chosen['defaultQualityProfileId'] ?? 0) ?: $this->firstId('/qualityprofile');
        }
        if ($meta <= 0) {
            $meta = (int)($chosen['defaultMetadataProfileId'] ?? 0) ?: $this->firstId('/metadataprofile');
        }
        if ($quality <= 0 || $meta <= 0) {
            return ['ok' => false, 'error' => 'Choose a quality and metadata profile in Settings › Services › Lidarr.'];
        }
        return ['ok' => true, 'root' => (string)$chosen['path'], 'quality' => $quality, 'metadata' => $meta];
    }

    private function firstId(string $path): int
    {
        $res = $this->call('GET', $path);
        return (int)(($res['data'][0]['id'] ?? 0));
    }

    private static function idNames($data): array
    {
        $out = [];
        foreach (is_array($data) ? $data : [] as $p) {
            $out[] = ['id' => (int)($p['id'] ?? 0), 'name' => (string)($p['name'] ?? '')];
        }
        return $out;
    }

    private function baseUrl(): string
    {
        $url = rtrim(trim($this->settings->get('lidarr_url')), '/');
        if (str_ends_with($url, '/api/v1')) {
            $url = substr($url, 0, -7);
        }
        return $url;
    }

    private function call(string $method, string $path, ?array $body = null, int $timeout = 15): array
    {
        $headers = [
            'Accept' => 'application/json',
            'X-Api-Key' => str_replace(["\r", "\n"], '', $this->settings->get('lidarr_api_key')),
        ];
        $user = $this->settings->get('lidarr_username');
        if ($user !== '') {
            $headers['Authorization'] = 'Basic ' . base64_encode($user . ':' . $this->settings->get('lidarr_password'));
        }
        $json = null;
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
            $json = json_encode($body, JSON_UNESCAPED_SLASHES);
        }
        $res = HttpClient::request($method, $this->baseUrl() . '/api/v1' . $path, $headers, $json, $timeout);

        if ($res['error'] !== null) {
            return ['ok' => false, 'error' => 'Could not reach Lidarr: ' . $res['error']];
        }
        $status = (int)$res['status'];
        if ($status === 401 || $status === 403) {
            return ['ok' => false, 'error' => "Lidarr refused the login (HTTP {$status}). Check the API key, and the username and password if a proxy asks for them."];
        }
        if ($status < 200 || $status >= 300) {
            $msg = '';
            if (is_array($res['json'])) {
                $first = $res['json'][0] ?? $res['json'];
                $msg = (string)($first['errorMessage'] ?? $first['message'] ?? '');
            }
            return ['ok' => false, 'error' => "Lidarr returned HTTP {$status}" . ($msg !== '' ? ": {$msg}" : '.')];
        }
        if ($res['json'] === null) {
            return ['ok' => false, 'error' => 'Lidarr sent back something that is not JSON. Is the URL right?'];
        }
        return ['ok' => true, 'data' => $res['json']];
    }
}
