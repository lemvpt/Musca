<?php
declare(strict_types=1);

namespace Musca;

use PDO;

final class Auth
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function hasAnyUsers(): bool
    {
        $count = (int)$this->pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        return $count > 0;
    }

    public function currentUser(): ?array
    {
        if (empty($_SESSION['user_id'])) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id, username, role, is_active, created_at, last_login_at FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => (int)$_SESSION['user_id']]);
        $user = $stmt->fetch();
        if (!$user || (int)$user['is_active'] !== 1) {
            unset($_SESSION['user_id']);
            return null;
        }
        return $user;
    }

    private const REMEMBER_COOKIE = 'musca_rm';
    /** An old token still works this long after it was replaced: pages send several requests at once. */
    private const REPLACED_GRACE = 120;

    private static function rememberLifetime(): int
    {
        return max(86400, (int)(App::$config['session']['remember_lifetime'] ?? 86400 * 60));
    }

    /** Gives this browser a "remember me" cookie for the user (replacing the one it had). */
    public function issueRememberToken(int $userId): void
    {
        $this->forgetRememberCookie(false);
        $selector = bin2hex(random_bytes(9));
        $validator = bin2hex(random_bytes(32));
        $expires = time() + self::rememberLifetime();
        $this->pdo->prepare(
            'INSERT INTO remember_tokens (selector, validator_hash, user_id, expires_at, created_at) VALUES (:s, :h, :u, :e, :c)'
        )->execute([':s' => $selector, ':h' => hash('sha256', $validator), ':u' => $userId, ':e' => $expires, ':c' => time()]);
        setcookie(self::REMEMBER_COOKIE, $selector . ':' . $validator, App::cookieOptions($expires));
        $_COOKIE[self::REMEMBER_COOKIE] = $selector . ':' . $validator;
        // Tidy up expired and long-replaced tokens.
        $this->pdo->prepare('DELETE FROM remember_tokens WHERE expires_at < :now OR (replaced_at IS NOT NULL AND replaced_at < :old)')
            ->execute([':now' => time(), ':old' => time() - self::REPLACED_GRACE]);
    }

    /**
     * Signs the browser in from its "remember me" cookie when its session is gone. Each use swaps
     * the token for a new one. A right selector with a wrong validator means a copied cookie: all
     * of that user's tokens are then cancelled.
     */
    public function loginFromRememberCookie(): void
    {
        $raw = (string)($_COOKIE[self::REMEMBER_COOKIE] ?? '');
        if (!preg_match('/^([a-f0-9]{18}):([a-f0-9]{64})$/', $raw, $m)) {
            return;
        }
        try {
            $st = $this->pdo->prepare('SELECT * FROM remember_tokens WHERE selector = :s LIMIT 1');
            $st->execute([':s' => $m[1]]);
            $row = $st->fetch();
            if (!$row) {
                $this->clearRememberCookie();
                return;
            }
            if (!hash_equals((string)$row['validator_hash'], hash('sha256', $m[2]))) {
                $this->pdo->prepare('DELETE FROM remember_tokens WHERE user_id = :u')->execute([':u' => (int)$row['user_id']]);
                $this->clearRememberCookie();
                return;
            }
            $replaced = $row['replaced_at'] !== null;
            if ((int)$row['expires_at'] < time() || ($replaced && (int)$row['replaced_at'] < time() - self::REPLACED_GRACE)) {
                $this->forgetRememberCookie(true);
                return;
            }
            $u = $this->pdo->prepare('SELECT id, is_active FROM users WHERE id = :id LIMIT 1');
            $u->execute([':id' => (int)$row['user_id']]);
            $user = $u->fetch();
            if (!$user || (int)$user['is_active'] !== 1) {
                $this->forgetRememberCookie(true);
                return;
            }
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['user_id'] = (int)$user['id'];
            $_SESSION['cookie_renewed_at'] = time();
            if (!$replaced) {
                // Swap for a fresh token; the old one keeps working briefly for requests already sent.
                $this->pdo->prepare('UPDATE remember_tokens SET replaced_at = :t WHERE selector = :s')->execute([':t' => time(), ':s' => $m[1]]);
                unset($_COOKIE[self::REMEMBER_COOKIE]);
                $this->issueRememberToken((int)$user['id']);
            }
        } catch (\Throwable $e) {
            // A broken token never blocks the page: the user just signs in again.
        }
    }

    /** Removes this browser's token (and cookie). */
    private function forgetRememberCookie(bool $clearCookie): void
    {
        $raw = (string)($_COOKIE[self::REMEMBER_COOKIE] ?? '');
        if (preg_match('/^([a-f0-9]{18}):/', $raw, $m)) {
            $this->pdo->prepare('DELETE FROM remember_tokens WHERE selector = :s')->execute([':s' => $m[1]]);
        }
        if ($clearCookie) {
            $this->clearRememberCookie();
        }
    }

    private function clearRememberCookie(): void
    {
        if (!headers_sent()) {
            setcookie(self::REMEMBER_COOKIE, '', App::cookieOptions(time() - 42000));
        }
        unset($_COOKIE[self::REMEMBER_COOKIE]);
    }

    public function forgetUserTokens(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM remember_tokens WHERE user_id = :u')->execute([':u' => $userId]);
    }

    public function rememberTokenCount(): int
    {
        return (int)$this->pdo->query('SELECT COUNT(*) FROM remember_tokens WHERE expires_at >= ' . time() . ' AND replaced_at IS NULL')->fetchColumn();
    }

    public function csrfToken(): string
    {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return (string)$_SESSION['csrf_token'];
    }

    public function verifyCsrf(?string $token): bool
    {
        if (!$token || empty($_SESSION['csrf_token'])) {
            return false;
        }
        return hash_equals((string)$_SESSION['csrf_token'], $token);
    }

    public function setupInitialAdmin(string $username, string $password): array
    {
        if ($this->hasAnyUsers()) {
            return ['ok' => false, 'error' => 'Initial admin account already exists.'];
        }
        return $this->createUser($username, $password, 'admin', true);
    }

    public function createUser(string $username, string $password, string $role = 'user', bool $autoLogin = false): array
    {
        $username = trim($username);
        if (!preg_match('/^[a-zA-Z0-9._-]{3,40}$/', $username)) {
            return ['ok' => false, 'error' => 'Username must be 3-40 characters (letters, numbers, . _ -).'];
        }
        if (strlen($password) < 8) {
            return ['ok' => false, 'error' => 'Password must be at least 8 characters.'];
        }
        $role = ($role === 'admin') ? 'admin' : 'user';

        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
        $stmt->execute([':u' => $username]);
        if ($stmt->fetch()) {
            return ['ok' => false, 'error' => 'Username already exists.'];
        }

        $algo = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_BCRYPT;
        $hash = password_hash($password, $algo);
        $now = gmdate('c');

        $ins = $this->pdo->prepare(
            'INSERT INTO users (username, password_hash, role, is_active, created_at) VALUES (:u, :h, :r, 1, :c)'
        );
        $ins->execute([
            ':u' => $username,
            ':h' => $hash,
            ':r' => $role,
            ':c' => $now,
        ]);

        $id = (int)$this->pdo->lastInsertId();
        if ($autoLogin) {
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_regenerate_id(true);
            }
            $_SESSION['user_id'] = $id;
            $this->pdo->prepare('UPDATE users SET last_login_at = :t WHERE id = :id')->execute([':t' => $now, ':id' => $id]);
            $this->issueRememberToken($id);
        }

        return ['ok' => true, 'id' => $id, 'username' => $username, 'role' => $role];
    }

    public function login(string $username, string $password, string $ip): array
    {
        $now = time();
        $stmt = $this->pdo->prepare('SELECT attempts, locked_until FROM login_attempts WHERE ip_address = :ip LIMIT 1');
        $stmt->execute([':ip' => $ip]);
        $attemptRow = $stmt->fetch();

        if ($attemptRow && (int)$attemptRow['locked_until'] > $now) {
            $wait = (int)$attemptRow['locked_until'] - $now;
            return ['ok' => false, 'error' => "Too many failed attempts. Try again in {$wait}s."];
        }

        $userStmt = $this->pdo->prepare('SELECT id, username, password_hash, role, is_active FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
        $userStmt->execute([':u' => trim($username)]);
        $user = $userStmt->fetch();

        if (!$user || (int)$user['is_active'] !== 1 || !password_verify($password, (string)$user['password_hash'])) {
            $attempts = $attemptRow ? ((int)$attemptRow['attempts'] + 1) : 1;
            $lockedUntil = ($attempts >= 5) ? ($now + 300) : 0;
            $this->upsertLoginAttempt($ip, $attempts, $lockedUntil, $now);
            return ['ok' => false, 'error' => 'Invalid credentials or disabled account.'];
        }

        $this->pdo->prepare('DELETE FROM login_attempts WHERE ip_address = :ip')->execute([':ip' => $ip]);

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['cookie_renewed_at'] = time();
        $this->pdo->prepare('UPDATE users SET last_login_at = :t WHERE id = :id')->execute([
            ':t' => gmdate('c'),
            ':id' => (int)$user['id'],
        ]);
        $this->issueRememberToken((int)$user['id']);

        return [
            'ok' => true,
            'user' => [
                'id' => (int)$user['id'],
                'username' => $user['username'],
                'role' => $user['role'],
            ],
        ];
    }

    private function upsertLoginAttempt(string $ip, int $attempts, int $lockedUntil, int $now): void
    {
        $exists = $this->pdo->prepare('SELECT 1 FROM login_attempts WHERE ip_address = :ip');
        $exists->execute([':ip' => $ip]);
        if ($exists->fetch()) {
            $u = $this->pdo->prepare('UPDATE login_attempts SET attempts = :a, locked_until = :l, updated_at = :u WHERE ip_address = :ip');
            $u->execute([':a' => $attempts, ':l' => $lockedUntil, ':u' => $now, ':ip' => $ip]);
        } else {
            $i = $this->pdo->prepare('INSERT INTO login_attempts (ip_address, attempts, locked_until, updated_at) VALUES (:ip, :a, :l, :u)');
            $i->execute([':ip' => $ip, ':a' => $attempts, ':l' => $lockedUntil, ':u' => $now]);
        }
    }

    public function logout(): void
    {
        $this->forgetRememberCookie(true);
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
    }

    public function listUsers(): array
    {
        return $this->pdo->query(
            'SELECT id, username, role, is_active, created_at, last_login_at FROM users ORDER BY id ASC'
        )->fetchAll();
    }

    public function toggleUser(int $id, int $actorId): array
    {
        if ($id === $actorId) {
            return ['ok' => false, 'error' => 'Cannot disable your own active account.'];
        }
        $stmt = $this->pdo->prepare('SELECT id, is_active FROM users WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['ok' => false, 'error' => 'User not found.'];
        }
        $next = ((int)$row['is_active'] === 1) ? 0 : 1;
        $this->pdo->prepare('UPDATE users SET is_active = :a WHERE id = :id')->execute([':a' => $next, ':id' => $id]);
        if ($next === 0) {
            $this->forgetUserTokens($id);
        }
        return ['ok' => true, 'is_active' => $next];
    }

    public function deleteUser(int $id, int $actorId): array
    {
        if ($id === $actorId) {
            return ['ok' => false, 'error' => 'Cannot delete your own active account.'];
        }
        $this->forgetUserTokens($id);
        $this->pdo->prepare('DELETE FROM favourites WHERE user_id = :id')->execute([':id' => $id]);
        $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        return ['ok' => true];
    }
}
