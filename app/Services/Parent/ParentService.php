<?php

namespace App\Services\Parent;

use App\Notifications\AdminActivity\Messages\ParentActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Models\Parents;
use Exception;
use Illuminate\Support\Facades\DB;
use App\Services\ApiResponseService;

class ParentService
{
    public function createParent(array $payload,  object $currentSchool, object $authAdmin)
    {
        $parent = Parents::create([
            'school_branch_id' => $currentSchool->id,
            'name' => $payload['name'],
            'address' => $payload['address'],
            "phone" => $payload['phone'],
            "preferred_language" => $payload['preferred_language'],
            "preferred_contact_method" => $payload["preferred_contact_method"]
        ]);
        AdminActivityNotifier::notify(ParentActivity::created($parent->id, $parent->name), $currentSchool, $authAdmin);
        return $parent;
    }
    public function getAllParents(object $currentSchool)
    {
        $parents = Parents::Where('school_branch_id', $currentSchool->id)
            ->with('student')->get();
        return $parents;
    }

    public function deleteParent(string $parentId, object $currentSchool, object $authAdmin)
    {
        $parentExist = Parents::where("school_branch_id", $currentSchool->id)->find($parentId);
        if (!$parentExist) {
            return ApiResponseService::error("Parent Not Found", null, 404);
        }
        $parentExist->delete();
        AdminActivityNotifier::notify(ParentActivity::deleted($parentExist->id, $parentExist->name), $currentSchool, $authAdmin);
        return $parentExist;
    }

    public function bulkDeleteParent(array $parentIds, object  $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($parentIds as $parentId) {
                $parent = Parents::where("school_branch_id", $currentSchool->id)->findOrFail($parentId);
                $parent->delete();
                $result[] = [
                    $parent
                ];
                $names[] = $parent->name;
            }
            DB::commit();
            if ($activity = ParentActivity::bulk('deleted', $names ?? [])) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function updateParent(array $payload, string $parentId, object $currentSchool, object $authAdmin)
    {
        $parentExist = Parents::where("school_branch_id", $currentSchool->id)->find($parentId);
        if (!$parentExist) {
            return ApiResponseService::error("Parent Not Found", null, 404);
        }
        $filterData = array_filter($payload);
        $oldName = $parentExist->name;
        $parentExist->update($filterData);
        AdminActivityNotifier::notify(ParentActivity::updated($parentExist->id, $parentExist->name, array_keys($filterData), $oldName), $currentSchool, $authAdmin);
        return $parentExist;
    }

    public function bulkUpdateParent(array $payload, object $currentSchool, object $authAdmin)
    {
        $result = [];
        try {
            DB::beginTransaction();
            foreach ($payload as $updateData) {
                $parent = Parents::findOrFail($updateData['parent_id']);
                $filterData = array_filter($updateData);
                $parent->update($filterData);
                $result[] = $parent;
            }
            DB::commit();
            if ($activity = ParentActivity::bulk('updated', array_map(fn($item) => $item->name, $result))) {
                AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
            }
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function getParentDetails(string $parentId, object $currentSchool)
    {
        $parentDetails = Parents::where("school_branch_id", $currentSchool->id)
            ->where("id", $parentId)
            ->with(['student.specialty.level'])
            ->get();
        if (!$parentDetails) {
            return ApiResponseService::error("Parent not found", null, 404);
        }
        return $parentDetails;
    }
}
