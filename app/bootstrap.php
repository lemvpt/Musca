<?php
declare(strict_types=1);

namespace Musca;

use PDO;

spl_autoload_register(static function (string $class): void {
    $prefix = 'Musca\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $rel = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $rel) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

final class App
{
    public static array $config = [];
    public static PDO $pdo;
    public static Crypto $crypto;
    public static SettingsRepo $settings;
    public static Auth $auth;
    /** Folder holding Musca's own session files, '' when PHP's default is used. */
    public static string $sessionDir = '';

    public static function boot(bool $isWeb = true): void
    {
        self::$config = require __DIR__ . '/../config/config.php';
        self::$pdo = Database::connect(self::$config);
        self::$crypto = new Crypto(self::$config);
        self::$settings = new SettingsRepo(self::$pdo, self::$crypto);
        self::$auth = new Auth(self::$pdo);

        if ($isWeb && session_status() === PHP_SESSION_NONE) {
            $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
            $life = self::sessionLifetime();
            session_name(self::$config['session']['name'] ?? 'musca_sid');
            session_set_cookie_params([
                'lifetime' => $life,
                'path' => self::basePath(),
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            // Sessions live in Musca's own private folder, kept as long as the cookie: the host's
            // shared session folder is often emptied after 24 minutes without a visit.
            $dir = rtrim((string)(self::$config['data_dir'] ?? ''), '/');
            if ($dir !== '' && is_dir($dir)) {
                $dir .= '/sessions';
                if ((is_dir($dir) || @mkdir($dir, 0700, true)) && is_writable($dir)) {
                    session_save_path($dir);
                    @ini_set('session.gc_probability', '1');
                    @ini_set('session.gc_divisor', '100');
                    self::$sessionDir = $dir;
                }
            }
            @ini_set('session.gc_maxlifetime', (string)$life);
            session_start();

            if (!empty($_SESSION['user_id'])) {
                // Sliding expiry: renew the cookie (at most hourly), so the days count from the last visit.
                if ((int)($_SESSION['cookie_renewed_at'] ?? 0) < time() - 3600) {
                    $_SESSION['cookie_renewed_at'] = time();
                    setcookie(session_name(), session_id(), self::cookieOptions(time() + $life));
                }
            } else {
                // Session gone (expired, server cleared): sign back in from the "remember me" cookie.
                self::$auth->loginFromRememberCookie();
            }
        }
    }

    public static function sessionLifetime(): int
    {
        return max(3600, (int)(self::$config['session']['lifetime'] ?? 1209600));
    }

    /** Options for Musca's cookies: this folder only, https-only when served over https, not readable by scripts. */
    public static function cookieOptions(int $expires): array
    {
        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        return [
            'expires' => $expires,
            'path' => self::basePath(),
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    public static function jsonResponse(array $data, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
        echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    public static function readJsonBody(): array
    {
        $raw = file_get_contents('php://input');
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function requireAuth(): array
    {
        $user = self::$auth->currentUser();
        if (!$user) {
            self::jsonResponse(['ok' => false, 'error' => 'Unauthorized'], 401);
        }
        return $user;
    }

    public static function requireAdmin(): array
    {
        $user = self::requireAuth();
        if (($user['role'] ?? '') !== 'admin') {
            self::jsonResponse(['ok' => false, 'error' => 'Forbidden: Admin access required'], 403);
        }
        return $user;
    }

    public static function requireCsrf(): void
    {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
        if (!self::$auth->verifyCsrf($token)) {
            self::jsonResponse(['ok' => false, 'error' => 'Invalid CSRF token'], 403);
        }
    }

    public static function normalizeText(string $str): string
    {
        $str = mb_strtolower(trim($str), 'UTF-8');
        $str = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $str) ?? $str;
        $str = preg_replace('/\s+/u', ' ', $str) ?? $str;
        return trim($str);
    }

    public static function basePath(): string
    {
        if (PHP_SAPI === 'cli') {
            return '/';
        }
        $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '/'));
        $dir = rtrim(dirname($scriptName), '/');
        $dir = preg_replace('#/api$#', '', $dir) ?? $dir;
        $dir = rtrim($dir, '/');
        return $dir === '' ? '/' : ($dir . '/');
    }

    public static function baseUrl(): string
    {
        $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')) ? 'https' : 'http';
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        return $scheme . '://' . $host . rtrim(self::basePath(), '/');
    }
}
