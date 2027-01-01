<?php

namespace App\Services\Auth\Student;

use App\Services\Student\StudentEnrollmentService;

use App\Notifications\AdminActivity\Messages\StudentActivity;
use App\Services\Notification\AdminActivityNotifier;
use App\Notifications\AdminActivity\Messages\SpecialtyActivity;
use App\Models\Specialty;
use App\Models\Student;
use App\Events\Student\StudentRegistered;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use App\Exceptions\AuthException;
use App\Exceptions\AppException;
use App\Services\Helpers\Actor\ActorHelperService;

class CreateStudentService
{
    public function createStudent(array $studentData, object $currentSchool, $authAdmin)
    {
        // Only roll back the transaction this method began: the checks that
        // run before it must not roll back a caller's transaction.
        $began = false;
        try {

            $actorHelper = app(ActorHelperService::class);
            $fullName = trim(($studentData['first_name'] ?? '') . ' ' . ($studentData['last_name'] ?? ''));
            if (empty($fullName)) {
                $fullName = $studentData['name'] ?? 'Student';
            }

            $username = $actorHelper->generateUsername($fullName, Student::class);
            // The full name defaults to "first last" when it isn't given.
            $studentData['name'] = trim((string) ($studentData['name'] ?? '')) ?: $fullName;
            $matricule = self::normalizeMatricule($studentData['matricule'] ?? null);

            $specialty = Specialty::where('school_branch_id', $currentSchool->id)
                ->with(['level'])
                ->findOrFail($studentData["specialty_id"]);


            if (Student::inBranch($currentSchool->id)
                ->where('email', $studentData['email'])
                ->exists()
            ) {

                throw new AuthException(
                    "This student email address is already registered at this school branch.",
                    409,
                    "Student Email Already Exists",
                    "The email '{$studentData['email']}' is already associated with a student account in your school branch. Please use a different email or check the existing account."
                );
            }

            if (Student::inBranch($currentSchool->id)
                ->where('name', $studentData['name'])
                ->exists()
            ) {

                throw new AppException(
                    "A student with the name '{$studentData['name']}' already exists at this school branch.",
                    409,
                    "Duplicate Student Name",
                    "A student with the exact name '{$studentData['name']}' is already registered at this school. Please ensure you are not creating a duplicate or consider adding a middle initial or suffix for differentiation.",
                    null
                );
            }

            if ($matricule !== null) {
                self::assertMatriculeFree($matricule, $currentSchool->id);
            }

            DB::beginTransaction();
            $began = true;

            $password = $this->generateRandomPassword();

            $student = new Student();
            $student->name = $studentData["name"];
            $student->first_name = $studentData["first_name"];
            $student->gender_id = $studentData['gender_id'];
            $student->student_source_id = $studentData['student_source_id'] ?? null;
            $student->matricule = $matricule;
            $student->phone = $studentData['phone'] ?? null;
            $student->last_name = $studentData["last_name"];
            $student->DOB = $studentData['DOB'] ?? null;
            $student->guardian_id = $studentData["guardian_id"];
            $student->email = $studentData["email"];
            $student->relationship_id = $studentData['relationship_id'];
            $student->specialty_id = $specialty->id;
            $student->student_batch_id = $studentData["student_batch_id"];
            $student->username = $username;
            $student->password = Hash::make($password);
            $student->save();
            $student->assignRole('student');

            // Who the student is, then where they study: their first enrolment, in this branch and specialty.
            // Its academic year is set with their tuition (StudentRegistered), when the specialty has one.
            app(StudentEnrollmentService::class)->enroll($student, $currentSchool->id, $specialty->id);

            // Generates the registration fee, and the tuition fee when the
            // specialty already has an applicable academic year.
            StudentRegistered::dispatch($student);

            DB::commit();
            $began = false;

            AdminActivityNotifier::notify(
                StudentActivity::registered($student->id, $student->name, SpecialtyActivity::label($specialty)),
                $currentSchool,
                $authAdmin
            );

            return $student;
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            if ($began) {
                DB::rollBack();
            }
            throw new AppException(
                "The specified specialty ID '{$studentData["specialty_id"]}' was not found.",
                404,
                "Specialty Not Found",
                "The requested subject or specialty (ID: {$studentData["specialty_id"]}) does not exist or is not available at your school branch.",
                null
            );
        } catch (AuthException | AppException $e) {
            if ($began) {
                DB::rollBack();
            }
            throw $e;
        } catch (\Exception $e) {
            if ($began) {
                DB::rollBack();
            }
            throw new AppException(
                "A fatal system error occurred during student registration: " . $e->getMessage(),
                500,
                "Registration Failed Due to System Error",
                "We were unable to complete the student registration due to an unexpected system issue. The attempt has been rolled back. Please try again or contact support.",
                null
            );
        }
    }

    /** Trimmed and upper-cased; empty means none. */
    public static function normalizeMatricule(?string $matricule): ?string
    {
        $matricule = strtoupper(trim((string) $matricule));
        return $matricule === '' ? null : $matricule;
    }

    /** A matricule identifies one student of the branch. */
    public static function assertMatriculeFree(string $matricule, string $schoolBranchId, ?string $exceptStudentId = null): void
    {
        $owner = Student::inBranch($schoolBranchId)
            ->where('matricule', $matricule)
            ->when($exceptStudentId, fn ($query) => $query->where('id', '!=', $exceptStudentId))
            ->first(['id', 'name']);
        if ($owner) {
            throw new AppException(
                "Matricule {$matricule} is already used",
                409,
                "Matricule Already Used",
                "The matricule '{$matricule}' already belongs to {$owner->name}. Each student needs their own matricule; leave it empty if you don't have one yet."
            );
        }
    }

    private function generateRandomPassword($length = 10)
    {
        return bin2hex(random_bytes($length / 2));
    }
}
