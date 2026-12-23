<?php

namespace App\Services\Resit;

use App\Models\SchoolBranchSetting;
use App\Models\SettingDefination;
use App\Models\Studentresit;
use Illuminate\Support\Collection;

/**
 * Which resits can be given a score, from the resit setting
 * "Only Evaluate Paid Resits" (resit.require_payment_for_evaluation).
 *
 * When it is on, a resit can only be evaluated once the attempt the student
 * is on now is paid for (Studentresit::isPaidForCurrentAttempt). A student
 * with resits in Maths, Chemistry and Biology who paid for Maths and
 * Chemistry is evaluated on those two; Biology waits until it is paid.
 * When it is off (the default), every resit can be evaluated.
 *
 * Only new scores are checked: correcting a score already entered is
 * always allowed.
 */
class ResitEvaluationPolicy
{
    public const REQUIRE_PAYMENT = 'resit.require_payment_for_evaluation';

    public function requiresPayment(string $schoolBranchId): bool
    {
        // Read through the models so their json casts apply.
        $setting = SchoolBranchSetting::where('school_branch_id', $schoolBranchId)
            ->whereHas('settingDefination', fn($query) => $query->where('key', self::REQUIRE_PAYMENT))
            ->first();

        $value = $setting?->value
            ?? SettingDefination::where('key', self::REQUIRE_PAYMENT)->first()?->default_value;

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    /** True when $resit may be given a score in $schoolBranchId. */
    public function canEvaluate(Studentresit $resit, string $schoolBranchId): bool
    {
        return !$this->requiresPayment($schoolBranchId) || $resit->isPaidForCurrentAttempt();
    }

    /**
     * The resits of $resits that may not be given a score yet (empty when the
     * setting is off).
     *
     * @param Collection<int, Studentresit> $resits
     * @return Collection<int, Studentresit>
     */
    public function unpaid(Collection $resits, string $schoolBranchId): Collection
    {
        if (!$this->requiresPayment($schoolBranchId)) {
            return collect();
        }

        return $resits->reject(fn(Studentresit $resit) => $resit->isPaidForCurrentAttempt())->values();
    }
}
