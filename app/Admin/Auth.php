<?php

declare(strict_types=1);

namespace App\Admin;

/**
 * Simple session-based authentication for admin panel
 */
final class Auth
{
    private array $config;
    private string $storageFile;

    public function __construct()
    {
        $this->config = \App\Support\Config::load('admin');
        // The site's own storage: the engine directory is replaced on update and may be read-only.
        $storage = defined('SITE_STORAGE_PATH') ? SITE_STORAGE_PATH : dirname(__DIR__, 2) . '/storage';
        $this->storageFile = $storage . '/admin_auth.json';
        $this->ensureStorageExists();
        $this->startSession();
    }

    /**
     * Ensure storage directory and file exist
     */
    private function ensureStorageExists(): void
    {
        $dir = dirname($this->storageFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        if (!file_exists($this->storageFile)) {
            file_put_contents($this->storageFile, json_encode(['attempts' => []]));
        }
    }

    /**
     * Start session with configured name and lifetime
     */
    private function startSession(): void
    {
        if (session_status() === PHP_SESSION_NONE) {
            $lifetime = $this->config['session_lifetime'] ?? 86400;

            ini_set('session.gc_maxlifetime', (string) $lifetime);
            session_set_cookie_params([
                'lifetime' => $lifetime,
                'path' => '/',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                'httponly' => true,
                'samesite' => 'Lax',
            ]);

            session_name($this->config['session_name']);
            session_start();
        }
    }

    /**
     * Check if user is logged in
     */
    public function check(): bool
    {
        return isset($_SESSION['admin_logged_in']) && $_SESSION['admin_logged_in'] === true;
    }

    /**
     * Check if current IP is allowed to access admin
     */
    public function isIpAllowed(): bool
    {
        $allowedIps = $this->config['allowed_ips'] ?? [];

        // Empty list = allow all
        if (empty($allowedIps)) {
            return true;
        }

        $clientIp = $this->getClientIp();

        foreach ($allowedIps as $allowed) {
            if (str_contains($allowed, '/')) {
                // CIDR notation
                if ($this->ipInCidr($clientIp, $allowed)) {
                    return true;
                }
            } else {
                // Exact match
                if ($clientIp === $allowed) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check if IP is in CIDR range
     */
    private function ipInCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $ip = ip2long($ip);
        $subnet = ip2long($subnet);
        $mask = -1 << (32 - (int)$bits);
        $subnet &= $mask;
        return ($ip & $mask) === $subnet;
    }

    /**
     * Attempt to login with credentials
     */
    public function attempt(string $username, string $password): bool
    {
        $ip = $this->getClientIp();

        // Check if locked out
        if ($this->isLockedOut($ip)) {
            return false;
        }

        // Validate credentials
        if ($username === $this->config['username'] &&
            password_verify($password, $this->config['password_hash'])) {
            $this->clearAttempts($ip);
            session_regenerate_id(true); // Prevent session fixation
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_username'] = $username;
            $_SESSION['admin_login_time'] = time();
            return true;
        }

        // Record failed attempt
        $this->recordFailedAttempt($ip);
        return false;
    }

    /**
     * Logout current user
     */
    public function logout(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                $params['secure'],
                $params['httponly']
            );
        }
        session_destroy();
    }

    /**
     * Get logged in username
     */
    public function username(): ?string
    {
        return $_SESSION['admin_username'] ?? null;
    }

    /**
     * Check if IP is locked out
     */
    public function isLockedOut(string $ip): bool
    {
        $data = $this->getStorageData();
        $attempts = $data['attempts'][$ip] ?? [];

        if (empty($attempts)) {
            return false;
        }

        // Clean old attempts
        $cutoff = time() - $this->config['lockout_duration'];
        $recentAttempts = array_filter($attempts, fn($t) => $t > $cutoff);

        return count($recentAttempts) >= $this->config['max_login_attempts'];
    }

    /**
     * Get remaining lockout time in seconds
     */
    public function getLockoutRemaining(string $ip): int
    {
        $data = $this->getStorageData();
        $attempts = $data['attempts'][$ip] ?? [];

        if (empty($attempts)) {
            return 0;
        }

        $lastAttempt = max($attempts);
        $unlockTime = $lastAttempt + $this->config['lockout_duration'];
        $remaining = $unlockTime - time();

        return max(0, $remaining);
    }

    /**
     * Record a failed login attempt
     */
    private function recordFailedAttempt(string $ip): void
    {
        $data = $this->getStorageData();

        if (!isset($data['attempts'][$ip])) {
            $data['attempts'][$ip] = [];
        }

        $data['attempts'][$ip][] = time();

        // Keep only recent attempts
        $cutoff = time() - $this->config['lockout_duration'];
        $data['attempts'][$ip] = array_filter(
            $data['attempts'][$ip],
            fn($t) => $t > $cutoff
        );

        $this->saveStorageData($data);
    }

    /**
     * Clear login attempts for IP
     */
    private function clearAttempts(string $ip): void
    {
        $data = $this->getStorageData();
        unset($data['attempts'][$ip]);
        $this->saveStorageData($data);
    }

    /**
     * Get storage data
     */
    private function getStorageData(): array
    {
        $content = file_get_contents($this->storageFile);
        return json_decode($content, true) ?: ['attempts' => []];
    }

    /**
     * Save storage data
     */
    private function saveStorageData(array $data): void
    {
        file_put_contents($this->storageFile, json_encode($data, JSON_PRETTY_PRINT));
    }

    /**
     * Get client IP address.
     *
     * Proxy headers (CF-Connecting-IP, X-Real-IP) are honored ONLY when the
     * TCP connection itself came from a configured trusted proxy. Otherwise
     * any client could spoof their IP by sending a header.
     *
     * Resolution order when REMOTE_ADDR is a trusted proxy:
     *   CF-Connecting-IP > X-Real-IP > REMOTE_ADDR
     * Otherwise: REMOTE_ADDR only.
     *
     * Configure trusted proxies via TRUSTED_PROXIES env (comma-separated IPs
     * and CIDRs). Default: loopback only — fail-secure.
     *
     * The logic moved to App\Support\ClientIp so the public endpoints can
     * rate-limit on the same answer. Two implementations of "who is this"
     * drift, and the half that drifts is always the one nobody tests.
     */
    public function getClientIp(): string
    {
        return \App\Support\ClientIp::resolve();
    }

    /**
     * Generate a password hash (utility method)
     */
    public static function hashPassword(string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /**
     * Require authentication, redirect to login if not authenticated
     */
    public function requireAuth(): void
    {
        if (!$this->check()) {
            header('Location: /admin/login');
            exit;
        }
    }
}
