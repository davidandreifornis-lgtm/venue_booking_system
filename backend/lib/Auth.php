<?php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ActivityLog.php';

class Auth
{
    public static function startSession(): void
    {
        $cfg = require __DIR__ . '/../config/config.php';
        if (session_status() === PHP_SESSION_NONE) {
            session_name($cfg['session']['name']);
            $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
                || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
                || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
                || !empty($cfg['session']['force_secure_cookie']);
            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => $secure,
            ]);
            session_start();
        }
    }

    /**
     * Password policy: min 10 chars, at least one letter and one digit.
     * Returns null if OK, or an error message string.
     */
    public static function validatePassword(string $password): ?string
    {
        if (strlen($password) < 10) {
            return 'Password must be at least 10 characters.';
        }
        if (!preg_match('/[A-Za-z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return 'Password must include at least one letter and one number.';
        }
        return null;
    }


    /**
     * Enrich a user array with managed departments and final-validator config from Settings.
     * managedDepartmentIds: departments where this user is the assigned ManagerUserId.
     */
    public static function enrichUser(array $base): array
    {
        $pdo = Database::pdo();
        $uid = (int)$base['id'];

        $mgr = $pdo->prepare(
            "SELECT DepartmentId, Name FROM dbo.Departments WHERE ManagerUserId = ? AND IsActive = 1 ORDER BY Name"
        );
        $mgr->execute([$uid]);
        $managed = [];
        foreach ($mgr->fetchAll() as $row) {
            $managed[] = [
                'id' => (int)$row['DepartmentId'],
                'name' => $row['Name'],
            ];
        }
        $base['managedDepartments'] = $managed;
        $base['managedDepartmentIds'] = array_map(fn($d) => $d['id'], $managed);

        // If the user has no department on their profile but manages exactly one, treat that as their department.
        if (empty($base['departmentId']) && count($managed) === 1) {
            $base['departmentId'] = $managed[0]['id'];
            $base['department'] = $managed[0]['name'];
        }

        require_once __DIR__ . '/Settings.php';
        $base['finalValidatorUserIds'] = self::finalValidatorIds();
        $base['isFinalValidator'] = self::isFinalValidator($base);

        return $base;
    }

    /** Parsed list of appointed final-validator user ids (empty = use HR role). */
    public static function finalValidatorIds(): array
    {
        require_once __DIR__ . '/Settings.php';
        $raw = Settings::get('final_validator_user_ids', '');
        // Backward compat with single-id setting from earlier builds
        if (($raw === null || $raw === '') && Settings::get('final_validator_user_id', '') !== '') {
            $raw = Settings::get('final_validator_user_id', '');
        }
        if ($raw === null || $raw === '') {
            return [];
        }
        $ids = [];
        foreach (preg_split('/[\s,;]+/', (string)$raw) as $part) {
            if ($part !== '' && is_numeric($part)) {
                $ids[] = (int)$part;
            }
        }
        return array_values(array_unique($ids));
    }

    /** True when this user is allowed to make the final booking decision. */
    public static function isFinalValidator(array $user): bool
    {
        $role = $user['role'] ?? '';
        if ($role === 'Administrator') {
            return true;
        }
        // Role-based: users created as Final Validator (HR kept for older accounts).
        if (in_array($role, ['FinalValidator', 'HR'], true)) {
            return true;
        }
        // Legacy settings list (comma-separated user ids), if still present.
        $ids = self::finalValidatorIds();
        if ($ids) {
            return in_array((int)$user['id'], $ids, true);
        }
        return false;
    }

    public static function user(): ?array
    {
        self::startSession();
        $cfg = require __DIR__ . '/../config/config.php';

        if (empty($_SESSION['user_id'])) {
            return null;
        }

        $now = time();
        $idle = (int)$cfg['session']['idle_timeout_seconds'];
        if (!empty($_SESSION['last_seen']) && ($now - (int)$_SESSION['last_seen']) > $idle) {
            self::clearSession();
            return null;
        }

        $pdo = Database::pdo();
        $stmt = $pdo->prepare(
            "SELECT u.UserId, u.Email, u.FullName, u.IsActive, u.DepartmentId,
                    r.RoleCode AS Role, d.Name AS DepartmentName
             FROM dbo.Users u
             INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
             LEFT JOIN dbo.Departments d ON d.DepartmentId = u.DepartmentId
             WHERE u.UserId = ?"
        );
        $stmt->execute([(int)$_SESSION['user_id']]);
        $row = $stmt->fetch();

        if (!$row || !(int)$row['IsActive']) {
            self::clearSession();
            return null;
        }

        $_SESSION['last_seen'] = $now;
        $_SESSION['role'] = $row['Role'];

        return self::enrichUser([
            'id' => (int)$row['UserId'],
            'email' => $row['Email'],
            'name' => $row['FullName'],
            'role' => $row['Role'],
            'departmentId' => $row['DepartmentId'] !== null ? (int)$row['DepartmentId'] : null,
            'department' => $row['DepartmentName'],
        ]);
    }

    public static function requireUser(): array
    {
        $u = self::user();
        if (!$u) {
            Response::error('Unauthenticated.', 401);
        }
        return $u;
    }

    public static function requireRole(array $roles): array
    {
        $u = self::requireUser();
        if (!in_array($u['role'], $roles, true)) {
            ActivityLog::write($u['id'], $u['email'], 'permission_denied', 'auth', null, [
                'required' => $roles,
                'had' => $u['role'],
            ]);
            Response::error('Forbidden.', 403);
        }
        return $u;
    }

    public static function login(string $email, string $password): array
    {
        $cfg = require __DIR__ . '/../config/config.php';
        $pdo = Database::pdo();
        $email = trim($email);

        $stmt = $pdo->prepare(
            "SELECT u.UserId, u.Email, u.PasswordHash, u.FullName, u.IsActive,
                    u.FailedLogins, u.LockedUntil, u.DepartmentId,
                    r.RoleCode AS Role, d.Name AS DepartmentName
             FROM dbo.Users u
             INNER JOIN dbo.Roles r ON r.RoleId = u.RoleId
             LEFT JOIN dbo.Departments d ON d.DepartmentId = u.DepartmentId
             WHERE LOWER(u.Email) = LOWER(?)"
        );
        $stmt->execute([$email]);
        $row = $stmt->fetch();

        if (!$row) {
            ActivityLog::write(null, $email, 'login_failed', 'auth', null, ['reason' => 'unknown_user']);
            Response::error('Invalid email or password.', 401);
        }

        if (!(int)$row['IsActive']) {
            ActivityLog::write((int)$row['UserId'], $email, 'login_failed', 'auth', null, ['reason' => 'inactive']);
            Response::error('Account is deactivated.', 403);
        }

        if ($row['LockedUntil'] && strtotime($row['LockedUntil']) > time()) {
            Response::error('Account temporarily locked. Try again later.', 423);
        }

        if (!password_verify($password, $row['PasswordHash'])) {
            $fails = (int)$row['FailedLogins'] + 1;
            $lockSql = '';
            $params = [$fails, (int)$row['UserId']];
            if ($fails >= (int)$cfg['security']['max_failed_logins']) {
                $minutes = (int)$cfg['security']['lockout_minutes'];
                $pdo->prepare(
                    "UPDATE dbo.Users SET FailedLogins = ?, LockedUntil = DATEADD(MINUTE, ?, SYSUTCDATETIME()), UpdatedAt = SYSUTCDATETIME() WHERE UserId = ?"
                )->execute([$fails, $minutes, (int)$row['UserId']]);
            } else {
                $pdo->prepare(
                    "UPDATE dbo.Users SET FailedLogins = ?, UpdatedAt = SYSUTCDATETIME() WHERE UserId = ?"
                )->execute([$fails, (int)$row['UserId']]);
            }
            ActivityLog::write((int)$row['UserId'], $email, 'login_failed', 'auth', null, ['reason' => 'bad_password']);
            Response::error('Invalid email or password.', 401);
        }

        $pdo->prepare(
            "UPDATE dbo.Users SET FailedLogins = 0, LockedUntil = NULL, LastLoginAt = SYSUTCDATETIME(), UpdatedAt = SYSUTCDATETIME() WHERE UserId = ?"
        )->execute([(int)$row['UserId']]);

        self::startSession();
        session_regenerate_id(true);
        $_SESSION['user_id'] = (int)$row['UserId'];
        $_SESSION['role'] = $row['Role'];
        $_SESSION['last_seen'] = time();

        ActivityLog::write((int)$row['UserId'], $email, 'login', 'auth', (string)$row['UserId'], null);

        return self::enrichUser([
            'id' => (int)$row['UserId'],
            'email' => $row['Email'],
            'name' => $row['FullName'],
            'role' => $row['Role'],
            'departmentId' => $row['DepartmentId'] !== null ? (int)$row['DepartmentId'] : null,
            'department' => $row['DepartmentName'],
        ]);
    }

    public static function logout(): void
    {
        $u = self::user();
        if ($u) {
            ActivityLog::write($u['id'], $u['email'], 'logout', 'auth', (string)$u['id'], null);
        }
        self::clearSession();
    }

    private static function clearSession(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
        }
        session_destroy();
    }
}
