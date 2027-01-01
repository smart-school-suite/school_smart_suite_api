<?php

namespace Tests\Feature\Election;

use App\Models\Student;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\SeedsNotificationUsers;
use Tests\TestCase;

/** GET election/student/upcoming-elections: the shape the app's Home cards read. */
class StudentUpcomingElectionsTest extends TestCase
{
    use \Tests\Concerns\ActivatesStudents;
    use RefreshDatabase, SeedsNotificationUsers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedNotificationUsers();

        $this->activateStudents();
    }

    private function election(string $id, string $status, array $window, bool $canVote = true, bool $canApply = false, string $student = 'stu-1'): void
    {
        DB::table('elections')->insert(array_merge([
            'id' => $id, 'title' => "Election $id", 'description' => 'About it', 'status' => $status, 'election_type_id' => 'type-1', 'academic_year_id' => 'year-1',
            'school_branch_id' => 'branch-1', 'created_at' => now(), 'updated_at' => now(),
        ], $window));
        DB::table('election_participants')->insert([
            'id' => Str::uuid(), 'election_id' => $id, 'school_branch_id' => 'branch-1',
            'participantable_type' => (new Student())->getMorphClass(), 'participantable_id' => $student,
            'can_vote' => $canVote, 'can_apply' => $canApply, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_a_student_gets_the_elections_they_take_part_in_with_what_they_can_do(): void
    {
        $this->election('el-apply', 'application_open', [
            'application_start' => now()->subDay(), 'application_end' => now()->addDays(3),
            'voting_start' => now()->addDays(5), 'voting_end' => now()->addDays(6),
        ], canApply: true);
        $this->election('el-vote', 'voting_open', [
            'application_start' => now()->subDays(9), 'application_end' => now()->subDays(5),
            'voting_start' => now()->subHour(), 'voting_end' => now()->addHours(5),
        ]);
        $this->election('el-draft', 'draft', ['voting_start' => now()->addDay(), 'voting_end' => now()->addDays(2)]);
        $this->election('el-other', 'voting_open', ['voting_start' => now()->subHour(), 'voting_end' => now()->addHour()], student: 'stu-2');

        $rows = collect($this->signIn('student', 'stu-1')
            ->getJson('/api/v1/election/student/upcoming-elections')
            ->assertOk()
            ->json('data'))->keyBy('election_id');

        $this->assertEqualsCanonicalizing(['el-apply', 'el-vote'], $rows->keys()->all());
        $this->assertTrue($rows['el-apply']['application_open']);
        $this->assertFalse($rows['el-apply']['voting_open']);
        $this->assertTrue($rows['el-vote']['voting_open']);
        $this->assertFalse($rows['el-vote']['has_voted']);
        $this->assertFalse($rows['el-vote']['results_published']);
        $this->assertSame('Election el-vote', $rows['el-vote']['title']);
        $this->assertNotNull($rows['el-vote']['voting_end']);
    }
}
