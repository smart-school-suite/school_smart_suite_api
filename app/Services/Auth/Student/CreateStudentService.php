<?php

namespace App\Services\Auth\Student;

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

        try {

            $actorHelper = app(ActorHelperService::class);
            $fullName = trim(($studentData['first_name'] ?? '') . ' ' . ($studentData['last_name'] ?? ''));
            if (empty($fullName)) {
                $fullName = $studentData['name'] ?? 'Student';
            }

            $username = $actorHelper->generateUsername($fullName, Student::class);

            $specialty = Specialty::where('school_branch_id', $currentSchool->id)
                ->with(['level'])
                ->findOrFail($studentData["specialty_id"]);


            if (Student::where('email', $studentData['email'])
                ->where('school_branch_id', $currentSchool->id)
                ->exists()
            ) {

                throw new AuthException(
                    "This student email address is already registered at this school branch.",
                    409,
                    "Student Email Already Exists",
                    "The email '{$studentData['email']}' is already associated with a student account in your school branch. Please use a different email or check the existing account."
                );
            }

            if (Student::where('name', $studentData['name'])
                ->where('school_branch_id', $currentSchool->id)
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

            DB::beginTransaction();

            $password = $this->generateRandomPassword();

            $student = new Student();
            $student->name = $studentData["name"];
            $student->first_name = $studentData["first_name"];
            $student->gender_id = $studentData['gender_id'];
            $student->student_source_id = $studentData['student_source_id'];
            $student->phone = $studentData['phone'] ?? null;
            $student->last_name = $studentData["last_name"];
            $student->guardian_id = $studentData["guardian_id"];
            $student->email = $studentData["email"];
            $student->relationship_id = $studentData['relationship_id'];
            $student->specialty_id = $specialty->id;
            $student->student_batch_id = $studentData["student_batch_id"];
            $student->school_branch_id = $currentSchool->id;
            $student->username = $username;
            $student->password = Hash::make($password);
            $student->save();
            $student->assignRole('student');

            // Generates the registration fee, and the tuition fee when the
            // specialty already has an applicable academic year.
            StudentRegistered::dispatch($student);

            DB::commit();

            AdminActivityNotifier::notify(
                StudentActivity::registered($student->id, $student->name, SpecialtyActivity::label($specialty)),
                $currentSchool,
                $authAdmin
            );

            return $student;
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            DB::rollBack();
            throw new AppException(
                "The specified specialty ID '{$studentData["specialty_id"]}' was not found.",
                404,
                "Specialty Not Found",
                "The requested subject or specialty (ID: {$studentData["specialty_id"]}) does not exist or is not available at your school branch.",
                null
            );
        } catch (AuthException | AppException $e) {
            DB::rollBack();
            throw $e;
        } catch (\Exception $e) {
            DB::rollBack();
            throw new AppException(
                "A fatal system error occurred during student registration: " . $e->getMessage(),
                500,
                "Registration Failed Due to System Error",
                "We were unable to complete the student registration due to an unexpected system issue. The attempt has been rolled back. Please try again or contact support.",
                null
            );
        }
    }

    private function generateRandomPassword($length = 10)
    {
        return bin2hex(random_bytes($length / 2));
    }
}
