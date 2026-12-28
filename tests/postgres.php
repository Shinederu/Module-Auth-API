<?php
declare(strict_types=1);

$port = (int)getenv('SHINEDE_AUTH_TEST_PORT');
if (PHP_SAPI !== 'cli' || $port < 50000 || $port >= 60000 || !getenv('PGPASSWORD')) {
    throw new LogicException('Use tests/postgres.ps1 to start a disposable PostgreSQL server.');
}
$_ENV = [
    'DB_TYPE' => 'pgsql', 'DB_NAME' => 'auth_fixture', 'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string)$port,
    'DB_USER' => 'auth_fixture', 'DB_PASS' => getenv('PGPASSWORD'),
];
require_once __DIR__ . '/../services/FirstAdministrator.php';
require_once __DIR__ . '/../services/AuthService.php';
require_once __DIR__ . '/../services/ProfileService.php';
require_once __DIR__ . '/../services/SessionService.php';
require_once __DIR__ . '/../services/CoreAccessAdminService.php';

function check(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
    echo "PASS: $label\n";
}

if (is_dir('/run/secrets/shinede')) {
    throw new LogicException('Run outside deployed API containers.');
}
$db = DatabaseService::getInstance()->pdo;
$db->exec(file_get_contents(__DIR__ . '/../sql/000_empty.pgsql.sql'));
$db->exec(file_get_contents(__DIR__ . '/../sql/003_access_history.pgsql.sql'));

check($db->query("SHOW TimeZone")->fetchColumn() === 'Europe/Zurich'
    && $db->query("SHOW client_encoding")->fetchColumn() === 'UTF8'
    && $db->query("SELECT current_schema()")->fetchColumn() === 'socle', 'PostgreSQL session settings');
$password = bin2hex(random_bytes(18));
$adminId = FirstAdministrator::create($db, 'FirstAccount', 'first@example.invalid', $password);
$access = new ProjectAccessService($db);
check($adminId > 0 && $access->isGlobalAdmin($adminId), 'first administrator created');
try {
    FirstAdministrator::create($db, 'SecondAccount', 'second@example.invalid', $password);
    throw new RuntimeException('Second bootstrap accepted');
} catch (LogicException $e) {
    check(!$db->inTransaction() && (int)$db->query('SELECT COUNT(*) FROM users')->fetchColumn() === 1, 'second bootstrap refused');
}
$auth = new AuthService();
$verified = $auth->verifyCredentials('FirstAccount', $password);
check($verified['id'] == $adminId && !array_key_exists('password_hash', $verified)
    && !array_key_exists('avatar_image', $verified), 'connexion limitée aux données nécessaires');
check($auth->confirmCurrentPassword($adminId, $password) === 'first@example.invalid'
    && $auth->confirmCurrentPassword($adminId, 'incorrect') === null, 'mot de passe actuel lié au compte');
check($auth->getUserById($adminId)['is_admin'], 'admin snapshot');
check($auth->createUser('RegularUser', 'user@example.invalid', $password), 'normal registration');
$uid = (int)$auth->getUserByEmail('user@example.invalid')['id'];
check($uid > 0 && !$access->isGlobalAdmin($uid), 'normal user receives no implicit role');
$token = $auth->createEmailVerificationToken($uid);
check($auth->verifyEmailToken($token) && !$auth->verifyEmailToken($token), 'email verification token consumed once');
$directory = $auth->listUsersPage(1, 0, '', 'all');
check(count($directory['users']) === 1 && $directory['total'] === 2 && $directory['stats']['total'] === 2
    && $directory['stats']['verified'] === 2 && $directory['stats']['admins'] === 1
    && $directory['stats']['latest']['id'] === $uid, 'page limitée et statistiques globales');
check($directory['users'][0] === $auth->getUserForAdmin($uid)
    && $auth->listUsersPage(1, 1, '', 'all')['users'][0] === $auth->getUserForAdmin($adminId),
    'ordre stable et mêmes champs que le profil individuel');
foreach (['FIRSTACCOUNT', 'FIRST@EXAMPLE', '#' . $adminId, 'Core.super_admin'] as $search) {
    $page = $auth->listUsersPage(50, 0, $search, 'admin');
    check($page['total'] === 1 && $page['users'][0]['id'] == $adminId
        && $page['stats'] === $directory['stats'], 'recherche par pseudo, e-mail, identifiant ou rôle');
}
check($auth->listUsersPage(50, 0, '%', 'all')['total'] === 0
    && $auth->listUsersPage(50, 0, 'superXadmin', 'all')['total'] === 0
    && $auth->listUsersPage(50, 0, '', 'pending')['total'] === 0, 'recherche littérale et filtre en attente');
$overflow = $auth->listUsersPage(25, 50, '', 'verified');
check($overflow['users'] === [] && $overflow['total'] === 2 && $overflow['stats'] === $directory['stats'],
    'totaux disponibles au-delà de la dernière page');
foreach ([[101, 0, '', 'all'], [0, 0, '', 'all'], [1, -1, '', 'all'], [1, 0, '', 'other'],
          [1, 0, str_repeat('x', 256), 'all']] as $params) {
    try {
        $auth->listUsersPage(...$params);
        throw new RuntimeException('Pagination invalide acceptée');
    } catch (InvalidArgumentException) {
        check(true, 'paramètres invalides refusés');
    }
}
$profile = new ProfileService();
$bytes = "\x89PNG\x00\xFF" . random_bytes(42);
check($profile->saveUploadedPng($uid, $bytes) && $profile->getAvatar($uid) === $bytes, 'avatar bytea round trip');
$sessions = new SessionService();
$sid = $sessions->createSession($uid, 1);
$remaining = $db->prepare('SELECT EXTRACT(EPOCH FROM (expires_at - CURRENT_TIMESTAMP)) FROM auth_sessions WHERE id = ?');
check($sessions->getUserIdFromSession($sid) === $uid && ShinedeSession::account($db, $sid, true)['email'] === 'user@example.invalid', 'valid shared session');
$remaining->execute([$sid]);
check(abs((float)$remaining->fetchColumn() - 3600) < 3, 'Les lectures Auth et Core préservent la durée initiale');
check($sessions->recordActivity($sid), 'Activité acceptée sur session valide');
$remaining->execute([$sid]);
check(abs((float)$remaining->fetchColumn() - 7 * 86400) < 3, 'Échéance PostgreSQL fixée à sept jours');
$db->exec("UPDATE auth_sessions SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second'");
check(!$sessions->isSessionValid($sid) && ShinedeSession::account($db, $sid) === null, 'expired session refused');
check(!$sessions->recordActivity($sid), 'Session expirée non renouvelable');
$sid = $sessions->createSession($uid);
$auth->setUserBanStatus($uid, true, $adminId);
check($auth->listUsersPage(10, 0, '', 'blocked')['stats']['blocked'] === 1
    && $auth->confirmCurrentPassword($uid, $password) === null, 'filtre bloqués et changement de courriel refusé');
check(!$sessions->isSessionValid($sid) && ShinedeSession::account($db, $sid) === null, 'banned account refused');
check(!$sessions->recordActivity($sid), 'Activité refusée sur compte bloqué');
check($auth->isUserBannedOrMissing($uid) && $auth->isUserBannedOrMissing(99999), 'account recheck denies banned or missing users');
$sessions->deleteAllSessionsForUser($uid);
$auth->setUserBanStatus($uid, false, $adminId);
check(!$sessions->isSessionValid($sid), 'revocation survives account reactivation');
check(!$sessions->recordActivity($sid), 'Activité tardive refusée après révocation');
check(!$auth->isUserBannedOrMissing($uid), 'account recheck accepts active users');
$catalogue = new CoreAccessAdminService($db);
$project = $catalogue->change($adminId, 'saveProject', ['code' => 'example', 'name' => 'Example']);
$role = $catalogue->change($adminId, 'saveRole', ['project_id' => $project['id'], 'role_key' => 'editor', 'label' => 'Editor']);
$permission = $catalogue->change($adminId, 'savePermission', ['project_id' => $project['id'], 'permission_key' => 'pages.edit', 'label' => 'Edit']);
$catalogue->change($adminId, 'setRolePermissions', ['role_id' => $role['id'], 'permission_ids' => [$permission['id']]]);
$assign = ['user_id' => $uid, 'project_code' => 'example', 'role_keys' => ['editor']];
$catalogue->change($adminId, 'setUserProjectRoles', $assign);
$catalogue->change($adminId, 'setUserProjectRoles', $assign);
check($access->hasPermission($uid, 'example', 'pages.edit') && count($catalogue->listOverview()['users']) === 2, 'role, permission, assignment and idempotent grant');
$full = $catalogue->listOverview();
$compact = $catalogue->listOverview(true);
check(!isset($compact['assignments']) && !isset($compact['projects'][0]['roles'])
    && !isset($compact['projects'][0]['permissions']) && isset($full['assignments'])
    && $full['roles'] === $compact['roles'] && $full['permissions'] === $compact['permissions']
    && $full['users'] === $compact['users'], 'catalogue compact sans perte des droits ni des rôles');
try {
    $catalogue->change($uid, 'setUserProjectRoles', ['user_id' => $uid, 'project_code' => 'core', 'role_keys' => ['super_admin']]);
    throw new RuntimeException('Unauthorized change');
} catch (InvalidArgumentException $error) {
    check(!$access->isGlobalAdmin($uid), 'non-admin cannot grant privileges');
}
$assign['role_keys'] = [];
$catalogue->change($adminId, 'setUserProjectRoles', $assign);
$history = $catalogue->history()['items'];
check(!$access->hasPermission($uid, 'example', 'pages.edit') && $history[0]['before_state'] === ['editor']
    && $history[0]['after_state'] === [] && count($history) === 8, 'revocation and audit history');
$access->ensureResourceAccess('wake', 'devices.17.wake', 'device_17', 'Machine 17', '');
$catalogue->change($adminId, 'setUserProjectRoles', ['user_id' => $uid, 'project_code' => 'wake', 'role_keys' => ['device_17']]);
check($access->hasPermission($uid, 'wake', 'devices.17.wake') && !$access->hasPermission($uid, 'wake', 'devices.18.wake'), 'per-device grant');
check($auth->getProjectAccessForUser($uid)['permissions']['wake']['devices_wake'], 'snapshot includes explicit device access');
check($auth->listUsersPage(10, 0, 'ShinedeWake.device_17', 'all')['total'] === 1, 'recherche par rôle Wake actif');
$access->retireResourceAccess('wake', 'devices.17.wake', 'device_17');
check($auth->listUsersPage(10, 0, 'ShinedeWake.device_17', 'all')['total'] === 0, 'rôle retiré invisible dès la lecture suivante');
check(!$auth->getProjectAccessForUser($uid)['permissions']['wake']['devices_wake'], 'revocation visible on next read');

$db->beginTransaction();
try {
    $db->exec("INSERT INTO users(username,email,password_hash,role) VALUES
        ('Legacy','legacy@example.invalid','fixture','Admin'), ('Basic','basic@example.invalid','fixture','user')");
    $db->exec("UPDATE core_project_permissions SET permission_key='Files.Manage' WHERE permission_key='files.manage';
               UPDATE core_projects SET code='BOX' WHERE code='box';
               UPDATE core_projects SET is_active=0 WHERE code='main';
               UPDATE core_project_permissions SET is_active=0 WHERE permission_key='catalog.manage'");
    foreach (['auth','box','main'] as $projectCode) {
        $access->setUserProjectRoles($uid, $projectCode, ['admin']);
    }
    $access->setUserProjectRoles($uid, 'melodyquest', ['catalog_admin']);
    $access->ensureResourceAccess('wake', 'devices.18.wake', 'device_18', 'Demo', '');
    $access->setUserProjectRoles($uid, 'wake', ['manage', 'device_18']);
    // A malformed cross-project link must not grant shutdown to Wake.
    $db->exec("INSERT INTO core_project_role_permissions (role_id,permission_id)
               SELECT r.id,k.id FROM core_project_roles r JOIN core_projects p ON p.id=r.project_id
               CROSS JOIN core_project_permissions k
               WHERE p.code='auth' AND r.role_key='admin' AND k.permission_key='devices.shutdown'");
    $db->exec("UPDATE users SET role = 'user' WHERE id = $adminId");
    check($auth->getProjectAccessForUser($adminId)['is_global_admin'], 'active core administrator without legacy flag');
    check($auth->listUsersPage(10, 0, '', 'admin')['total'] === 2, 'filtre admin compatible avec les anciens rôles');
    $directory = $auth->listUsersForAdmin();
    check(count($directory) === 4 && $auth->getUserForAdmin(99999) === null, 'directory and absent account');
    foreach ($directory as $entry) {
        $id = (int)$entry['id'];
        $snapshot = $entry['project_access'];
        $admin = $access->isGlobalAdmin($id);
        check(!isset($entry['password_hash']) && $entry === $auth->getUserForAdmin($id)
            && $snapshot === $auth->getProjectAccessForUser($id)
            && $entry['is_admin'] === $admin && $snapshot['is_global_admin'] === $admin,
            'directory and account snapshots agree with the administrator check');
        $roles = [];
        foreach (['core', 'auth', 'main', 'melodyquest', 'box', 'wake'] as $code) {
            $roles[$code] = $access->getUserProjectRoleKeys($id, $code);
        }
        check($snapshot['roles'] === $roles, 'ordered active roles only, including roles without permissions');
        $expected = [
            'auth' => ['users_manage' => $access->hasPermission($id, 'auth', 'users.manage')],
            'main' => ['announcements_manage' => $access->hasPermission($id, 'main', 'announcements.manage')],
            'melodyquest' => ['catalog_manage' => $access->hasPermission($id, 'melodyquest', 'catalog.manage')],
            'box' => ['files_manage' => $access->hasPermission($id, 'box', 'files.manage')],
            'wake' => [
                'devices_wake' => $access->hasPermission($id, 'wake', 'devices.18.wake'),
                'devices_shutdown' => $access->hasPermission($id, 'wake', 'devices.shutdown'),
                'devices_manage' => $access->hasPermission($id, 'wake', 'devices.manage'),
                'users_manage' => $access->hasPermission($id, 'wake', 'users.manage'),
            ],
        ];
        check($snapshot['permissions'] === $expected, 'snapshot matches individual permission decisions');
    }
    $db->exec("UPDATE core_project_roles SET is_active = 0 WHERE role_key = 'super_admin'");
    check($auth->listUsersPage(10, 0, '', 'admin')['total'] === 1, 'révocation immédiatement visible dans les statistiques');
    $revoked = $auth->getUserForAdmin($adminId);
    check(!$revoked['is_admin'] && !$revoked['project_access']['is_global_admin']
        && !$revoked['project_access']['permissions']['wake']['devices_wake'], 'disabled administrator loses bypass immediately');
} finally {
    $db->rollBack();
}
check(!$access->hasPermission($uid, 'wake', 'devices.17.wake'), 'retired resource refused');
$hubTest = __DIR__ . '/../../App-ShinedeHub-API/tests/postgres.php';
if (is_file($hubTest)) {
    require $hubTest;
}
$db->exec('ALTER TABLE core_access_history RENAME TO history_unavailable');
try {
    $catalogue->change($adminId, 'setUserProjectRoles', ['user_id' => $uid, 'project_code' => 'core', 'role_keys' => ['super_admin']]);
    throw new RuntimeException('Unaudited change accepted');
} catch (PDOException $error) {
    check(!$access->isGlobalAdmin($uid) && !$db->inTransaction(), 'missing audit rolls back assignment and legacy flag');
}
