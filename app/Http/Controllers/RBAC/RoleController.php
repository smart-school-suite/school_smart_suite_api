<?php

namespace App\Http\Controllers\RBAC;

use App\Http\Controllers\Controller;
use App\Http\Requests\Role\AddUserRoleRequest;
use App\Http\Requests\Role\CreateRoleRequest;
use App\Http\Requests\Role\RemoveRoleRequest;
use App\Http\Requests\Role\RolePermissionsRequest;
use App\Http\Requests\Role\UpdateRoleRequest;
use App\Services\ApiResponseService;
use App\Services\RBAC\AdminAccessService;
use App\Services\RBAC\RbacAuditService;
use App\Services\RBAC\RoleService;
use Illuminate\Http\Request;

class RoleController extends Controller
{
    public function __construct(
        protected RoleService $roleService,
        protected AdminAccessService $adminAccessService,
        protected RbacAuditService $auditService,
    ) {}

    public function getRoles(Request $request)
    {
        $roles = $this->roleService->getRoles($request->attributes->get('currentSchool'));
        return ApiResponseService::success("Roles Fetched Sucessfully", $roles, null, 200);
    }

    public function getRoleDetails(Request $request, string $roleId)
    {
        $role = $this->roleService->getRole($roleId, $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Role Fetched Successfully", $role, null, 200);
    }

    public function createRole(CreateRoleRequest $request)
    {
        $role = $this->roleService->createRole($request->validated(), $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Role Created Sucessfully", $role, null, 201);
    }

    public function updateRole(UpdateRoleRequest $request, string $roleId)
    {
        $role = $this->roleService->updateRole($request->validated(), $roleId, $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Role Updated Sucessfully", $role, null, 200);
    }

    public function deleteRole(Request $request, string $roleId)
    {
        $role = $this->roleService->deleteRole($roleId, $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Role Deleted Succesfully", $role, null, 200);
    }

    public function getRolePermissions(Request $request, string $roleId)
    {
        $permissions = $this->roleService->getRolePermissions($roleId, $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Role Permissions Fetched Successfully", $permissions, null, 200);
    }

    public function syncRolePermissions(RolePermissionsRequest $request, string $roleId)
    {
        $role = $this->roleService->syncRolePermissions($roleId, $request->validated('permissions'), $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Role Permissions Updated Successfully", $role, null, 200);
    }

    public function addRolePermissions(RolePermissionsRequest $request, string $roleId)
    {
        $role = $this->roleService->addRolePermissions($roleId, $request->validated('permissions'), $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Permissions Added To Role Successfully", $role, null, 200);
    }

    public function removeRolePermissions(RolePermissionsRequest $request, string $roleId)
    {
        $role = $this->roleService->removeRolePermissions($roleId, $request->validated('permissions'), $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Permissions Removed From Role Successfully", $role, null, 200);
    }

    public function getSchoolAdminRoles(Request $request, string $schoolAdminId)
    {
        $roles = $this->adminAccessService->getRoles($schoolAdminId, $request->attributes->get('currentSchool'));
        return ApiResponseService::success("School Admin Roles Fetched Successfully", $roles, null, 200);
    }

    public function assignRoleSchoolAdmin(AddUserRoleRequest $request, string $schoolAdminId)
    {
        $roles = $this->adminAccessService->assignRoles($request->validated('roles'), $schoolAdminId, $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("Role Assigned To Admin Successfully", $roles, null, 200);
    }

    public function removeRoleSchoolAdmin(RemoveRoleRequest $request, string $schoolAdminId)
    {
        $roles = $this->adminAccessService->removeRoles($request->validated('roles'), $schoolAdminId, $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("School Admin Role Removed Succesfully", $roles, null, 200);
    }

    public function getAuditLog(Request $request)
    {
        $log = $this->auditService->forBranch(
            $request->attributes->get('currentSchool')->id,
            $request->only(['action', 'subject_id', 'actor_id']),
            (int) $request->query('per_page', 50)
        );
        return ApiResponseService::success("Access Audit Log Fetched Successfully", $log, null, 200);
    }
}
