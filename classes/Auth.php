<?php

/**
 * Works out who is calling. What the caller may do is decided by Permissions.
 *
 *  - `Authorization: Bearer <token>` (or the older `?token=`) for users
 *  - an optional HMAC header pair for trusted servers
 *  - everyone else is a guest
 */
class Auth
{
    /** Id of the logged-in user, or null. */
    public $userId = null;
    /** Names of the caller's roles. */
    public array $roles = array();
    public bool $identified = false;
    /** Name written to the log. */
    public ?string $username = null;

    private array $conf;
    private Connect $connect;
    private Journal $journal;

    public function __construct(array $conf, Connect $connect, Journal $journal)
    {
        $this->conf = $conf;
        $this->connect = $connect;
        $this->journal = $journal;
    }

    public function identify(): void
    {
        $token = $this->requestToken();
        if ($token !== null) {
            $this->useToken($token);
        }

        $private = $this->conf['headerPrivateToken'] ?? null;
        $public = $this->conf['headerPublicToken'] ?? null;
        if ($private && $public && isset($_SERVER[$private], $_SERVER[$public])) {
            $header = new HeaderToken();
            if (!$header->verifyToken($_SERVER[$public], $_SERVER[$private], $this->conf['serverKey'])) {
                throw new ApiException('Invalid header token', 401);
            }
            // A trusted server acts as its own role, not as a user.
            $this->userId = null;
            $this->roles = array((string)($this->conf['headerTokenRole'] ?? 'admin'));
            $this->username = 'server:' . $_SERVER[$public];
            $this->identified = true;
        }
    }

    private function requestToken(): ?string
    {
        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(\S+)$/i', $header, $m)) {
            return $m[1];
        }
        $token = $_GET['token'] ?? '';
        return is_string($token) && $token !== '' ? $token : null;
    }

    private function useToken(string $token): void
    {
        $login = $this->conf['login'] ?? null;
        try {
            $payload = JWT::decode($token, $this->conf['serverKey'], array('HS256'));
        } catch (Throwable $e) {
            $payload = null;
        }
        // Look the user up again: a deleted user, a changed role or a changed
        // password takes effect at once instead of when the token expires.
        $user = $login && isset($payload->userId, $payload->pv)
            ? $this->findUser($login['userId'], $payload->userId) : null;
        if (!$user || !hash_equals($this->fingerprint($user), (string)$payload->pv)) {
            throw new ApiException('Invalid or expired token', 401, array('WWW-Authenticate: Bearer'));
        }
        $this->userId = $user[$login['userId']];
        $this->username = (string)$user[$login['username']];
        $this->roles = $this->rolesOf($this->userId);
        $this->identified = true;
    }

    /** The user's roles, read through the user-role relation table. */
    private function rolesOf($userId): array
    {
        $roles = $this->conf['login']['roles'] ?? null;
        if (!$roles) {
            return array();
        }
        return array_column($this->connect->rows('SELECT r.' . backTick($roles['name']) . ' AS name FROM ' .
            backTick($roles['through']) . ' j JOIN ' . backTick($roles['table']) . ' r ON r.`id` = j.' .
            backTick($roles['role']) . ' WHERE j.' . backTick($roles['user']) . ' = ?', array($userId)), 'name');
    }

    private function findUser(string $column, $value): ?array
    {
        return $this->connect->row('SELECT * FROM ' . backTick($this->conf['login']['table']) .
            ' WHERE ' . backTick($column) . ' = ? LIMIT 1', array($value));
    }

    private function fingerprint(array $user): string
    {
        return substr(hash_hmac('sha256', (string)$user[$this->conf['login']['password']],
            $this->conf['serverKey']), 0, 16);
    }

    /** Check a username and password; returns the login response. */
    public function login(array $body): array
    {
        $login = $this->conf['login'] ?? null;
        if (!$login) {
            throw new ApiException('Login is not enabled', 404);
        }
        $username = $body['username'] ?? null;
        $password = $body['password'] ?? null;
        if (!is_string($username) || !is_string($password) || $username === '' || $password === '') {
            throw new ApiException('Username and password are required');
        }

        $limiter = new RateLimiter($this->conf['serverKey'], 60 * (int)($login['lockMinutes'] ?? 15));
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $max = max(1, (int)($login['maxAttempts'] ?? 5));
        $userKey = 'user|' . $ip . '|' . strtolower($username);
        $ipKey = 'ip|' . $ip;
        $wait = $limiter->hit($userKey, $max) ?: $limiter->hit($ipKey, $max * 10);
        if ($wait > 0) {
            throw new ApiException('Too many login attempts, try again later', 429,
                array('Retry-After: ' . $wait));
        }

        $user = $this->findUser($login['username'], $username);
        $stored = (string)($user[$login['password']] ?? '');
        $isHash = (bool)password_get_info($stored)['algo'];
        if ($user && $isHash) {
            $ok = password_verify($password, $stored);
        } else {
            // Spend the same time for unknown users, so names cannot be guessed.
            password_hash($password, PASSWORD_DEFAULT);
            $ok = $user && $stored !== '' && hash_equals($stored, $password);
        }
        if (!$ok) {
            throw new ApiException('Invalid username or password', 401);
        }
        $limiter->clear($userKey);
        $limiter->undo($ipKey);

        if (!$isHash || password_needs_rehash($stored, PASSWORD_DEFAULT)) {
            $user = $this->upgradePassword($user, $password);
        }

        $now = time();
        $expires = $now + (int)round(3600 * (float)($login['expirationRemainingHours'] ?? 6));
        return array(
            'token' => JWT::encode(array(
                'userId' => $user[$login['userId']],
                'pv' => $this->fingerprint($user),
                'iat' => $now,
                'exp' => $expires,
            ), $this->conf['serverKey'], 'HS256'),
            'expiresAt' => $expires,
            'username' => $user[$login['username']],
            'userId' => $user[$login['userId']],
        );
    }

    /** Replace an old plain-text or weak password with a fresh hash. */
    private function upgradePassword(array $user, string $password): array
    {
        $login = $this->conf['login'];
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $column = $this->connect->schema($login['table'])[$login['password']] ?? null;
        if ($column && ($column['maxLength'] ?? 0) >= strlen($hash)) {
            $this->journal->actor($user[$login['userId']], (string)$user[$login['username']]);
            $this->journal->update($login['table'], array($login['password'] => $hash),
                ' WHERE v.' . backTick($login['userId']) . ' = ?', array($user[$login['userId']]));
            $user[$login['password']] = $hash;
        } else {
            error_log('[MySQL-JSONify] The password column is too short for a hash; use VARCHAR(255)');
        }
        return $user;
    }
}
