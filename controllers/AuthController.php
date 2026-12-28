<?php
require_once __DIR__ . '/../utils/sanitize.php';
require_once __DIR__ . '/../utils/request.php';
require_once __DIR__ . '/../utils/response.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/AuthService.php';
require_once __DIR__ . '/../services/ProfileService.php';
require_once __DIR__ . '/../services/MailService.php';
require_once __DIR__ . '/../services/SessionService.php';

class AuthController
{
    /**
     * Inscription
     */
    public function register(array $data)
    {
        $input = sanitizeRegisterInput($data);
        $username = $input['username'];
        $email = $input['email'];
        $password = $input['password'];
        $passwordConfirm = $input['password_confirm'];

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('Adresse e-mail invalide', 400);
        }

        if (strlen($username) < USERNAME_MIN_LENGTH) {
            json_error("Nom d'utilisateur trop court (minimum " . USERNAME_MIN_LENGTH . " caractères)", 400);
        }

        if (strlen($username) > USERNAME_MAX_LENGTH) {
            json_error("Nom d'utilisateur trop long (maximum " . USERNAME_MAX_LENGTH . " caractères)", 400);
        }

        if (strlen($password) < 8) {
            json_error('Le mot de passe doit faire au moins 8 caractères', 400);
        }

        if ($password !== $passwordConfirm) {
            json_error('Les mots de passe ne correspondent pas', 400);
        }

        $auth = new AuthService();

        if ($auth->userOrEmailExists($username, $email)) {
            json_error('Utilisateur ou e-mail déjà utilisé', 409);
        }

        if (!$auth->createUser($username, $email, $password)) {
            json_error('Erreur serveur lors de la création du compte', 500);
        }

        $db = DatabaseService::getInstance();
        $userId = $db->id();

        $url = "https://ui-avatars.com/api/?name={$username}&bold=true&size=" . 256;
        $profile = new ProfileService();
        $profile->setDefaultAvatarUrl($userId, $url);

        $token = $auth->createEmailVerificationToken($userId);
        $link = "https://shinederu.ch/newEmail?action=verifyEmail&token=$token";
        $link2 = "https://shinederu.ch/newEmail?action=revokeRegister&token=$token";

        $sent = MailService::send(
            $email,
            'verify_email_register',
            [
                'verify_link' => $link,
                'revoke_link' => $link2,
            ]
        );
        if (!$sent) {
            json_error('Compte créé. Envoi de la vérification indisponible. Réessayez de vous connecter plus tard.', 503);
        }

        json_success('Inscription réussie, vérifiez votre e-mail !');
    }

    public function revokeRegister(array $params)
    {
        $input = sanitizeVerifyEmailInput($params);
        $token = $input['token'];

        $auth = new AuthService();

        $ok = $auth->revokeRegister($token);
        if (!$ok) {
            json_error('Lien invalide ou expiré', 400);
        }

        json_success("L'inscription a bien été annulée");
    }

    /**
     * Vérification d'e-mail
     */
    public function verifyEmail(array $params)
    {
        $input = sanitizeVerifyEmailInput($params);
        $token = $input['token'];

        $auth = new AuthService();
        $ok = $auth->verifyEmailToken($token);

        if ($ok) {
            json_success('E-mail vérifié, vous pouvez vous connecter !');
        } else {
            json_error('Lien invalide ou expiré', 400);
        }
    }

    /**
     * Connexion
     */
    public function login(array $data)
    {
        $existingSid = getSessionId();
        if ($existingSid) {
            $sessionService = new SessionService();
            if ($sessionService->isSessionValid($existingSid)) {
                json_success('Déjà connecté');
            }
        }

        $input = sanitizeLoginInput($data);
        $usernameOrEmail = $input['username'];
        $password = $input['password'];

        $auth = new AuthService();
        $user = $auth->verifyCredentials($usernameOrEmail, $password);

        if (!$user) {
            json_error('Identifiants invalides', 401);
        }

        if ($auth->isUserBannedRecord($user)) {
            json_error('Compte bloque. Contactez un administrateur si vous pensez que c\'est une erreur.', 403);
        }

        if (!$user['email_verified']) {
            $rec = $auth->getEmailVerificationTokenByID($user['id']);
            if (!$rec || (isset($rec['expires_at']) && strtotime($rec['expires_at']) < time())) {
                $token = $auth->createEmailVerificationToken($user['id']);
            } else {
                $token = $rec['token'];
            }

            $email = $user['email'];
            $link = "https://shinederu.ch/newEmail?action=verifyEmail&token=$token";
            $link2 = "https://shinederu.ch/newEmail?action=revokeRegister&token=$token";

            $sent = MailService::send(
                $email,
                'verify_email_reminder',
                [
                    'verify_link' => $link,
                    'revoke_link' => $link2,
                ]
            );
            if (!$sent) {
                json_error('Envoi de la vérification indisponible. Réessayez de vous connecter plus tard.', 503);
            }

            json_error('E-mail non vérifié, un nouvel e-mail vous a été envoyé.', 403);
        }

        $sessionService = new SessionService();
        $sessionId = $sessionService->createSession($user['id']);
        $this->setSessionCookie($sessionId);

        json_success('Connexion réussie');
    }

    public function sessionActivity(): void
    {
        $sessionId = getActivitySessionId($_SERVER, $_COOKIE);
        $active = $sessionId !== null && (new SessionService())->recordActivity($sessionId);
        if ($active) {
            $this->setSessionCookie($sessionId);
        }
        json_success(null, ['active' => $active]);
    }

    private function setSessionCookie(string $sessionId): void
    {
        setcookie('sid', $sessionId, [
            'expires' => time() + (int)(SESSION_DURATION_HOURS * 3600),
            'path' => '/',
            'domain' => '.shinederu.ch',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }

    /**
     * Déconnexion
     */
    public function logout(array $data, int $userId)
    {
        $sessionId = getSessionId();
        if (!$sessionId) {
            json_error('Session introuvable', 401);
        }

        $sessionService = new SessionService();
        $sessionService->deleteSession($sessionId);

        setcookie('sid', '', time() - 3600, '/', '.shinederu.ch', true, true);
        setcookie('session_id', '', time() - 3600, '/', '.shinederu.ch', true, true);

        json_success('Déconnexion réussie');
    }

    /**
     * Déconnexion de tous les appareils
     */
    public function logoutAll(array $data, int $userId)
    {
        $sessionService = new SessionService();
        $sessionService->deleteAllSessionsForUser($userId);

        setcookie('sid', '', time() - 3600, '/', '.shinederu.ch', true, true);
        setcookie('session_id', '', time() - 3600, '/', '.shinederu.ch', true, true);

        json_success('Déconnexion de tous les appareils réussie');
    }

    /**
     * Demande de réinitialisation du mot de passe
     */
    public function requestPasswordReset(array $data = [])
    {
        $input = sanitizeEmailInput($data);
        $email = $input['email'];
        if (!$email || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            json_error('E-mail invalide', 400);
        }

        $auth = new AuthService();
        $user = $auth->getUserByEmail($email);
        $message = 'Si ce compte existe, consultez votre messagerie. Si nécessaire, réessayez plus tard.';

        if (!$user) {
            json_success($message);
        }

        $token = $auth->createPasswordResetToken($user['id']);
        $resetLink = "https://shinederu.ch/newPassword?token=$token";

        $sent = MailService::send(
            $email,
            'password_reset_request',
            [
                'reset_link' => $resetLink,
            ]
        );
        if (!$sent) {
            $auth->consumePasswordResetToken($token);
        }
        json_success($message);
    }

    /**
     * Validation du reset de mot de passe via token
     */
    public function resetPassword(array $data = [])
    {
        $token = sanitizeVerifyEmailInput($data)['token'];

        $password = $data['password'];
        $passwordConfirm = $data['passwordConfirm'];

        if (!$token) {
            json_error('Token invalide', 400);
        }

        $auth = new AuthService();
        $userId = $auth->verifyPasswordResetToken($token);
        if (!$userId) {
            json_error('Lien invalide ou expiré', 400);
        }

        if (strlen($password) < 8) {
            json_error('Le mot de passe doit faire au moins 8 caractères', 400);
        }

        if ($password !== $passwordConfirm) {
            json_error('Les mots de passe ne correspondent pas', 400);
        }

        $auth->updatePassword($userId, $password);
        $auth->consumePasswordResetToken($token);

        $sessionService = new SessionService();
        $sessionService->deleteAllSessionsForUser($userId);

        json_success('Mot de passe réinitialisé avec succès !');
    }

    /**
     * Demande de mise à jour de l'e-mail
     */
    public function requestEmailUpdate(array $data, $userId)
    {
        $newEmail = sanitizeEmailInput($data)['email'];
        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL)) {
            json_error('E-mail invalide', 400);
        }

        $password = $data['password'] ?? null;
        if (!is_string($password) || $password === '') {
            json_error('Mot de passe actuel requis.', 400);
        }
        $authService = new AuthService();
        $oldEmail = $authService->confirmCurrentPassword($userId, $password);
        if ($oldEmail === null) {
            json_error('Mot de passe actuel incorrect.', 403);
        }
        if ($authService->userOrEmailExists('', $newEmail)) {
            json_error('E-mail déjà utilisé', 409);
        }

        $token = $authService->createEmailVerificationToken($userId, $newEmail);
        $link = "https://shinederu.ch/newEmail?token=$token&action=confirmEmailUpdate";
        $link2 = "https://shinederu.ch/newEmail?token=$token&action=revokeEmailUpdate";

        $notified = MailService::send(
            $oldEmail,
            'email_update_notice_old',
            [
                'new_email' => $newEmail,
                'revoke_link' => $link2,
            ]
        );

        $sent = $notified && MailService::send(
            $newEmail,
            'email_update_confirm_new',
            [
                'confirm_link' => $link,
            ]
        );
        if (!$sent) {
            $authService->consumeEmailVerificationToken($token);
            json_error('Envoi indisponible. Le changement d’adresse a été annulé. Réessayez plus tard.', 503);
        }

        json_success('Un e-mail de confirmation a été envoyé à la nouvelle adresse.');
    }

    public function confirmEmailUpdate(array $data)
    {
        $token = sanitizeVerifyEmailInput($data)['token'];

        $authService = new AuthService();
        $record = $authService->getEmailVerificationToken($token);

        if (!$record || strtotime($record['expires_at']) < time() || empty($record['new_email'])) {
            json_error('Lien invalide ou expiré', 400);
        }

        $authService->updateUserEmail($record['user_id'], $record['new_email']);
        $authService->consumeEmailVerificationToken($token);

        json_success('Adresse e-mail modifiée et confirmée !');
    }

    public function revokeEmailUpdate($data)
    {
        $token = sanitizeVerifyEmailInput($data)['token'];
        $authService = new AuthService();
        $record = $authService->getEmailVerificationToken($token);

        if (!$record || strtotime($record['expires_at']) < time() || empty($record['new_email'])) {
            json_error('Lien invalide ou expiré', 400);
        }

        $authService->consumeEmailVerificationToken($token);

        json_success("Changement d'adresse e-mail annulé.");
    }

    public function me($userId)
    {
        $authService = new AuthService();
        // The same public columns and access projection, without fetching a password hash.
        $user = $authService->getUserForAdmin((int)$userId);
        if (!$user) {
            json_error('Utilisateur non trouvé', 404);
        }

        unset($user['password_hash']);
        json_success(null, ['user' => $user]);
    }
}
