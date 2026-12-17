<?php

namespace App\Services\Parent;

use App\Notifications\AdminActivity\Messages\ParentActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Exceptions\AppException;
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
        $parent = $this->findParent($parentId, $currentSchool);
        $this->assertDeletable(new \Illuminate\Database\Eloquent\Collection([$parent]));
        $parent->delete();
        AdminActivityNotifier::notify(ParentActivity::deleted($parent->id, $parent->name), $currentSchool, $authAdmin);
        return $parent;
    }

    public function bulkDeleteParent(array $parentIds, object  $currentSchool, object $authAdmin)
    {
        // The request sends [{parent_id}], older callers plain ids.
        $ids = collect($parentIds)->map(fn ($item) => is_array($item) ? ($item['parent_id'] ?? null) : $item)
            ->filter()->unique()->values();
        $parents = Parents::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $ids)
            ->withCount('student')
            ->get();
        if ($parents->count() !== $ids->count()) {
            throw new AppException('Guardian not found', 404, 'Guardian Not Found', 'One or more of the selected guardians no longer exist.', null);
        }
        // Checked before the transaction: nothing is deleted if any guardian still has students.
        $this->assertDeletable($parents);

        DB::transaction(fn () => $parents->each->delete());

        if ($activity = ParentActivity::bulk('deleted', $parents->pluck('name')->all())) {
            AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
        }
        return $parents->map(fn ($parent) => [$parent])->all();
    }

    /**
     * Every student must have a guardian, so a guardian can only be deleted
     * once none of the school's students are linked to them.
     */
    private function assertDeletable(\Illuminate\Database\Eloquent\Collection $parents): void
    {
        $parents->loadMissing(['student' => fn ($query) => $query->select('id', 'name', 'first_name', 'last_name', 'guardian_id')]);
        $blocked = $parents->filter(fn ($parent) => $parent->student->isNotEmpty());
        if ($blocked->isEmpty()) {
            return;
        }

        $first = $blocked->first();
        $count = $first->student->count();
        $names = $first->student->take(3)
            ->map(fn ($student) => $student->name ?: trim("{$student->first_name} {$student->last_name}"))
            ->implode(', ');
        $more = $count > 3 ? ' and ' . ($count - 3) . ' more' : '';
        $others = $blocked->count() - 1;

        throw new AppException(
            'Guardian still has students',
            409,
            "Guardian Can't Be Deleted",
            "{$first->name} is the guardian of {$count} " . ($count === 1 ? 'student' : 'students') . " ({$names}{$more})"
                . ($others > 0 ? ", and {$others} more selected " . ($others === 1 ? 'guardian has' : 'guardians have') . ' students too' : '')
                . '. Every student needs a guardian: assign their students another guardian first.',
            null
        );
    }

    private function findParent(string $parentId, object $currentSchool): Parents
    {
        $parent = Parents::where('school_branch_id', $currentSchool->id)->find($parentId);
        if (!$parent) {
            throw new AppException('Guardian not found', 404, 'Guardian Not Found', "This guardian doesn't exist or was already deleted.", null);
        }
        return $parent;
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
        $parent = $this->findParent($parentId, $currentSchool);
        $parent->load([
            'student' => fn ($query) => $query->select(
                'id', 'name', 'first_name', 'last_name', 'matricule', 'status', 'dropout_status',
                'guardian_id', 'specialty_id', 'level_id', 'relationship_id'
            ),
            'student.specialty.level',
            'student.specialty.department',
            'student.relationship',
            'student.currentAvatar',
        ]);
        // Kept as a list: existing clients read the first item.
        return collect([$parent]);
    }
}
