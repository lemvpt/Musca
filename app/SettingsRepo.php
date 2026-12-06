<?php
declare(strict_types=1);

namespace Musca;

use PDO;

final class SettingsRepo
{
    public const SECRET_KEYS = [
        'jellyfin_api_key',
        'youtube_api_key',
        'ytmusic_cookie',
        'ytmusic_bridge_token',
        'lastfm_api_key',
        'lidarr_api_key',
        'lidarr_password',
        'youtube_oauth_client_secret',
        'youtube_refresh_token',
    ];

    public const PUBLIC_KEYS = [
        'jellyfin_url',
        'jellyfin_user_id',
        'jellyfin_library_id',
        'ytmusic_account_email',
        'ytmusic_bridge_url',
        'discovery_mode',
        'daily_track_count',
        'exclude_known_artists',
        'last_library_sync_at',
        'lastfm_username',
        'lastfm_bias',
        'lastfm_period',
        'lastfm_synced_at',
        'lidarr_url',
        'lidarr_username',
        'lidarr_root_folder',
        'lidarr_quality_profile',
        'lidarr_metadata_profile',
        'lidarr_search_on_add',
        'youtube_oauth_client_id',
        'youtube_export_enabled',
        'youtube_export_privacy',
        'youtube_channel_title',
        'youtube_oauth_error',
        'youtube_export_since',
    ];

    private PDO $pdo;
    private Crypto $crypto;

    public function __construct(PDO $pdo, Crypto $crypto)
    {
        $this->pdo = $pdo;
        $this->crypto = $crypto;
    }

    public function get(string $key, string $default = ''): string
    {
        $stmt = $this->pdo->prepare('SELECT setting_value, is_secret FROM settings WHERE setting_key = :k LIMIT 1');
        $stmt->execute([':k' => $key]);
        $row = $stmt->fetch();
        if (!$row) {
            return $default;
        }
        $val = (string)$row['setting_value'];
        if ((int)$row['is_secret'] === 1 && $val !== '') {
            return $this->crypto->decrypt($val);
        }
        return $val;
    }

    public function set(string $key, string $value): void
    {
        $isSecret = in_array($key, self::SECRET_KEYS, true) ? 1 : 0;
        $stored = ($isSecret === 1 && $value !== '') ? $this->crypto->encrypt($value) : $value;
        $now = gmdate('c');

        $exists = $this->pdo->prepare('SELECT 1 FROM settings WHERE setting_key = :k');
        $exists->execute([':k' => $key]);
        if ($exists->fetch()) {
            $u = $this->pdo->prepare('UPDATE settings SET setting_value = :v, is_secret = :s, updated_at = :t WHERE setting_key = :k');
            $u->execute([':v' => $stored, ':s' => $isSecret, ':t' => $now, ':k' => $key]);
        } else {
            $i = $this->pdo->prepare('INSERT INTO settings (setting_key, setting_value, is_secret, updated_at) VALUES (:k, :v, :s, :t)');
            $i->execute([':k' => $key, ':v' => $stored, ':s' => $isSecret, ':t' => $now]);
        }
    }

    public function getSafeForUi(): array
    {
        $out = [];
        foreach (self::PUBLIC_KEYS as $k) {
            $out[$k] = $this->get($k, '');
        }
        if ($out['daily_track_count'] === '') {
            $out['daily_track_count'] = '20';
        }
        if ($out['exclude_known_artists'] === '') {
            $out['exclude_known_artists'] = '1';
        }
        if ($out['lastfm_bias'] === '') {
            $out['lastfm_bias'] = '0';
        }
        if ($out['lastfm_period'] === '') {
            $out['lastfm_period'] = 'overall';
        }
        if ($out['lidarr_search_on_add'] === '') {
            $out['lidarr_search_on_add'] = '1';
        }
        if ($out['discovery_mode'] === '') {
            $out['discovery_mode'] = 'auto';
        }

        $secrets = [];
        foreach (self::SECRET_KEYS as $k) {
            $val = $this->get($k, '');
            $secrets[$k . '_set'] = ($val !== '');
        }
        $out['secrets'] = $secrets;
        return $out;
    }

    public function saveFromPayload(array $data): void
    {
        foreach (self::PUBLIC_KEYS as $k) {
            if (array_key_exists($k, $data)) {
                $this->set($k, trim((string)$data[$k]));
            }
        }
        foreach (self::SECRET_KEYS as $k) {
            if (array_key_exists($k, $data)) {
                $val = trim((string)$data[$k]);
                if ($val !== '' && $val !== '••••••••') {
                    $this->set($k, $val);
                }
            }
            if (!empty($data[$k . '_clear'])) {
                $this->set($k, '');
            }
        }
    }
}
