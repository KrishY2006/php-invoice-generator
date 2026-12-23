<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Config;
use App\Database;
use App\Middleware\Auth;
use App\Middleware\Csrf;
use PDO;

final class AuthController
{
    private const ATTEMPT_WINDOW_SECONDS = 900;
    private const RETENTION_SECONDS = 86400;
    private const MAX_IP_ATTEMPTS = 5;
    private const MAX_EMAIL_ATTEMPTS = 10;
    private const INVALID_CREDENTIALS_MESSAGE = 'Invalid email or password.';

    private readonly PDO $pdo;

    public function __construct(
        private readonly Config $config,
        ?PDO $pdo = null,
    ) {
        if ($pdo === null) {
            $database = new Database(
                $config->dbPath(),
                $config->basePath() . '/database/schema.sql'
            );
            $pdo = $database->pdo();
        }

        $this->pdo = $pdo;
    }

    public function showLogin(): void
    {
        if (Auth::check()) {
            $this->redirect('/dashboard');

            return;
        }

        $error = $_SESSION['login_error'] ?? null;
        $oldEmail = $_SESSION['login_old_email'] ?? '';
        unset($_SESSION['login_error'], $_SESSION['login_old_email']);

        $csrfToken = Csrf::token();
        $csrfFieldName = Csrf::FIELD_NAME;

        http_response_code(200);
        header('Content-Type: text/html; charset=utf-8');

        require $this->config->basePath() . '/templates/login.php';
    }

    public function login(): void
    {
        $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $normalizedEmail = strtolower($email);
        $adminEmail = strtolower($this->config->adminEmail());

        if ($this->isLockedOut($ip, $normalizedEmail, $adminEmail)) {
            $_SESSION['login_error'] = self::INVALID_CREDENTIALS_MESSAGE;
            $_SESSION['login_old_email'] = $email;

            $this->redirect('/login');

            return;
        }

        if ($email === '' || $password === '') {
            $this->recordFailedAttempt('Email and password are required.', $ip, $normalizedEmail);

            return;
        }

        $emailMatches = strcasecmp($email, $this->config->adminEmail()) === 0;
        $passwordMatches = password_verify($password, $this->config->adminPasswordHash());

        if ($emailMatches && $passwordMatches) {
            session_regenerate_id(true);

            $_SESSION[Auth::SESSION_KEY] = $this->config->adminEmail();
            $_SESSION['authenticated_at'] = time();

            unset($_SESSION['login_error'], $_SESSION['login_old_email']);

            $this->clearFailedAttempts($ip, $normalizedEmail, $adminEmail);

            Csrf::rotate();

            $this->redirect('/dashboard');

            return;
        }

        $this->recordFailedAttempt(self::INVALID_CREDENTIALS_MESSAGE, $ip, $normalizedEmail);
    }

    public function logout(): void
    {
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();

            setcookie(session_name(), '', [
                'expires' => time() - 42000,
                'path' => $params['path'],
                'domain' => $params['domain'],
                'secure' => $params['secure'],
                'httponly' => $params['httponly'],
                'samesite' => $params['samesite'] ?? 'Lax',
            ]);
        }

        session_destroy();

        $this->redirect('/login');
    }

    private function isLockedOut(string $ip, string $email, string $adminEmail): bool
    {
        $windowStart = gmdate('Y-m-d\TH:i:s.v\Z', time() - self::ATTEMPT_WINDOW_SECONDS);

        $statement = $this->pdo->prepare(
            'SELECT
                COALESCE(SUM(CASE WHEN ip = :ip THEN 1 ELSE 0 END), 0) AS ip_attempts,
                COALESCE(SUM(CASE WHEN LOWER(email) IN (:email, :admin_email) THEN 1 ELSE 0 END), 0) AS email_attempts
            FROM login_attempts
            WHERE julianday(attempted_at) >= julianday(:window_start)'
        );
        $statement->execute([
            ':ip' => $ip,
            ':email' => $email,
            ':admin_email' => $adminEmail,
            ':window_start' => $windowStart,
        ]);

        $counts = $statement->fetch();

        return (int) ($counts['ip_attempts'] ?? 0) >= self::MAX_IP_ATTEMPTS
            || (int) ($counts['email_attempts'] ?? 0) >= self::MAX_EMAIL_ATTEMPTS;
    }

    private function recordFailedAttempt(string $message, string $ip, string $email): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO login_attempts (ip, email, attempted_at) VALUES (:ip, :email, :attempted_at)'
        );
        $statement->execute([
            ':ip' => $ip,
            ':email' => $email,
            ':attempted_at' => gmdate('Y-m-d\TH:i:s.v\Z'),
        ]);

        $cutoff = gmdate('Y-m-d\TH:i:s.v\Z', time() - self::RETENTION_SECONDS);
        $this->pdo->prepare(
            'DELETE FROM login_attempts WHERE julianday(attempted_at) < julianday(:cutoff)'
        )->execute([':cutoff' => $cutoff]);

        $_SESSION['login_error'] = $message;
        $_SESSION['login_old_email'] = $email;

        $this->redirect('/login');
    }

    private function clearFailedAttempts(string $ip, string $email, string $adminEmail): void
    {
        $statement = $this->pdo->prepare(
            'DELETE FROM login_attempts WHERE ip = :ip OR LOWER(email) IN (:email, :admin_email)'
        );
        $statement->execute([
            ':ip' => $ip,
            ':email' => $email,
            ':admin_email' => $adminEmail,
        ]);
    }

    private function redirect(string $path): void
    {
        header('Location: ' . $path, true, 302);
    }
}
