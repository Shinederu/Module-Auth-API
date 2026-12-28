<?php
declare(strict_types=1);

// Les contrôleurs terminent la requête par exit. Chaque scénario a son propre processus.
if (PHP_SAPI !== 'cli') {
    exit(2);
}
$cases = [
    // statut HTTP, nombre de tentatives, liens de confirmation, liens de récupération
    'login' => [200, 0, 0, 0],
    'existing' => [200, 0, 0, 0],
    'missingPassword' => [400, 0, 0, 0],
    'incorrectPassword' => [403, 0, 0, 0],
    'failedNotice' => [503, 1, 0, 0],
    'failedConfirmation' => [503, 2, 0, 0],
    'accepted' => [200, 2, 1, 0],
    'unknown' => [200, 0, 0, 0],
    'resetFailure' => [200, 1, 0, 0],
    'resetSent' => [200, 1, 0, 1],
    'registrationFailure' => [503, 1, 1, 0],
    'reminderFailure' => [503, 1, 1, 0],
];
if (!isset($argv[1])) {
    $resetResponses = [];
    foreach ($cases as $name => $_) {
        $child = proc_open([PHP_BINARY, '-d', 'extension=pdo_sqlite', __FILE__, $name],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $result = trim(stream_get_contents($pipes[1]));
        $errors = trim(stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($child) !== 0 || !str_starts_with($result, 'PASS ')
            || ($errors !== '' && $errors !== 'Auth mail delivery failed')) {
            throw new RuntimeException('Échec du scénario ' . $name);
        }
        if (in_array($name, ['unknown', 'resetFailure', 'resetSent'], true)) {
            $resetResponses[] = $result;
        }
    }
    if (count(array_unique($resetResponses)) !== 1) {
        throw new RuntimeException('Réponses de récupération différentes');
    }
    echo count($cases) . " scénarios réussis sur SQLite, courriels simulés.\n";
    exit;
}

// Ce double n’ouvre aucune connexion et ne conserve ni adresse ni contenu.
final class TestMailer
{
    public static int $attempts = 0;
    public const ENCRYPTION_SMTPS = 'ssl', ENCRYPTION_STARTTLS = 'tls';
    public function __set(string $key, mixed $value): void {}
    public function __call(string $method, array $args): void {}
    public function send(): bool
    {
        ++self::$attempts;
        return match ($GLOBALS['argv'][1]) {
            'failedNotice', 'registrationFailure', 'reminderFailure' => false,
            'failedConfirmation' => self::$attempts === 1,
            'resetFailure' => throw new RuntimeException('Diagnostic privé simulé'),
            default => true,
        };
    }
}
class_alias(TestMailer::class, 'PHPMailer\PHPMailer\PHPMailer');
$_ENV = [];
require __DIR__ . '/../controllers/AuthController.php';
$db = new Medoo\Medoo(['type' => 'sqlite', 'database' => ':memory:']);
$db->pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, email TEXT, password_hash TEXT,
    role TEXT, is_banned INTEGER DEFAULT 0, email_verified INTEGER, avatar_url TEXT, avatar_image BLOB);
    CREATE TABLE auth_sessions(id TEXT PRIMARY KEY, user_id INTEGER, expires_at TEXT);
    CREATE TABLE auth_email_verification_tokens(user_id INTEGER, token TEXT, expires_at TEXT, new_email TEXT);
    CREATE TABLE auth_password_reset_tokens(user_id INTEGER, token TEXT, expires_at TEXT)');
$class = new ReflectionClass(DatabaseService::class);
$instance = $class->newInstanceWithoutConstructor();
$class->getProperty('medoo')->setValue($instance, $db);
$class->getProperty('instance')->setValue(null, $instance);
$case = $argv[1];
$password = bin2hex(random_bytes(16));
$address = 'user@example.invalid';
$db->insert('users', ['id' => 1, 'username' => 'Fixture', 'email' => $address,
    'password_hash' => password_hash($password, PASSWORD_DEFAULT, ['cost' => 4]),
    'email_verified' => (int)($case !== 'reminderFailure')]);
ob_start();
register_shutdown_function(static function () use ($db, $cases, $case, $address): void {
    $body = ob_get_clean();
    $reply = json_decode($body, true);
    $actual = [http_response_code(), TestMailer::$attempts, $db->count('auth_email_verification_tokens'),
        $db->count('auth_password_reset_tokens')];
    if ($actual !== $cases[$case] || ($reply['success'] ?? null) !== ($actual[0] === 200)
        || $db->get('users', 'email', ['id' => 1]) !== $address || str_contains($body, 'session_id')
        || str_contains($body, 'Diagnostic privé') || ($case === 'login' && $db->count('auth_sessions') !== 1)) {
        exit(1);
    }
    echo 'PASS ' . hash('sha256', $body);
});
$controller = new AuthController();
if ($case === 'existing') {
    $_COOKIE['sid'] = (new SessionService())->createSession(1);
}
if (in_array($case, ['login', 'existing', 'reminderFailure'], true)) {
    $controller->login(['username' => 'Fixture', 'password' => $password]);
}
if ($case === 'registrationFailure') {
    $controller->register(['username' => 'SecondUser', 'email' => 'second@example.invalid',
        'password' => $password, 'password_confirm' => $password]);
}
if (in_array($case, ['unknown', 'resetFailure', 'resetSent'], true)) {
    $controller->requestPasswordReset(['email' => $case === 'unknown' ? 'unknown@example.invalid' : $address]);
}
$request = ['email' => 'new@example.invalid'];
if ($case !== 'missingPassword') {
    $request['password'] = $case === 'incorrectPassword' ? 'incorrect' : $password;
}
$controller->requestEmailUpdate($request, 1);
