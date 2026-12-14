<?php

namespace Tests\Concerns;

use App\Models\Schooladmin;
use App\Models\Student;
use App\Models\Teacher;
use App\Models\UserDevices;
use App\Services\Push\PushGateway;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

/**
 * Two branches, a student, teacher and admin in branch-1, a student in
 * branch-2, and a fake FCM gateway with push enabled.
 */
trait SeedsNotificationUsers
{
    protected FakePushGateway $push;

    protected function seedNotificationUsers(): void
    {
        DB::table('school_branches')->insert([
            ['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN'],
            ['id' => 'branch-2', 'school_id' => 'school-1', 'name' => 'Annex', 'abbreviation' => 'AN'],
        ]);
        foreach (['stu-1' => 'branch-1', 'stu-2' => 'branch-1', 'stu-other' => 'branch-2'] as $id => $branch) {
            DB::table('students')->insert(['id' => $id, 'name' => "Student $id", 'first_name' => $id, 'last_name' => 'L', 'email' => "$id@example.com", 'password' => 'x', 'username' => $id, 'school_branch_id' => $branch, 'specialty_id' => 's', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }
        DB::table('teachers')->insert(['id' => 'tea-1', 'name' => 'Ada L', 'first_name' => 'Ada', 'last_name' => 'L', 'password' => 'x', 'username' => 'ada', 'email' => 'ada@example.test', 'gender_id' => 'g', 'school_branch_id' => 'branch-1']);
        DB::table('school_admins')->insert(['id' => 'adm-1', 'first_name' => 'Fon', 'last_name' => 'N', 'name' => 'Fon N', 'email' => 'adm-1@example.com', 'password' => 'x', 'username' => 'adm-1', 'school_branch_id' => 'branch-1']);

        config(['push.enabled' => true]);
        $this->push = new FakePushGateway();
        $this->app->instance(PushGateway::class, $this->push);
    }

    protected function signIn(string $guard, string $id)
    {
        $user = match ($guard) {
            'student' => Student::find($id),
            'teacher' => Teacher::find($id),
            'schooladmin' => Schooladmin::find($id),
        };
        Sanctum::actingAs($user);
        return $this->actingAs($user, $guard);
    }

    protected function device(object $user, string $token, string $platform = 'android', ?string $deviceId = null): UserDevices
    {
        return UserDevices::create([
            'devicesable_type' => $user->getMorphClass(),
            'devicesable_id' => $user->id,
            'device_token' => $token,
            'platform' => $platform,
            'device_id' => $deviceId,
            'school_branch_id' => $user->school_branch_id,
        ]);
    }
}
