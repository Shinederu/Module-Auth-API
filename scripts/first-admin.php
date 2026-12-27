<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit;
}
require_once __DIR__ . '/../services/FirstAdministrator.php';
require_once __DIR__ . '/../vendor/autoload.php';

if (count($argv) !== 3 || stream_isatty(STDIN)) {
    fwrite(STDERR, "php scripts/first-admin.php pseudo email  (mot de passe via un tube sur STDIN)\n");
    exit(2);
}
try {
    Dotenv\Dotenv::createImmutable(dirname(__DIR__))->safeLoad();
    require_once __DIR__ . '/../services/DatabaseService.php';
    $db = DatabaseService::getInstance()->pdo;
    FirstAdministrator::create($db, trim($argv[1]), trim($argv[2]), rtrim((string)fgets(STDIN), "\r\n"));
    echo "Administrateur créé.\n";
} catch (Throwable $error) {
    fwrite(STDERR, "Création refusée. Vérifier le schéma, le compte SQL, les champs et l'absence d'utilisateurs.\n");
    exit(1);
}
