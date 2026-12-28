<?php



// Le contrôleur des avatars remplace cette directive pour les PNG publics.
header('Cache-Control: no-store');

// Load environment variables
require_once __DIR__ . '/vendor/autoload.php';
$dotenv = Dotenv\Dotenv::createImmutable(__DIR__);
$dotenv->load();

require_once('utils/response.php');
require_once('controllers/AuthController.php');
require_once('controllers/UserController.php');
require_once('controllers/CoreAccessController.php');
require_once('middlewares/CorsMiddleware.php');
require_once('middlewares/AuthMiddleware.php');
//CorsMiddleware::apply(); Nginx gère les CORS



// Récupération des données POST/PUT (body JSON ou formulaire)
$body = [];
if (in_array($_SERVER['REQUEST_METHOD'], ['POST', 'PUT', 'DELETE'])) {
    $rawInput = file_get_contents('php://input');
    if (!empty($rawInput)) {
        $parsedJson = json_decode($rawInput, true);
        if (is_array($parsedJson)) {
            $body = $parsedJson;
        }
    }
    // Fallback formulaire si besoin
    if (empty($body) && !empty($_POST)) {
        $body = $_POST;
    }
}

try {
    $method = $_SERVER['REQUEST_METHOD'];
    $action = null;

    switch ($method) {
        case 'GET':
            $action = $_GET['action'] ?? null;
            switch ($action) {
                case 'me':
                    $userId = AuthMiddleware::check();
                    (new AuthController())->me($userId);
                    exit;
                case 'getAvatar':
                    (new UserController())->getAvatar($_GET);
                    exit;
                case 'listUsers':
                    $userId = AuthMiddleware::check();
                    (new UserController())->listUsers($userId);
                    exit;
                case 'listCoreAccessHistory':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->history($userId, (int)($_GET['before'] ?? 0));
                    exit;
                case 'listCoreAccess':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->listCoreAccess($userId, ($_GET['compact'] ?? '') === '1');
                    exit;
                default:
                    unknownAction('GET');
                    exit;
            }

        case 'POST':
            $action = $body['action'] ?? $_POST['action'] ?? null;
            switch ($action) {
                case 'register':
                    (new AuthController())->register($body);
                    exit;
                case 'verifyEmail':
                    (new AuthController())->verifyEmail($body);
                    exit;
                case 'revokeRegister':
                    (new AuthController())->revokeRegister($body);
                    exit;
                case 'login':
                    (new AuthController())->login($body);
                    exit;
                case 'sessionActivity':
                    (new AuthController())->sessionActivity();
                    exit;
                case 'listUsers':
                    $userId = AuthMiddleware::check();
                    (new UserController())->listUsers($userId, $body);
                    exit;
                case 'logout':
                    $userId = AuthMiddleware::check();
                    (new AuthController())->logout($body, $userId);
                    exit;
                case 'logoutAll':
                    $userId = AuthMiddleware::check();
                    (new AuthController())->logoutAll($body, $userId);
                    exit;
                case 'requestPasswordReset':
                    (new AuthController())->requestPasswordReset($body);
                    exit;
                case 'confirmEmailUpdate':
                    (new AuthController())->confirmEmailUpdate($body);
                    exit;
                case 'revokeEmailUpdate':
                    (new AuthController())->revokeEmailUpdate($body);
                    exit;
                case 'updateProfile':
                    $userId = AuthMiddleware::check();
                    (new UserController())->updateProfile($body, $userId);
                    exit;
                case 'updateAvatar':
                    $userId = AuthMiddleware::check();
                    (new UserController())->updateAvatar($body, $userId);
                    exit;
                case 'updateUserAvatarAdmin':
                    $userId = AuthMiddleware::check();
                    (new UserController())->updateManagedUserAvatar($body, $userId);
                    exit;
                default:
                    unknownAction('POST');
                    exit;
            }

        case 'PUT':
            $action = $body['action'] ?? $_REQUEST['action'] ?? null;
            switch ($action) {
                case 'resetPassword':
                    (new AuthController())->resetPassword($body);
                    exit;
                case 'requestEmailUpdate':
                    $userId = AuthMiddleware::check();
                    (new AuthController())->requestEmailUpdate($body, $userId);
                    exit;
                case 'updateUserRole':
                    $userId = AuthMiddleware::check();
                    (new UserController())->updateUserRole($body, $userId);
                    exit;
                case 'updateUserAdmin':
                    $userId = AuthMiddleware::check();
                    (new UserController())->updateManagedUser($body, $userId);
                    exit;
                case 'saveCoreProject':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->saveProject($body, $userId);
                    exit;
                case 'saveCoreRole':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->saveRole($body, $userId);
                    exit;
                case 'saveCorePermission':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->savePermission($body, $userId);
                    exit;
                case 'setCoreRolePermissions':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->setRolePermissions($body, $userId);
                    exit;
                case 'setCoreUserProjectRoles':
                    $userId = AuthMiddleware::check();
                    (new CoreAccessController())->setUserProjectRoles($body, $userId);
                    exit;
                default:
                    unknownAction('PUT');
                    exit;
            }

        case 'DELETE':
            $action = $body['action'] ?? $_REQUEST['action'] ?? null;
            switch ($action) {
                case 'deleteAccount':
                    $userId = AuthMiddleware::check();
                    (new UserController())->deleteAccount($body, $userId);
                    exit;
                default:
                    unknownAction('DELETE');
                    exit;
            }

        default:
            notAllowedMethod();
            break;
    }

} catch (InvalidArgumentException $e) {
    json_error($e->getMessage(), 400);
} catch (Throwable $e) {
    error_log('Auth request failed (' . get_class($e) . ', ' . $e->getCode() . ')');
    json_error('Erreur interne du service Auth', 500);
} finally {
    exit;
}

// Fonctions utilitaires

function unknownAction($method)
{
    json_error("Unknown action for $method method", 404);
}

function notAllowedMethod()
{
    json_error('Method not allowed', 405);
}
