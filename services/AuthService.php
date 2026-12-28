<?php
require_once __DIR__ . '/DatabaseService.php';
require_once __DIR__ . '/TokenService.php';
require_once is_file(__DIR__ . '/../../core/services/ProjectAccessService.php')
    ? __DIR__ . '/../../core/services/ProjectAccessService.php'
    : __DIR__ . '/../../Module-ShinedeCore-PHP/services/ProjectAccessService.php';
require_once __DIR__ . '/../config/config.php';

class AuthService
{
    private $db;
    private ?bool $hasIsAdminColumn = null;
    private ?array $userColumnCache = null;
    private ?ProjectAccessService $projectAccess = null;

    public function __construct()
    {
        $this->db = DatabaseService::getInstance();
    }

    /**
     * CrÃ©e un nouvel utilisateur.
     */
    public function createUser(string $username, string $email, string $password): bool
    {
        // Hash du mot de passe
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);

        // Insertion utilisateur
        $payload = [
            'username' => $username,
            'email' => $email,
            'password_hash' => $passwordHash,
            'role' => 'user',
            'email_verified' => 0
        ];

        if ($this->hasIsAdminColumn()) {
            $payload['is_admin'] = 0;
        }

        $this->db->insert('users', $payload, 'id');

        return $this->db->id() !== null;
    }

    /**
     * VÃ©rifie quâ€™un utilisateur ou un email nâ€™existe pas dÃ©jÃ .
     */
    public function userOrEmailExists(string $username, string $email): bool
    {
        return $this->db->has('users', [
            'OR' => [
                'username' => $username,
                'email' => $email
            ]
        ]);
    }

    /**
     * VÃ©rifie les identifiants utilisateur (login).
     * Retourne le user si OK, sinon false.
     */
    public function verifyCredentials(string $usernameOrEmail, string $password)
    {
        $user = $this->db->get('users', '*', [
            'OR' => [
                'username' => $usernameOrEmail,
                'email' => $usernameOrEmail
            ]
        ]);

        if ($user && password_verify($password, $user['password_hash'])) {
            return $user;
        }
        return false;
    }

    public function isUserBannedOrMissing(int $userId): bool
    {
        // The session has just been refreshed. Recheck only account availability.
        $user = $this->db->get('users', ['is_banned'], ['id' => $userId]);
        return !$user || $this->isUserBannedRecord($user);
    }

    public function isUserBannedRecord($user): bool
    {
        if (!is_array($user)) {
            return false;
        }

        return $this->toBool($user['is_banned'] ?? null);
    }

    /**
     * GÃ©nÃ¨re et stocke un token de vÃ©rification d'email pour un utilisateur.
     * Retourne le token gÃ©nÃ©rÃ©.
     */
    public function createEmailVerificationToken(int $userId, ?string $newEmail = null): string
    {
        $token = TokenService::generateToken(64);
        $expiresAt = date('Y-m-d H:i:s', strtotime('+1 day'));

        // Supprime les anciens tokens de lâ€™utilisateur (Ã©vite les doublons)
        $this->db->delete('auth_email_verification_tokens', ['user_id' => $userId]);

        $this->db->insert('auth_email_verification_tokens', [
            'user_id' => $userId,
            'token' => $token,
            'expires_at' => $expiresAt,
            'new_email' => $newEmail
        ]);
        return $token;
    }


    /**
     * VÃ©rifie un token de vÃ©rification d'email.
     * Retourne true si validÃ©, false sinon.
     */
    public function verifyEmailToken(string $token): bool
    {
        $record = $this->db->get('auth_email_verification_tokens', ['user_id', 'expires_at'], [
            'token' => $token
        ]);

        if (!$record)
            return false;
        if (strtotime($record['expires_at']) < time())
            return false;

        $this->db->update('users', ['email_verified' => 1], ['id' => $record['user_id']]);
        $this->db->delete('auth_email_verification_tokens', ['user_id' => $record['user_id']]);
        return true;
    }

    public function revokeRegister(string $token): bool
    {
        $record = $this->db->get('auth_email_verification_tokens', ['user_id', 'expires_at'], [
            'token' => $token
        ]);

        if (!$record)
            return false;
        if (strtotime($record['expires_at']) < time())
            return false;

        $this->db->delete('auth_email_verification_tokens', ['user_id' => $record['user_id']]);
        $this->db->delete('users', ['id' => $record['user_id']]);
        return true;
    }


    /**
     * Supprime un utilisateur et toutes ses donnÃ©es associÃ©es.
     * Attention, irrÃ©versible !
     */
    public function deleteUser($userId)
    {
        $this->db->delete('users', ['id' => $userId]);
    }

    /**
     * RÃ©cupÃ¨re les donnÃ©es utilisateur par son ID.
     * Retourne l'utilisateur ou false si non trouvÃ©.
     */
    public function getUserById($userId)
    {
        $columns = $this->getAdminUserColumns();
        $columns[] = 'password_hash';

        $user = $this->db->get('users', $columns, [
            'id' => $userId
        ]);

        return $this->mapUserAdminFields($user);
    }

    public function getUserRoleById(int $userId)
    {
        $user = $this->getUserById($userId);
        return $user['role'] ?? null;
    }

    public function isUserAdmin(int $userId): bool
    {
        return $this->projectAccess()->hasPermission($userId, 'auth', 'users.manage');
    }

    public function getProjectAccessForUser(int $userId): array
    {
        if ($userId <= 0) {
            return [
                'is_global_admin' => false,
                'roles' => [],
                'permissions' => [],
            ];
        }

        return $this->accessForUsers([$userId])[$userId] ?? $this->formatAccess([]);
    }

    private const PROJECTS = ['core', 'auth', 'main', 'melodyquest', 'box', 'wake'];
    private const PERMISSIONS = [
        'auth' => ['users.manage'],
        'main' => ['announcements.manage'],
        'melodyquest' => ['catalog.manage'],
        'box' => ['files.manage'],
        'wake' => ['devices.shutdown', 'devices.manage', 'users.manage'],
    ];

    private function accessForUsers(array $ids): array
    {
        $keys = array_unique(array_merge(...array_values(self::PERMISSIONS)));
        $snapshots = $this->projectAccess()->getAccessSnapshots($ids, self::PROJECTS, $keys);
        return array_map([$this, 'formatAccess'], $snapshots);
    }

    private function formatAccess(array $snapshot): array
    {
        $admin = $snapshot['is_global_admin'] ?? false;
        $roles = array_map('array_values', $snapshot['roles'] ?? array_fill_keys(self::PROJECTS, []));
        $grants = $snapshot['permissions'] ?? [];
        $permissions = [];
        foreach (self::PERMISSIONS as $project => $keys) {
            foreach ($keys as $key) {
                $flag = str_replace('.', '_', $key);
                $permissions[$project][$flag] = $admin || isset($grants[$project][$key]);
            }
        }

        $canWake = $admin;
        if (!$admin) {
            foreach ($grants['wake'] ?? [] as $key => $_) {
                if (preg_match('/\Adevices\.([1-9][0-9]{0,9})\.wake\z/', $key, $matches) === 1
                    && (int)$matches[1] <= 4294967295) {
                    $canWake = true;
                    break;
                }
            }
        }
        $permissions['wake'] = ['devices_wake' => $canWake] + $permissions['wake'];

        return ['is_global_admin' => $admin, 'roles' => $roles, 'permissions' => $permissions];
    }

    public function listUsersForAdmin(): array
    {
        $columns = $this->getAdminUserColumns();

        $users = $this->db->select('users', $columns, [
            'ORDER' => [
                'created_at' => 'DESC'
            ]
        ]);

        if (!is_array($users)) {
            return [];
        }

        $profiles = $this->accessForUsers(array_column($users, 'id'));
        $directory = [];
        foreach ($users as $user) {
            // The account may have disappeared between the two reads.
            if (isset($profiles[$user['id']])) {
                $directory[] = $this->withProjectAccess($user, $profiles[$user['id']]);
            }
        }
        return $directory;
    }

    public function getUserForAdmin(int $userId): ?array
    {
        if ($userId <= 0) {
            return null;
        }

        $user = $this->db->get('users', $this->getAdminUserColumns(), ['id' => $userId]);
        if (!is_array($user)) {
            return null;
        }

        $access = $this->accessForUsers([$userId])[$userId] ?? null;
        return $access === null ? null : $this->withProjectAccess($user, $access);
    }

    public function setUserBanStatus(int $userId, bool $isBanned, int $adminUserId, string $reason = ''): bool
    {
        if (!$this->hasUserColumn('is_banned')) {
            return false;
        }

        $payload = [
            'is_banned' => $isBanned ? 1 : 0,
        ];

        if ($this->hasUserColumn('banned_at')) {
            $payload['banned_at'] = $isBanned ? date('Y-m-d H:i:s') : null;
        }
        if ($this->hasUserColumn('banned_by_user_id')) {
            $payload['banned_by_user_id'] = $isBanned ? $adminUserId : null;
        }
        if ($this->hasUserColumn('ban_reason')) {
            $payload['ban_reason'] = $isBanned && $reason !== '' ? mb_substr($reason, 0, 255) : null;
        }

        $this->db->update('users', $payload, ['id' => $userId]);

        return $this->db->error === null;
    }


    /**
     * CrÃ©e un token de rÃ©initialisation de mot de passe pour un utilisateur.
     * Retourne le token gÃ©nÃ©rÃ©.
     */
    public function createPasswordResetToken(int $userId): string
    {
        $token = TokenService::generateToken(64);
        $expiresAt = date('Y-m-d H:i:s', strtotime('+1 hour'));

        // Supprime les anciens tokens Ã©ventuels pour ce user
        $this->db->delete('auth_password_reset_tokens', ['user_id' => $userId]);

        $this->db->insert('auth_password_reset_tokens', [
            'user_id' => $userId,
            'token' => $token,
            'expires_at' => $expiresAt
        ]);
        return $token;
    }

    /**
     * VÃ©rifie un token de rÃ©initialisation de mot de passe.
     * Retourne l'ID utilisateur si valide, false sinon.
     */
    public function verifyPasswordResetToken(string $token)
    {
        $record = $this->db->get('auth_password_reset_tokens', ['user_id', 'expires_at'], [
            'token' => $token
        ]);
        if (!$record)
            return false;
        if (strtotime($record['expires_at']) < time())
            return false;
        return $record['user_id'];
    }

    /**
     * Consomme (supprime) un token de rÃ©initialisation de mot de passe.
     */
    public function consumePasswordResetToken(string $token)
    {
        $this->db->delete('auth_password_reset_tokens', ['token' => $token]);
    }

    /**
     * Met Ã  jour le mot de passe d'un utilisateur.
     * Retourne true si succÃ¨s, false sinon.
     */
    public function updatePassword(int $userId, string $newPassword): bool
    {
        $passwordHash = password_hash($newPassword, PASSWORD_DEFAULT);
        $this->db->update('users', ['password_hash' => $passwordHash], ['id' => $userId]);
        return $this->db->error === null;
    }

    /**
     * RÃ©cupÃ¨re un utilisateur par son email.
     * Retourne l'utilisateur ou false si non trouvÃ©.
     */
    public function getUserByEmail(string $email)
    {
        return $this->db->get('users', '*', ['email' => $email]);
    }

    public function getEmailVerificationToken(string $token)
    {
        return $this->db->get('auth_email_verification_tokens', '*', ['token' => $token]);
    }

    public function getEmailVerificationTokenByID(string $id)
    {
        return $this->db->get('auth_email_verification_tokens', '*', ['user_id' => $id], );
    }

    public function getEmailByUserId(string $userId)
    {
        return $this->db->get('users', 'email', ['id' => $userId]);
    }

    public function updateUserEmail(int $userId, string $newEmail): bool
    {
        $this->db->update('users', [
            'email' => $newEmail,
            'email_verified' => 1 // On valide direct
        ], [
            'id' => $userId
        ]);
        return $this->db->error === null;
    }

    public function consumeEmailVerificationToken(string $token)
    {
        $this->db->delete('auth_email_verification_tokens', ['token' => $token]);
    }

    private function hasIsAdminColumn(): bool
    {
        if ($this->hasIsAdminColumn !== null) {
            return $this->hasIsAdminColumn;
        }

        $this->hasIsAdminColumn = $this->hasUserColumn('is_admin');
        return $this->hasIsAdminColumn;
    }

    private function hasUserColumn(string $column): bool
    {
        if ($this->userColumnCache === null) {
            $scope = $this->db->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
                ? "TABLE_SCHEMA = ANY(current_schemas(false))" : "TABLE_SCHEMA = DATABASE()";
            $columns = $this->db->pdo->query(
                "SELECT COLUMN_NAME FROM information_schema.columns WHERE {$scope} AND table_name = 'users'"
            )->fetchAll(PDO::FETCH_COLUMN);
            $this->userColumnCache = array_fill_keys($columns, true);
        }

        return isset($this->userColumnCache[$column]);
    }

    private function getAdminUserColumns(): array
    {
        $columns = [
            'id',
            'username',
            'email',
            'avatar_url',
            'role',
            'email_verified',
            'created_at'
        ];

        foreach (['is_admin', 'is_banned', 'banned_at', 'banned_by_user_id', 'ban_reason'] as $optionalColumn) {
            if ($this->hasUserColumn($optionalColumn)) {
                $columns[] = $optionalColumn;
            }
        }

        return $columns;
    }

    private function withProjectAccess(array $user, array $access): array
    {
        $user = $this->mapUserAdminFields($user, $access['is_global_admin']);
        $user['project_access'] = $access;
        return $user;
    }

    private function toBool($value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return (int)$value === 1;
        }

        $v = strtolower(trim((string)$value));
        return in_array($v, ['1', 'true', 'yes', 'on', 'admin'], true);
    }

    private function mapUserAdminFields($user, ?bool $isAdmin = null)
    {
        if (!is_array($user)) {
            return $user;
        }

        if ($isAdmin === null) {
            $isAdmin = $this->toBool($user['is_admin'] ?? null) || strtolower((string)($user['role'] ?? '')) === 'admin';
            if (!$isAdmin && isset($user['id'])) {
                $isAdmin = $this->projectAccess()->isGlobalAdmin((int)$user['id']);
            }
        }
        $user['is_admin'] = $isAdmin;
        $user['role'] = $isAdmin ? 'admin' : 'user';
        if (array_key_exists('email_verified', $user)) {
            $user['email_verified'] = $this->toBool($user['email_verified']);
        }
        $user['is_banned'] = $this->toBool($user['is_banned'] ?? null);
        $user['banned_at'] = isset($user['banned_at']) ? (string)$user['banned_at'] : '';
        $user['banned_by_user_id'] = isset($user['banned_by_user_id']) ? (int)$user['banned_by_user_id'] : 0;
        $user['ban_reason'] = isset($user['ban_reason']) ? (string)$user['ban_reason'] : '';
        $user = $this->normalizeAvatarUrl($user);

        return $user;
    }

    private function normalizeAvatarUrl(array $user): array
    {
        $avatarUrl = $user['avatar_url'] ?? null;
        if (!is_string($avatarUrl) || $avatarUrl === '' || !str_contains($avatarUrl, 'action=getAvatar')) {
            return $user;
        }

        $userId = isset($user['id']) ? (int)$user['id'] : 0;
        if ($userId <= 0) {
            return $user;
        }

        $query = parse_url($avatarUrl, PHP_URL_QUERY);
        $params = [];
        if (is_string($query)) {
            parse_str($query, $params);
        }

        $user['avatar_url'] = $this->buildAvatarUrl($userId, isset($params['v']) ? (string)$params['v'] : null);
        return $user;
    }

    private function buildAvatarUrl(int $userId, ?string $version = null): string
    {
        $base = rtrim(BASE_API, '/');
        $separator = str_ends_with($base, 'index.php') ? '?' : '/?';
        $params = [
            'action' => 'getAvatar',
            'user_id' => $userId
        ];

        if ($version !== null && $version !== '') {
            $params['v'] = $version;
        }

        return $base . $separator . http_build_query($params);
    }

    private function projectAccess(): ProjectAccessService
    {
        if ($this->projectAccess === null) {
            $this->projectAccess = new ProjectAccessService($this->db->pdo);
        }

        return $this->projectAccess;
    }

}
