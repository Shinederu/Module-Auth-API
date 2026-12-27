<?php
declare(strict_types=1);

final class FirstAdministrator
{
    // Installation only, never called from the web controller.
    public static function create(PDO $db, string $username, string $email, string $password): int
    {
        if (PHP_SAPI !== 'cli' || $db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            throw new LogicException('Initialisation PostgreSQL en CLI uniquement.');
        }
        if (strlen($username) < 4 || strlen($username) > 24 || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || strlen($password) < 12 || strlen($password) > 72) {
            throw new InvalidArgumentException('Pseudo (4 à 24 octets), e-mail ou mot de passe (12 à 72 octets) invalide.');
        }
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $db->beginTransaction();
        try {
            $db->exec('LOCK TABLE users IN SHARE ROW EXCLUSIVE MODE');
            if ($db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn()) {
                throw new LogicException('Initialisation refusée sur une base contenant des comptes.');
            }
            $insert = $db->prepare(
                "INSERT INTO users(username,email,password_hash,role,email_verified)
                 VALUES (:username,:email,:hash,'admin',1) RETURNING id"
            );
            $insert->execute(compact('username', 'email', 'hash'));
            $id = (int)$insert->fetchColumn();
            $roles = $db->prepare(
                "INSERT INTO core_user_project_roles (user_id, project_role_id)
                 SELECT :id, r.id FROM core_project_roles r JOIN core_projects p ON p.id = r.project_id
                 WHERE p.code = 'core' AND r.role_key = 'super_admin' AND p.is_active = 1 AND r.is_active = 1"
            );
            $roles->execute(['id' => $id]);
            if ($roles->rowCount() !== 1) {
                throw new LogicException('Rôle administrateur introuvable.');
            }
            $audit = $db->prepare(
                "INSERT INTO core_access_history(actor_id,action,target_id,project_code,after_state)
                 VALUES (:actor,'firstAdministrator',:target,'core',:roles)"
            );
            $audit->execute(['actor' => $id, 'target' => $id, 'roles' => '["super_admin"]']);
            $db->commit();
            return $id;
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
    }
}
