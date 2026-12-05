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
            session_name(self::$config['session']['name'] ?? 'musca_sid');
            session_set_cookie_params([
                'lifetime' => (int)(self::$config['session']['lifetime'] ?? 1209600),
                'path' => self::basePath(),
                'secure' => $isHttps,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
            session_start();
        }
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
