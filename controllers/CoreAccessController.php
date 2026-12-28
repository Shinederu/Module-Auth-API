<?php

require_once __DIR__ . '/../utils/response.php';
require_once __DIR__ . '/../services/CoreAccessAdminService.php';
require_once is_file(__DIR__ . '/../../core/services/ProjectAccessService.php')
    ? __DIR__ . '/../../core/services/ProjectAccessService.php'
    : __DIR__ . '/../../Module-ShinedeCore-PHP/services/ProjectAccessService.php';

class CoreAccessController
{
    private function ensureSuperAdmin(int $userId): void
    {
        $accessService = new ProjectAccessService(DatabaseService::getInstance()->pdo);
        if (!$accessService->isGlobalAdmin($userId)) {
            json_error('Super-admin requis', 403);
        }
    }

    public function history(int $requestUserId, int $before): void
    {
        $this->ensureSuperAdmin($requestUserId);
        json_success(null, (new CoreAccessAdminService())->history($before));
    }

    public function listCoreAccess(int $requestUserId, bool $compact = false): void
    {
        $this->ensureSuperAdmin($requestUserId);

        $service = new CoreAccessAdminService();
        json_success(null, $service->listOverview($compact));
    }

    public function saveProject(array $data, int $requestUserId): void
    {
        $this->ensureSuperAdmin($requestUserId);

        $service = new CoreAccessAdminService();
        $project = $service->change($requestUserId, 'saveProject', $data);
        json_success('Projet enregistre', ['project' => $project]);
    }

    public function saveRole(array $data, int $requestUserId): void
    {
        $this->ensureSuperAdmin($requestUserId);

        $service = new CoreAccessAdminService();
        $role = $service->change($requestUserId, 'saveRole', $data);
        json_success('Role enregistre', ['role' => $role]);
    }

    public function savePermission(array $data, int $requestUserId): void
    {
        $this->ensureSuperAdmin($requestUserId);

        $service = new CoreAccessAdminService();
        $permission = $service->change($requestUserId, 'savePermission', $data);
        json_success('Permission enregistree', ['permission' => $permission]);
    }

    public function setRolePermissions(array $data, int $requestUserId): void
    {
        $this->ensureSuperAdmin($requestUserId);

        $service = new CoreAccessAdminService();
        $service->change($requestUserId, 'setRolePermissions', $data);
        json_success('Permissions du role enregistrees');
    }

    public function setUserProjectRoles(array $data, int $requestUserId): void
    {
        $this->ensureSuperAdmin($requestUserId);

        $service = new CoreAccessAdminService();
        $service->change($requestUserId, 'setUserProjectRoles', $data);
        json_success('Roles utilisateur enregistres');
    }
}
