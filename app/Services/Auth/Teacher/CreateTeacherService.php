<?php

namespace App\Services\Auth\Teacher;

use App\Notifications\AdminActivity\Messages\TeacherActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Models\Teacher;
use App\Services\Teacher\TeacherBranchService;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Exceptions\AuthException;
use App\Exceptions\AppException;

class CreateTeacherService
{
    public function __construct(private TeacherBranchService $branches) {}

    /**
     * Registers a teacher in the branch. The result carries `was_existing`:
     * true when they already had an account, which was added to this branch.
     */
    public function createInstructor(array $teacherData, object $currentSchool, object $authAdmin)
    {
        try {
            DB::beginTransaction();

            if (Teacher::inBranch($currentSchool->id)->where('email', $teacherData['email'])->exists()) {
                throw new AuthException(
                    "This email address is already in use at this school branch.",
                    409,
                    "Email Already Registered",
                    "The email address '{$teacherData['email']}' is already linked to another staff member at this school branch. Please use a different email address or search for the existing staff account to update it."
                );
            }

            // The same person may already teach in another branch: then that
            // account is added to this branch instead of making a second one.
            $existing = $this->branches->findExisting($currentSchool, $teacherData['email'], $teacherData['phone'] ?? null, $teacherData['name']);

            if (Teacher::inBranch($currentSchool->id)->where('name', $existing->name ?? $teacherData['name'])->exists()) {
                throw new AppException(
                    "A teacher with the name '{$teacherData['name']}' already exists at this school branch.",
                    409,
                    "Teacher Name Already Exists",
                    "An instructor named '{$teacherData['name']}' is already registered in this school system. If this is a different person with the same name, please include a middle name, initial, or suffix to distinguish them.",
                    null
                );
            }

            $instructor = $existing ?? $this->createIdentity($teacherData);
            $this->branches->join($instructor, $currentSchool, [
                'status' => $teacherData['status'] ?? 'active',
                // CreateTeacherRequest validates allowed_level_ids; only validated keys reach here.
                'allowed_level_ids' => $teacherData['allowed_level_ids'] ?? $teacherData['level_ids'] ?? [],
                'qualifications' => $teacherData['qualifications'] ?? [],
            ]);

            DB::commit();

            AdminActivityNotifier::notify(TeacherActivity::created($instructor->id, $instructor->name), $currentSchool, $authAdmin);

            $instructor = Teacher::inBranch($currentSchool->id)->findOrFail($instructor->id);
            // The admin should know when an account that already existed was used, with its own name and details.
            $instructor->setAttribute('was_existing', $existing !== null);

            return $instructor;
        } catch (AuthException | AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (Exception $e) {
            DB::rollBack();
            throw new AppException(
                "Failed to create the instructor record: " . $e->getMessage(),
                500,
                "Unable to Complete Registration",
                "We encountered an unexpected technical issue while trying to create this instructor profile, and all changes have been safely reverted. Please double-check the entered information and try submitting again. If the issue continues, reach out to technical support for assistance.",
                null
            );
        }
    }

    private function createIdentity(array $teacherData): Teacher
    {
        $teacher = Teacher::create([
            'name'       => $teacherData['name'],
            'username'   => $this->generateUsername($teacherData['name']),
            'email'      => $teacherData['email'],
            'first_name' => $teacherData['first_name'],
            'last_name'  => $teacherData['last_name'],
            'gender_id'  => $teacherData['gender_id'],
            'password'   => Hash::make($this->generateRandomPassword()),
            'phone'      => $teacherData['phone'] ?? null,
            'address'    => $teacherData['address'] ?? null,
        ]);
        $teacher->assignRole('teacher');

        return $teacher;
    }

    private function generateUsername(string $name): string
    {
        $normalized = strtolower(trim($name));
        $normalized = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $normalized);
        $normalized = preg_replace('/[^a-z0-9\s]/', '', $normalized);

        $parts = preg_split('/\s+/', $normalized, -1, PREG_SPLIT_NO_EMPTY);

        $base = match (true) {
            empty($parts)       => 'user',
            count($parts) === 1 => $parts[0],
            default             => $parts[0][0] . end($parts),
        };

        $base = strlen($base) < 3 ? str_pad($base, 3, '0') : $base;

        $base = substr($base, 0, 20);

        $username = $base;
        $counter = 1;
        while (Teacher::where('username', $username)->exists()) {
            $username = $base . $counter++;
        }

        return $username;
    }
    private function generateRandomPassword($length = 10): string
    {
        return bin2hex(random_bytes($length / 2));
    }
}
