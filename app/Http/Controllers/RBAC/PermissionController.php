<?php

namespace App\Http\Controllers\RBAC;

use App\Http\Controllers\Controller;
use App\Http\Requests\Permission\AddUserPermissionRequest;
use App\Http\Requests\Permission\RevokePermissionRequest;
use App\Services\ApiResponseService;
use App\Services\RBAC\AdminAccessService;
use App\Services\RBAC\PermissionCatalogService;
use Illuminate\Http\Request;

/**
 * Permissions are defined in code (App\Constant\Authorization\PermissionRegistry)
 * and cannot be created, edited or deleted through the API.
 */
class PermissionController extends Controller
{
    public function __construct(
        protected PermissionCatalogService $catalog,
        protected AdminAccessService $adminAccessService,
    ) {}

    /**
     * Every supported permission, grouped by resource.
     */
    public function getPermission()
    {
        return ApiResponseService::success("Permissions Fetched Sucessfully", $this->catalog->groups($this->catalog->storedPermissions()->values()), null, 200);
    }

    /**
     * Every supported permission, grouped by module and then by resource.
     */
    public function getPermissionRegistry()
    {
        return ApiResponseService::success("Permission Registry Fetched Successfully", $this->catalog->tree(), null, 200);
    }

    /**
     * Permissions granted to the administrator directly (not from roles).
     */
    public function getSchoolAdminPermissions(Request $request, string $schoolAdminId)
    {
        $permissions = $this->adminAccessService->getDirectPermissions($schoolAdminId, $request->attributes->get('currentSchool'));
        return ApiResponseService::success("School Admin Permissions Fetched Sucessfully", $permissions, null, 200);
    }

    /**
     * Everything the administrator may do: roles plus direct permissions.
     */
    public function getEffectivePermissions(Request $request, string $schoolAdminId)
    {
        $permissions = $this->adminAccessService->getEffectivePermissions($schoolAdminId, $request->attributes->get('currentSchool'));
        return ApiResponseService::success("School Admin Effective Permissions Fetched Successfully", $permissions, null, 200);
    }

    public function getAssignablePermissions(Request $request, string $schoolAdminId)
    {
        $permissions = $this->adminAccessService->getAssignablePermissions($schoolAdminId, $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Assignable Permissions Fetched Successfully", $permissions, null, 200);
    }

    public function givePermissionToSchoolAdmin(AddUserPermissionRequest $request, string $schoolAdminId)
    {
        $permissions = $this->adminAccessService->grantPermissions($request->validated('permissions'), $schoolAdminId, $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("School Admin Permission Granted Successfully", $permissions, null, 200);
    }

    public function revokePermission(RevokePermissionRequest $request, string $schoolAdminId)
    {
        $permissions = $this->adminAccessService->revokePermissions($request->validated('permissions'), $schoolAdminId, $request->attributes->get('currentSchool'), $request->user());
        return ApiResponseService::success("School Admin Permission Revoked Succesfully", $permissions, null, 200);
    }

    /**
     * The signed-in administrator's own permissions, so the frontend can hide
     * what they cannot use. The API enforces them either way.
     */
    public function getMyPermissions(Request $request)
    {
        $admin = $request->user();
        $permissions = $this->adminAccessService->getEffectivePermissions($admin->getKey(), $request->attributes->get('currentSchool'));
        return ApiResponseService::success("Your Permissions Fetched Successfully", $permissions, null, 200);
    }
}
