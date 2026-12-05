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
        $this->pdo->prepare('UPDATE users SET last_login_at = :t WHERE id = :id')->execute([
            ':t' => gmdate('c'),
            ':id' => (int)$user['id'],
        ]);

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
        return ['ok' => true, 'is_active' => $next];
    }

    public function deleteUser(int $id, int $actorId): array
    {
        if ($id === $actorId) {
            return ['ok' => false, 'error' => 'Cannot delete your own active account.'];
        }
        $this->pdo->prepare('DELETE FROM users WHERE id = :id')->execute([':id' => $id]);
        return ['ok' => true];
    }
}
