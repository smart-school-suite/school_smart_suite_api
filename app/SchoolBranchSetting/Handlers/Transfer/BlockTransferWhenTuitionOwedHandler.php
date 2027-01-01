<?php

namespace App\SchoolBranchSetting\Handlers\Transfer;

use App\Exceptions\AppException;
use App\Models\SchoolBranchSetting;
use App\SchoolBranchSetting\Contracts\SettingUpdateHandler;
use Override;

/** transfer.block_when_tuition_owed: no transfer request to another school while tuition is owed here. */
class BlockTransferWhenTuitionOwedHandler implements SettingUpdateHandler
{
    #[Override]
    public function handle(
        SchoolBranchSetting $setting,
        mixed $value,
        object $currentSchool,
        mixed $authAdmin
    ): SchoolBranchSetting {
        $filteredValue = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

        if ($filteredValue === null) {
            throw new AppException(
                "The block transfers while tuition is owed setting must be a valid boolean.",
                400,
                "Invalid Setting Value",
                "Block Transfers to Other Schools While Tuition Is Owed must be turned on or off.",
                "value"
            );
        }

        $setting->update(['value' => $filteredValue]);

        return $setting->fresh();
    }
}
