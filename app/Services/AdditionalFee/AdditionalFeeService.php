<?php

namespace App\Services\AdditionalFee;


use App\Services\Notification\StudentNotifier;
use App\Models\AdditionalFees;
use App\Models\Student;
use Illuminate\Support\Str;
use Exception;
use App\Exceptions\AppException;
use Illuminate\Support\Facades\DB;
use Throwable;

class AdditionalFeeService
{
    public function createStudentAdditionalFees(array $data, object $currentSchool, object $authAdmin)
    {
        $student = Student::where("school_branch_id", $currentSchool->id)->find($data['student_id']);
        $additionalFee = new AdditionalFees();
        $additionalFeeId = Str::uuid();
        $additionalFee->id = $additionalFeeId;
        $additionalFee->reason = $data['reason'];
        $additionalFee->amount = $data['amount'];
        $additionalFee->status = "unpaid";
        $additionalFee->due_date  = app(AdditionalFeeDueDate::class)->resolve($currentSchool->id, $data['due_date'] ?? null);
        $additionalFee->additionalfee_category_id = $data['additionalfee_category_id'];
        $additionalFee->school_branch_id = $currentSchool->id;
        $additionalFee->specialty_id = $student->specialty_id;
        $additionalFee->student_id = $student->id;
        $additionalFee->save();
        app(StudentNotifier::class)->additionalFeeCharged($additionalFee);
        return $additionalFee;
    }
    public function deleteStudentAdditionalFees(string $feeId, object $currentSchool, object $authAdmin)
    {
        $additionalFee = AdditionalFees::where("school_branch_id", $currentSchool->id)
            ->find($feeId);

        if (!$additionalFee) {
            throw new AppException(
                "Student Additional Fee record ID '{$feeId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Fee Record Not Found 🗑️",
                "We couldn't find the specific additional fee record you are trying to delete. It may have already been removed or the ID is incorrect.",
                null
            );
        }

        if ($additionalFee->additionalFeeTranctions()->exists()) {
            throw new AppException(
                "Additional fee ID '{$feeId}' has payments recorded and cannot be deleted.",
                409,
                "Fee Has Payments 💳",
                "This fee has payments recorded against it, so it can't be deleted. Reverse its payments in Additional Fee Transactions first, then delete it.",
                null
            );
        }

        try {
            $additionalFee->delete();
            return $additionalFee;
        } catch (Exception $e) {
            throw new AppException(
                "Failed to delete Student Additional Fee record ID '{$feeId}'. Error: " . $e->getMessage(),
                500,
                "Deletion Failed Due to System Error 🛑",
                "We were unable to remove the fee record due to a system error. Please try again or contact support.",
                null
            );
        }
    }
    public function updateStudentAdditionalFees(array $data, string $feeId, object $currentSchool, object $authAdmin)
    {
        $additionalFee = AdditionalFees::where("school_branch_id", $currentSchool->id)
            ->with(['student'])->find($feeId);

        if (!$additionalFee) {
            throw new AppException(
                "Student Additional Fee record ID '{$feeId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Fee Record Not Found 🔎",
                "We couldn't find the specific additional fee record you are trying to update. It may have already been deleted or the ID is incorrect.", // Detailed User Message
                null
            );
        }

        $removedEmptyInputs = array_filter($data);

        if (empty($removedEmptyInputs)) {
            throw new AppException(
                "Attempted update on fee ID '{$feeId}' with empty data.",
                400,
                "No Data Provided for Update 📝",
                "Please provide the specific fields and values you wish to update for this additional fee record.",
                null
            );
        }

        if (array_key_exists('amount', $removedEmptyInputs)) {
            $paid = $additionalFee->paidAmount();
            if (AdditionalFees::cents($removedEmptyInputs['amount']) < AdditionalFees::cents($paid)) {
                throw new AppException(
                    "Cannot set the amount of fee ID '{$feeId}' below the {$paid} already paid.",
                    400,
                    "Amount Below What Was Paid 💰",
                    "The student has already paid {$paid} towards this fee, so the amount cannot be lower than that.",
                    null
                );
            }
        }

        try {
            $additionalFee->update($removedEmptyInputs);
            $notify = $additionalFee->wasChanged(['amount', 'due_date']);
            $additionalFee->syncPaymentStatus();
            if ($notify) {
                app(StudentNotifier::class)->additionalFeeUpdated($additionalFee);
            }
            return $additionalFee;
        } catch (Exception $e) {
            throw new AppException(
                "Failed to update Student Additional Fee record ID '{$feeId}'. Error: " . $e->getMessage(),
                500,
                "Update Failed Due to System Error 🛑",
                "We were unable to save the changes to the fee record due to a system error. Please try again or contact support.",
                null
            );
        }
    }
    public function getStudentAdditionalFeesStudentId(string $studentId, object $currentSchool)
    {
        try {
            $additionalFee = AdditionalFees::where("school_branch_id", $currentSchool->id)
                ->where("student_id", $studentId)
                ->with(['student', 'specialty.level', 'feeCategory'])
                ->get();

            if ($additionalFee->isEmpty()) {
                throw new AppException(
                    "No additional fees were found for this student.",
                    404,
                    "No Additional Fees Found",
                    "There are no additional fee records available for the specified student in the system.",
                    null
                );
            }

            return $additionalFee;
        } catch (AppException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred while retrieving student additional fees.",
                500,
                "Internal Server Error",
                "A server-side issue prevented the additional fee data from being retrieved successfully.",
                null
            );
        }
    }
    public function getAdditionalFeeDetails(object $currentSchool, string $feeId)
    {
        $additionalFeeDetails = AdditionalFees::where("school_branch_id", $currentSchool->id)
            ->with(['student', 'specialty.level', 'feeCategory'])
            ->find($feeId);

        if (!$additionalFeeDetails) {
            throw new AppException(
                "Additional Fee record ID '{$feeId}' not found for school branch ID '{$currentSchool->id}'.",
                404,
                "Fee Details Not Found 🔎",
                "We couldn't find the detailed record for the additional fee you requested. Please verify the Fee ID and ensure it belongs to a student at your school branch.", // Detailed User Message
                null
            );
        }
        return $additionalFeeDetails;
    }
    public function getAdditionalFees(object $currentSchool)
    {
        try {
            $data = AdditionalFees::where("school_branch_id", $currentSchool->id)
                ->with(['student.currentAvatar', 'specialty.level', 'feeCategory'])
                ->withSum('additionalFeeTranctions as amount_paid_sum', 'amount')
                ->get();

            if ($data->isEmpty()) {
                throw new AppException(
                    "No additional fees were found for this school branch.",
                    404,
                    "No Additional Fees Found",
                    "There are no additional fee records available in the system for your school branch.",
                    null
                );
            }

            return $data;
        } catch (AppException $e) {
            throw $e;
        } catch (Exception $e) {
            throw new AppException(
                "An unexpected error occurred while retrieving additional fees.",
                500,
                "Internal Server Error",
                "A server-side issue prevented the list of additional fees from being retrieved successfully.",
                null
            );
        }
    }
    public function bulkUpdateStudentAdditionalFees(array $data, object $currentSchool, object $authAdmin)
    {
        if (empty($data)) {
            throw new AppException(
                "No fee data was provided for bulk update.",
                400,
                "No Data Provided for Update 📝",
                "Please provide a list of additional fee records you wish to update.",
                null
            );
        }
        $studentIds = [];
        $successfulUpdates = [];
        $failedUpdates = [];
        $updateAttempts = collect($data);

        $updates = $updateAttempts
            ->filter(fn($fee) => isset($fee['fee_id']) && $fee['fee_id'] !== null)
            ->map(function ($fee) {
                return collect($fee)->filter(fn($value) => !is_null($value));
            });

        $feeIds = $updates->pluck('fee_id')->toArray();
        $nonExistentIds = [];

        DB::beginTransaction();

        try {
            $existingFees = AdditionalFees::where('school_branch_id', $currentSchool->id)
                ->whereIn('id', $feeIds)
                ->get()
                ->keyBy('id');

            foreach ($feeIds as $id) {
                if (!$existingFees->has($id)) {
                    $nonExistentIds[] = $id;
                }
            }

            $updates->each(function ($data) use ($existingFees, &$successfulUpdates, &$failedUpdates) {
                $feeId = $data['fee_id'];

                if (!$existingFees->has($feeId)) {
                    return;
                }

                $fee = $existingFees->get($feeId);
                $updateData = $data->except('fee_id');
                $originalAmount = $fee->amount;

                if ($updateData->has('amount')) {
                    $paid = $fee->paidAmount();
                    if (AdditionalFees::cents($updateData['amount']) < AdditionalFees::cents($paid)) {
                        $failedUpdates[] = [
                            'id' => $feeId,
                            'reason' => "Cannot set 'amount' below the {$paid} already paid (Current Amount: {$originalAmount}).",
                            'status' => $fee->status,
                        ];
                        $updateData = $updateData->except('amount');
                    }
                }

                if ($updateData->isNotEmpty()) {
                    $fee->update($updateData->toArray());
                    $notify = $fee->wasChanged(['amount', 'due_date']);
                    $fee->syncPaymentStatus();
                    if ($notify) {
                        app(StudentNotifier::class)->additionalFeeUpdated($fee);
                    }
                    $successfulUpdates[] = $feeId;
                    $studentIds[] = $fee->student_id;
                } elseif (in_array($feeId, array_column($failedUpdates, 'id'))) {
                } else {
                    $failedUpdates[] = [
                        'id' => $feeId,
                        'reason' => "No valid fields were provided for update after filtering empty and restricted ('amount') fields.",
                    ];
                }
            });

            if (!empty($nonExistentIds) || !empty($failedUpdates)) {
                DB::rollBack();

                $errorMessages = [];
                if (!empty($nonExistentIds)) {
                    $errorMessages[] = "The following fee IDs were not found at your school branch: " . implode(', ', $nonExistentIds);
                }
                if (!empty($failedUpdates)) {
                    $failedList = collect($failedUpdates)->map(fn($f) => "ID {$f['id']}: {$f['reason']}")->implode('; ');
                    $errorMessages[] = "The following updates failed due to validation rules (e.g., attempting to change amount on a paid fee): {$failedList}";
                }

                throw new AppException(
                    "Bulk update failed due to validation errors or missing IDs.",
                    400,
                    "Bulk Update Failed 🛑",
                    "Some of the fee records could not be updated. The entire batch was rolled back. Details: " . implode(' | ', $errorMessages),
                    null
                );
            }

            DB::commit();

            return $successfulUpdates;
        } catch (AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Throwable $e) {
            DB::rollBack();
            throw new AppException(
                "A critical error occurred during the bulk update process: " . $e->getMessage(),
                500,
                "System Update Failed 🚨",
                "We were unable to complete the bulk update due to an unexpected system error. The operation has been rolled back. Please try again or contact support.",
                null
            );
        }
    }
    public function getStudentAdditionalFees(object $currentSchool, object $student, string $status)
    {
        $allowedStatus = collect([
            "unpaid",
            "partially_paid",
            "paid",
            "due"
        ]);
        if (!$allowedStatus->contains($status)) {
            throw new AppException(
                "Invalid Additional Fee Status",
                404,
                "Invalid Additional Fee Status",
                "Invalid Additional Fee Status, Additional Fee Status Must Only Be unpaid, partially_paid, paid or due"
            );
        }

        $data = AdditionalFees::where("school_branch_id", $currentSchool->id)
            ->where("student_id", $student->id)
            ->where("status", $status)
            ->with(['feeCategory'])
            ->get();
        return $data;
    }
    public function bulkBillStudents(array $studentList, object $currentSchool, object $authAdmin)
    {
        try {
            DB::beginTransaction();

            $studentsToInsert = [];
            $dueDates = app(AdditionalFeeDueDate::class);

            $studentIds = collect($studentList)->pluck('student_id')->unique()->filter();
            $students = Student::where('school_branch_id', $currentSchool->id)
                ->whereIn('id', $studentIds)
                ->get()
                ->keyBy('id');

            foreach ($studentList as $studentData) {
                $student = $students->get($studentData['student_id']);

                if (!$student) {
                    continue;
                }

                $newId = Str::uuid();

                $studentsToInsert[] = [
                    'id'                          => $newId,
                    'reason'                      => $studentData['reason'],
                    'amount'                      => $studentData['amount'],
                    'status'                      => 'unpaid',
                    'additionalfee_category_id'   => $studentData['additionalfee_category_id'],
                    'school_branch_id'            => $currentSchool->id,
                    'specialty_id'                => $student->specialty_id,
                    'student_id'                  => $student->id,
                    'due_date'                    => $dueDates->resolve($currentSchool->id, $studentData['due_date'] ?? null),
                    'created_at'                  => now(),
                    'updated_at'                  => now(),
                ];

            }

            if (!empty($studentsToInsert)) {
                DB::table('additional_fees')->insert($studentsToInsert);
                app(StudentNotifier::class)->additionalFeesCharged(array_column($studentsToInsert, 'id'));
            }

            DB::commit();
            return $studentsToInsert;
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }
    }
    public function bulkDeleteStudentAdditionalFees(array $additionalFeeIds, object $currentSchool, object $authAdmin)
    {
        $feeIds = collect($additionalFeeIds)->pluck('fee_id')->filter()->unique()->values();
        $fees = AdditionalFees::where('school_branch_id', $currentSchool->id)
            ->whereIn('id', $feeIds)
            ->withCount('additionalFeeTranctions')
            ->get()
            ->keyBy('id');

        $missing = $feeIds->reject(fn ($id) => $fees->has($id));
        if ($missing->isNotEmpty()) {
            throw new AppException(
                "Additional fees not found for school branch ID '{$currentSchool->id}': " . $missing->implode(', '),
                404,
                "Fees Not Found 🔎",
                "Some of the selected fees could not be found at your school branch. Refresh the list and try again.",
                null
            );
        }

        $withPayments = $fees->filter(fn ($fee) => $fee->additional_fee_tranctions_count > 0);
        if ($withPayments->isNotEmpty()) {
            throw new AppException(
                "Additional fees with payments cannot be deleted: " . $withPayments->keys()->implode(', '),
                409,
                "Some Fees Have Payments 💳",
                "{$withPayments->count()} of the selected fees have payments recorded, so nothing was deleted. Deselect them, or reverse their payments first.",
                null
            );
        }

        $result = [];
        try {
            DB::beginTransaction();
            foreach ($fees as $studentAdditionalFee) {
                $studentAdditionalFee->delete();
                $result[] = [
                    $studentAdditionalFee
                ];
                $studentIds[] = $studentAdditionalFee->student_id;
            }
            DB::commit();
            return $result;
        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }
}
