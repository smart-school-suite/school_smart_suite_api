<?php

namespace App\Services\Hall;

use App\Support\Deletion\DeletionChecks;
use App\Notifications\AdminActivity\Messages\HallActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Exceptions\AppException;
use App\Models\Hall;
use App\Events\Actions\AdminActionEvent;
use Illuminate\Support\Facades\DB;

class HallService
{
    public function createHall($currentSchool, $data, $authAdmin)
    {
        $existingHall = Hall::where('school_branch_id', $currentSchool->id)
            ->where('name', $data['name'])
            ->exists();

        if ($existingHall) {
            throw new AppException(
                "Hall already exists with this name",
                400,
                "Duplicate Hall",
                "You have already created a hall with the name '{$data['name']}'. Please use another name."
            );
        }

        $hall = Hall::create([
            'school_branch_id' => $currentSchool->id,
            'name'             => $data['name'],
            'capacity'         => $data['capacity'],
            'location'         => $data['location'] ?? null,
        ]);

        if (!empty($data['typeIds'])) {
            $syncData = collect($data['typeIds'])
                ->pluck('type_id')
                ->mapWithKeys(fn($typeId) => [
                    $typeId => ['school_branch_id' => $currentSchool->id],
                ])
                ->toArray();

            $hall->types()->sync($syncData);
        }

        AdminActivityNotifier::notify(HallActivity::created($hall->id, $hall->name), $currentSchool, $authAdmin);
        return $hall;
    }
    public function updateHall($currentSchool, $updateData, $hallId, $authAdmin)
    {
        $hall = Hall::where('school_branch_id', $currentSchool->id)
            ->where('id', $hallId)
            ->first();

        if (!$hall) {
            throw new AppException(
                "Hall not found",
                404,
                "Hall Not Found",
                "The hall you are trying to update does not exist or has been deleted."
            );
        }

        if (!empty($updateData['name'])) {
            $duplicate = Hall::where('school_branch_id', $currentSchool->id)
                ->where('name', $updateData['name'])
                ->where('id', '!=', $hall->id)
                ->exists();

            if ($duplicate) {
                throw new AppException(
                    "Hall already exists with this name",
                    400,
                    "Duplicate Hall",
                    "Another hall already uses the name '{$updateData['name']}'. Please choose a different name."
                );
            }
        }

        if (!empty($updateData['typeIds'])) {
            $syncData = collect($updateData['typeIds'])
                ->pluck('type_id')
                ->mapWithKeys(fn($typeId) => [
                    $typeId => ['school_branch_id' => $currentSchool->id],
                ])
                ->toArray();

            $hall->types()->sync($syncData);
        }

        $filteredUpdateData = collect($updateData)
            ->except(['typeIds'])
            ->filter(fn($value) => !is_null($value))
            ->toArray();

        $oldName = $hall->name;
        $hall->update($filteredUpdateData);
        AdminActivityNotifier::notify(HallActivity::updated($hall->id, $hall->name, array_keys($filteredUpdateData), $oldName), $currentSchool, $authAdmin);
        return $hall;
    }
    public function deleteHall($currentSchool, $hallId, $authAdmin)
    {
        $hall = Hall::where("school_branch_id", $currentSchool->id)
            ->find($hallId);

        if (!$hall) {
            throw new AppException(
                "Hall Not Found, it might have been deleted please try again",
                404,
                "Hall Not Found",
                "The Hall Your Trying to update was not found it might have been deleted please verify and try again"
            );
        }

        DeletionChecks::hall($hall);
        $hall->delete();
        AdminActivityNotifier::notify(HallActivity::deleted($hall->id, $hall->name), $currentSchool, $authAdmin);
        return $hall;
    }
    public function getAllHalls($currentSchool)
    {
        $halls = Hall::where("school_branch_id", $currentSchool->id)
            ->with(['types'])
            ->get();

        return $halls;
    }
    public function getActiveHalls($currentSchool)
    {
        $halls = Hall::where("school_branch_id", $currentSchool->id)
            ->where("status", '=', "available")
            ->get();
        if ($halls->isEmpty()) {
            throw new AppException(
                "No Halls Active Halls Found",
                404,
                "No Halls Active Found",
                "There are no Active Halls available for this school branch.",
            );
        }

        return $halls;
    }
    public function activateHall($currentSchool, $hallId, $authAdmin)
    {
        $hall = Hall::where("school_branch_id", $currentSchool->id)
            ->find($hallId);

        if (!$hall) {
            throw new AppException(
                "Hall Not Found, it might have been deleted please try again",
                404,
                "Hall Not Found",
                "The Hall Your Trying to update was not found it might have been deleted please verify and try again"
            );
        }

        $hall->status = 'available';
        $hall->save();
        AdminActivityNotifier::notify(HallActivity::activated($hall->id, $hall->name), $currentSchool, $authAdmin);
        return $hall;
    }
    public function deactivateHall($currentSchool, $hallId, $authAdmin)
    {
        $hall = Hall::where("school_branch_id", $currentSchool->id)
            ->find($hallId);

        if (!$hall) {
            throw new AppException(
                "Hall Not Found, it might have been deleted please try again",
                404,
                "Hall Not Found",
                "The Hall Your Trying to update was not found it might have been deleted please verify and try again"
            );
        }

        $hall->status = 'unavailable';
        $hall->save();
        AdminActivityNotifier::notify(HallActivity::deactivated($hall->id, $hall->name), $currentSchool, $authAdmin);
        return $hall;
    }
    public function getHallDetails($currentSchool, $hallId)
    {
        $hall = Hall::where('school_branch_id', $currentSchool->id)
            ->where('id', $hallId)
            ->with(['types'])
            ->first();

        if (!$hall) {
            throw new AppException(
                "Hall not found",
                404,
                "Hall Not Found",
                "The hall you are trying to update does not exist or has been deleted."
            );
        }

        return $hall;
    }

    public function bulkDeleteHall($currentSchool, array $hallIds, $authAdmin)
    {
        $halls = $this->findBranchHallsOrFail($currentSchool, $hallIds, 'delete');
        foreach ($halls as $hall) {
            DeletionChecks::hall($hall);
        }

        DB::transaction(function () use ($halls) {
            foreach ($halls as $hall) {
                $hall->delete();
            }
        });
        if ($activity = HallActivity::bulk('deleted', $halls->pluck('name')->all())) {
            AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
        }

        return $halls;
    }

    public function bulkActivateHall($currentSchool, array $hallIds, $authAdmin)
    {
        $halls = $this->bulkSetHallStatus($currentSchool, $hallIds, 'available', 'activate');
        if ($activity = HallActivity::bulk('activated', $halls->pluck('name')->all())) {
            AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
        }
        return $halls;
    }

    public function bulkDeactivateHall($currentSchool, array $hallIds, $authAdmin)
    {
        $halls = $this->bulkSetHallStatus($currentSchool, $hallIds, 'unavailable', 'deactivate');
        if ($activity = HallActivity::bulk('deactivated', $halls->pluck('name')->all())) {
            AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
        }
        return $halls;
    }

    public function bulkUpdateHall($currentSchool, array $updateDataList, $authAdmin)
    {
        $halls = $this->findBranchHallsOrFail(
            $currentSchool,
            array_map(fn($item) => ['hall_id' => $item['hall_id']], $updateDataList),
            'update'
        )->keyBy('id');

        $requestedNames = [];
        foreach ($updateDataList as $updateData) {
            if (empty($updateData['name'])) {
                continue;
            }
            $key = mb_strtolower($updateData['name']);
            if (isset($requestedNames[$key])) {
                throw new AppException(
                    "Duplicate hall names in request",
                    400,
                    "Duplicate Hall",
                    "More than one hall in this update uses the name '{$updateData['name']}'. Each hall must have a unique name."
                );
            }
            $requestedNames[$key] = $updateData['hall_id'];

            $duplicate = Hall::where('school_branch_id', $currentSchool->id)
                ->where('name', $updateData['name'])
                ->whereNotIn('id', array_column($updateDataList, 'hall_id'))
                ->exists();

            if ($duplicate) {
                throw new AppException(
                    "Hall already exists with this name",
                    400,
                    "Duplicate Hall",
                    "Another hall already uses the name '{$updateData['name']}'. Please choose a different name."
                );
            }
        }

        $result = DB::transaction(function () use ($halls, $updateDataList, $currentSchool) {
            $result = [];
            foreach ($updateDataList as $updateData) {
                $hall = $halls[$updateData['hall_id']];

                if (!empty($updateData['typeIds'])) {
                    $syncData = collect($updateData['typeIds'])
                        ->pluck('type_id')
                        ->filter()
                        ->mapWithKeys(fn($typeId) => [
                            $typeId => ['school_branch_id' => $currentSchool->id],
                        ])
                        ->toArray();

                    $hall->types()->sync($syncData);
                }

                $filteredUpdateData = collect($updateData)
                    ->only(['name', 'capacity', 'location'])
                    ->filter(fn($value) => !is_null($value) && $value !== '')
                    ->toArray();

                if (!empty($filteredUpdateData)) {
                    $hall->update($filteredUpdateData);
                }

                $result[] = $hall->load('types');
            }
            return $result;
        });
        if ($activity = HallActivity::bulk('updated', array_map(fn($hall) => $hall->name, $result))) {
            AdminActivityNotifier::notify($activity, $currentSchool, $authAdmin);
        }

        return $result;
    }

    private function bulkSetHallStatus($currentSchool, array $hallIds, string $status, string $action)
    {
        $halls = $this->findBranchHallsOrFail($currentSchool, $hallIds, $action);

        Hall::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $halls->pluck('id'))
            ->update(['status' => $status]);

        return $halls->each(fn($hall) => $hall->status = $status);
    }

    private function findBranchHallsOrFail($currentSchool, array $hallIds, string $action)
    {
        $ids = collect($hallIds)->pluck('hall_id')->unique()->values();

        $halls = Hall::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $ids)
            ->get();

        if ($halls->count() !== $ids->count()) {
            throw new AppException(
                "One or more halls you are trying to {$action} were not found.",
                404,
                "Hall Not Found",
                "Some halls may have already been deleted or do not exist. Please refresh and try again."
            );
        }

        return $halls;
    }
}
