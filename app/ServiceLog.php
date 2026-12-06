<?php
declare(strict_types=1);

namespace Musca;

use Throwable;

/**
 * Records problems reaching outside services (Jellyfin, YouTube, the recommendation engines,
 * Lidarr...) for Settings › Logs. The same error repeated within an hour is counted on one row.
 * Only the host and path are kept, never the query string, which can hold API keys.
 */
final class ServiceLog
{
    private const MAX_ROWS = 500;
    private const REPEAT_WINDOW = 3600;

    private const HOSTS = [
        'api.deezer.com' => 'Deezer',
        'ws.audioscrobbler.com' => 'Last.fm',
        'labs.api.listenbrainz.org' => 'ListenBrainz',
        'api.listenbrainz.org' => 'ListenBrainz',
        'musicbrainz.org' => 'MusicBrainz',
        'www.googleapis.com' => 'YouTube API',
        'www.youtube.com' => 'YouTube',
        'oauth2.googleapis.com' => 'Google sign-in',
        'api.song.link' => 'song.link',
        'open.spotify.com' => 'Spotify',
    ];

    /** Is this answer a real problem worth logging? */
    public static function isProblem(string $url, int $status, ?string $error): bool
    {
        if ($error !== null || $status === 0) {
            return true;
        }
        // oEmbed answers 401 / 403 / 404 to mean "this video can't be embedded": an expected result.
        if (str_contains($url, '/oembed')) {
            return $status >= 500 || $status === 429;
        }
        return $status === 401 || $status === 403 || $status === 429 || $status >= 500;
    }

    public static function record(string $url, int $status, ?string $error, ?array $json): void
    {
        try {
            $pdo = App::$pdo ?? null;
            if ($pdo === null) {
                return;
            }
            $parts = parse_url($url) ?: [];
            $host = strtolower((string)($parts['host'] ?? ''));
            $path = (string)($parts['path'] ?? '/');
            $service = self::serviceFor($host);
            $message = self::message($status, $error, $json);
            $now = gmdate('c');

            $find = $pdo->prepare(
                'SELECT id FROM service_log WHERE service = :s AND message = :m AND last_at >= :since ORDER BY id DESC LIMIT 1'
            );
            $find->execute([':s' => $service, ':m' => $message, ':since' => gmdate('c', time() - self::REPEAT_WINDOW)]);
            $id = $find->fetchColumn();
            if ($id) {
                $pdo->prepare('UPDATE service_log SET hits = hits + 1, last_at = :t, path = :p WHERE id = :id')
                    ->execute([':t' => $now, ':p' => mb_substr($path, 0, 250), ':id' => (int)$id]);
                return;
            }
            $pdo->prepare(
                'INSERT INTO service_log (service, http_status, message, host, path, hits, first_at, last_at)
                 VALUES (:s, :st, :m, :h, :p, 1, :t, :t)'
            )->execute([
                ':s' => $service,
                ':st' => $status,
                ':m' => $message,
                ':h' => mb_substr($host, 0, 190),
                ':p' => mb_substr($path, 0, 250),
                ':t' => $now,
            ]);
            $max = (int)$pdo->lastInsertId();
            if ($max > self::MAX_ROWS) {
                $pdo->exec('DELETE FROM service_log WHERE id <= ' . ($max - self::MAX_ROWS));
            }
        } catch (Throwable $e) {
            // Logging must never break the request that failed.
        }
    }

    public static function recent(int $limit = 100): array
    {
        $st = App::$pdo->prepare('SELECT * FROM service_log ORDER BY last_at DESC, id DESC LIMIT ' . max(1, $limit));
        $st->execute();
        return $st->fetchAll();
    }

    private static function serviceFor(string $host): string
    {
        if (isset(self::HOSTS[$host])) {
            return self::HOSTS[$host];
        }
        $own = [
            'jellyfin_url' => 'Jellyfin',
            'lidarr_url' => 'Lidarr',
            'ytmusic_bridge_url' => 'ytmusicapi bridge',
        ];
        foreach ($own as $key => $name) {
            $h = strtolower((string)parse_url((string)App::$settings->get($key), PHP_URL_HOST));
            if ($h !== '' && $h === $host) {
                return $name;
            }
        }
        return $host !== '' ? $host : 'Unknown service';
    }

    private static function message(int $status, ?string $error, ?array $json): string
    {
        if ($error !== null) {
            $msg = $status > 0 ? "HTTP {$status}: {$error}" : $error;
        } else {
            $detail = '';
            if (is_array($json)) {
                $first = array_is_list($json) ? ($json[0] ?? []) : $json;
                $cand = [
                    $first['error']['message'] ?? null,
                    $first['error_description'] ?? null,
                    $first['message'] ?? null,
                    $first['errorMessage'] ?? null,
                    is_string($first['error'] ?? null) ? $first['error'] : null,
                ];
                foreach ($cand as $c) {
                    if (is_string($c) && trim($c) !== '') {
                        $detail = trim(strip_tags($c));
                        break;
                    }
                }
            }
            $label = [401 => 'login refused', 403 => 'access refused', 429 => 'too many requests'][$status]
                ?? ($status >= 500 ? 'server error' : 'error');
            $msg = "HTTP {$status} ({$label})" . ($detail !== '' ? ": {$detail}" : '');
        }
        // Never keep anything that looks like a key or token.
        $msg = preg_replace('/(key|token|secret|password)=[^&\s]+/i', '$1=…', $msg) ?? $msg;
        return mb_substr($msg, 0, 300);
    }
}
