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
check($auth->verifyCredentials('FirstAccount', $password)['id'] == $adminId, 'password authentication');
check($auth->getUserById($adminId)['is_admin'], 'admin snapshot');
check($auth->createUser('RegularUser', 'user@example.invalid', $password), 'normal registration');
$uid = (int)$auth->getUserByEmail('user@example.invalid')['id'];
check($uid > 0 && !$access->isGlobalAdmin($uid), 'normal user receives no implicit role');
$token = $auth->createEmailVerificationToken($uid);
check($auth->verifyEmailToken($token) && !$auth->verifyEmailToken($token), 'email verification token consumed once');
$profile = new ProfileService();
$bytes = "\x89PNG\x00\xFF" . random_bytes(42);
check($profile->saveUploadedPng($uid, $bytes) && $profile->getAvatar($uid) === $bytes, 'avatar bytea round trip');
$sessions = new SessionService();
$sid = $sessions->createSession($uid);
check($sessions->getUserIdFromSession($sid) === $uid && ShinedeSession::account($db, $sid, true)['email'] === 'user@example.invalid', 'valid shared session');
$db->exec("UPDATE auth_sessions SET expires_at = CURRENT_TIMESTAMP - INTERVAL '1 second'");
check(!$sessions->isSessionValid($sid) && ShinedeSession::account($db, $sid) === null, 'expired session refused');
$sid = $sessions->createSession($uid);
$auth->setUserBanStatus($uid, true, $adminId);
check(!$sessions->isSessionValid($sid) && ShinedeSession::account($db, $sid) === null, 'banned account refused');
$sessions->deleteAllSessionsForUser($uid);
$auth->setUserBanStatus($uid, false, $adminId);
check(!$sessions->isSessionValid($sid), 'revocation survives account reactivation');
$catalogue = new CoreAccessAdminService($db);
$project = $catalogue->change($adminId, 'saveProject', ['code' => 'example', 'name' => 'Example']);
$role = $catalogue->change($adminId, 'saveRole', ['project_id' => $project['id'], 'role_key' => 'editor', 'label' => 'Editor']);
$permission = $catalogue->change($adminId, 'savePermission', ['project_id' => $project['id'], 'permission_key' => 'pages.edit', 'label' => 'Edit']);
$catalogue->change($adminId, 'setRolePermissions', ['role_id' => $role['id'], 'permission_ids' => [$permission['id']]]);
$assign = ['user_id' => $uid, 'project_code' => 'example', 'role_keys' => ['editor']];
$catalogue->change($adminId, 'setUserProjectRoles', $assign);
$catalogue->change($adminId, 'setUserProjectRoles', $assign);
check($access->hasPermission($uid, 'example', 'pages.edit') && count($catalogue->listOverview()['users']) === 2, 'role, permission, assignment and idempotent grant');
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
$access->retireResourceAccess('wake', 'devices.17.wake', 'device_17');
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
