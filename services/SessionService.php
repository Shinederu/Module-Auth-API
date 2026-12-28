<?php
declare(strict_types=1);
require_once __DIR__ . '/DatabaseService.php';
require_once __DIR__ . '/TokenService.php';
require_once __DIR__ . '/../config/config.php';
require_once is_file(__DIR__ . '/../../core/services/ShinedeSession.php')
    ? __DIR__ . '/../../core/services/ShinedeSession.php'
    : __DIR__ . '/../../Module-ShinedeCore-PHP/services/ShinedeSession.php';

class SessionService
{
    private PDO $db;

    public function __construct()
    {
        $this->db = DatabaseService::getInstance()->pdo;
    }

    // The same DB clock validates sessions in every service. All values are integer hours.
    private function expiration(int $hours): string
    {
        if ($hours <= 0) {
            throw new InvalidArgumentException('Durée de session invalide.');
        }
        return match ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => "DATE_ADD(CURRENT_TIMESTAMP, INTERVAL {$hours} HOUR)",
            'pgsql' => "CURRENT_TIMESTAMP + INTERVAL '{$hours} hours'",
            'sqlite' => "datetime('now', '+{$hours} hours')",
        };
    }

    public function createSession(int $userId, int $durationHours = SESSION_DURATION_HOURS): string
    {
        $id = TokenService::generateToken(64);
        $expires = $this->expiration($durationHours);
        $insert = $this->db->prepare(
            "INSERT INTO auth_sessions (id, user_id, expires_at)
             SELECT :id, id, {$expires} FROM users WHERE id = :user_id AND COALESCE(is_banned, 0) = 0"
        );
        $insert->execute(['id' => $id, 'user_id' => $userId]);
        if ($insert->rowCount() !== 1) {
            throw new RuntimeException('Création de session refusée.');
        }
        return $id;
    }

    public function isSessionValid(string $sessionId): bool
    {
        return $this->getUserIdFromSession($sessionId) !== false;
    }

    public function getUserIdFromSession(string $sessionId): int|false
    {
        $account = ShinedeSession::account($this->db, $sessionId);
        return $account ? (int)$account['id'] : false;
    }

    /** Seule une interaction signalée par le navigateur prolonge la session. */
    public function recordActivity(string $sessionId): bool
    {
        $expires = $this->expiration(SESSION_DURATION_HOURS);
        $update = $this->db->prepare(
            "UPDATE auth_sessions SET expires_at = {$expires}
             WHERE id = :sid AND expires_at > CURRENT_TIMESTAMP
               AND EXISTS (
                   SELECT 1 FROM users u
                   WHERE u.id = auth_sessions.user_id AND COALESCE(u.is_banned, 0) = 0
               )"
        );
        $update->execute(['sid' => $sessionId]);
        return $update->rowCount() === 1;
    }

    public function deleteSession(string $sessionId): void
    {
        $this->db->prepare('DELETE FROM auth_sessions WHERE id = ?')->execute([$sessionId]);
    }

    public function deleteAllSessionsForUser(int $userId): void
    {
        $this->db->prepare('DELETE FROM auth_sessions WHERE user_id = ?')->execute([$userId]);
    }
}
