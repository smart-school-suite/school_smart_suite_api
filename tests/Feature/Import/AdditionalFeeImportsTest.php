<?php

namespace Tests\Feature\Import;

use App\Models\AdditionalFees;
use App\Models\AdditionalFeeTransactions;
use App\Models\Job\SystemJob;
use App\Models\Schooladmin;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Additional fee category, fee and payment imports, end to end through their routes. */
class AdditionalFeeImportsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('r2');
        (new RoleSeeder())->run();

        DB::table('school_branches')->insert(['id' => 'branch-1', 'school_id' => 'school-1', 'name' => 'Main', 'abbreviation' => 'MN']);
        DB::table('school_admins')->insert([
            'id' => 'admin-1', 'first_name' => 'Fon', 'last_name' => 'Nathalie', 'name' => 'Fon Nathalie',
            'email' => 'fon@example.com', 'password' => 'x', 'username' => 'fnathalie', 'school_branch_id' => 'branch-1',
        ]);
        DB::table('specialties')->insert(['id' => 'swe-1', 'specialty_name' => 'SWE', 'registration_fee' => 0, 'school_fee' => 0, 'status' => 'active', 'school_branch_id' => 'branch-1', 'department_id' => 'd', 'level_id' => 'lvl-1']);
        DB::table('additional_fee_categories')->insert(['id' => 'cat-1', 'title' => 'Laboratory', 'school_branch_id' => 'branch-1']);
        foreach ([['stu-1', 'Ada Lovelace', 'alovelace'], ['stu-2', 'Alan Turing', 'aturing'], ['stu-3', 'Alan Turing', 'aturing2']] as [$id, $name, $username]) {
            DB::table('students')->insert(['id' => $id, 'name' => $name, 'first_name' => 'x', 'last_name' => 'y', 'email' => "{$username}@example.com", 'password' => 'x', 'username' => $username, 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'guardian_id' => 'g', 'student_batch_id' => 'b', 'gender_id' => 'g', 'relationship_id' => 'r', 'student_source_id' => 's']);
        }

        $admin = Schooladmin::find('admin-1');
        Sanctum::actingAs($admin);
        $this->actingAs($admin, 'schooladmin');
    }

    private function import(string $url, string $csv, array $columns): SystemJob
    {
        $response = $this->post($url, [
            'file' => UploadedFile::fake()->createWithContent('import.csv', $csv),
            'mapping' => ['standardFields' => array_combine($columns, $columns), 'repeatableGroups' => []],
        ], ['Accept' => 'application/json'])->assertStatus(202);

        return SystemJob::findOrFail($response->json('data.id'));
    }

    private function summaries(SystemJob $job): array
    {
        return collect($job->result['error_groups'] ?? [])->pluck('summary')->all();
    }

    private function fee(string $id, string $studentId, float $amount, string $reason, string $status = 'unpaid'): void
    {
        DB::table('additional_fees')->insert(['id' => $id, 'reason' => $reason, 'amount' => $amount, 'status' => $status, 'school_branch_id' => 'branch-1', 'specialty_id' => 'swe-1', 'student_id' => $studentId, 'additionalfee_category_id' => 'cat-1', 'due_date' => now()->addMonth()->toDateString(), 'created_at' => now()]);
    }

    public function test_category_import(): void
    {
        $job = $this->import('/api/v1/additional-fee-category/import', "title,description\nSports,Kits and games\nlaboratory,Again\nLibrary,\nSports,Twice\n", ['title', 'description']);

        $this->assertSame('Additional Fee', $job->category->name);
        $this->assertSame('Additional Fee Category Import', $this->getJson("/api/v1/system-jobs/{$job->id}")->json('data.title'));
        $this->assertSame(2, $job->successful_items);
        $this->assertEqualsCanonicalizing([
            'Row 3: An additional fee category with this title already exists at this school.',
            'Row 5: Repeats a row higher up in the file; only the first one was imported.',
        ], $this->summaries($job));
    }

    public function test_fee_import(): void
    {
        $this->fee('old', 'stu-1', 5000, 'Lab coat contribution');
        $due = now()->addDays(10)->format('d/m/Y');
        $csv = "student,category,amount,reason,due_date\n"
            . "alovelace,Laboratory,\"15,000\",Laboratory equipment,{$due}\n"    // 2: username, formatted amount, d/m/Y
            . "aturing2@example.com,laboratory,15000,Laboratory equipment,\n"   // 3: email, default due date
            . "Alan Turing,Laboratory,15000,Laboratory equipment,\n"            // 4: ambiguous name
            . "Nobody,Laboratory,15000,Laboratory equipment,\n"                 // 5
            . "alovelace,Sports,15000,Laboratory equipment,\n"                  // 6: unknown category
            . "alovelace,Laboratory,5000,Lab coat contribution,\n"              // 7: already owes it
            . "alovelace,Laboratory,0,Laboratory equipment two,\n"              // 8: zero
            . "alovelace,Laboratory,15000,Short,\n";                            // 9: reason too short

        $job = $this->import('/api/v1/additional-fees/import', $csv, ['student', 'category', 'amount', 'reason', 'due_date']);

        $this->assertSame(2, $job->successful_items);
        $ada = AdditionalFees::where('student_id', 'stu-1')->where('reason', 'Laboratory equipment')->firstOrFail();
        $this->assertEquals(15000, $ada->amount);
        $this->assertSame(now()->addDays(10)->toDateString(), substr((string) $ada->due_date, 0, 10));
        $this->assertNotNull(AdditionalFees::where('student_id', 'stu-3')->value('due_date'));
        $this->assertEqualsCanonicalizing([
            "Row 4: Several students have this name. Use the student's username or email instead.",
            'Row 5: No student with this username, email or name at your school.',
            'Row 6: No additional fee category with this title. Create it first, or import categories before fees.',
            'Row 7: The student already owes a fee with this category, amount and reason. Change the reason to bill it again.',
            'Row 8: The amount field must be greater than 0.',
            'Row 9: The reason field must be at least 10 characters.',
        ], $this->summaries($job));
    }

    public function test_payment_import(): void
    {
        $this->fee('f-ada', 'stu-1', 15000, 'Laboratory equipment');
        $this->fee('f-alan-1', 'stu-2', 10000, 'Chemistry consumables');
        $this->fee('f-alan-2', 'stu-2', 8000, 'Lab coat contribution');

        $csv = "student,category,amount,payment_method,reason\n"
            . "alovelace,Laboratory,6000,Bank Transfer,\n"            // 2: part payment
            . "alovelace,Laboratory,9000,cash payment,\n"             // 3: the rest, now paid
            . "alovelace,Laboratory,1,cash,\n"                        // 4: nothing open any more
            . "aturing,Laboratory,5000,,\n"                           // 5: two open fees, no reason
            . "aturing,Laboratory,8000,,Lab coat contribution\n"      // 6: reason picks one; default cash
            . "aturing,Laboratory,20000,cash,Chemistry consumables\n" // 7: above the balance
            . "aturing,Laboratory,100,pigeon,Chemistry consumables\n";// 8: bad method

        $job = $this->import('/api/v1/additional-fees/import-payments', $csv, ['student', 'category', 'amount', 'payment_method', 'reason']);

        $this->assertSame('Additional Fee Payment Import', $this->getJson("/api/v1/system-jobs/{$job->id}")->json('data.title'));
        $this->assertSame(3, $job->successful_items);
        $this->assertSame('paid', AdditionalFees::find('f-ada')->status);
        $this->assertSame('paid', AdditionalFees::find('f-alan-2')->status);
        $this->assertSame('unpaid', AdditionalFees::find('f-alan-1')->status);
        $this->assertSame(['bank_transfer', 'cash'], AdditionalFeeTransactions::where('fee_id', 'f-ada')->orderBy('amount')->pluck('payment_method')->all());
        $this->assertSame('cash', AdditionalFeeTransactions::where('fee_id', 'f-alan-2')->value('payment_method'));
        $this->assertEqualsCanonicalizing([
            'Row 4: The student owes no fee in this category (it may already be paid). Bill the fee first.',
            'Row 5: The student owes several fees in this category. Add a Reason column to say which one is paid.',
            'Row 7: The amount is more than what is still owed on the fee. Pay at most the balance.',
            'Row 8: Payment method must be cash, cheque, credit card, debit card or bank transfer.',
        ], $this->summaries($job));
    }

    public function test_required_columns_must_be_matched(): void
    {
        $this->post('/api/v1/additional-fees/import-payments', [
            'file' => UploadedFile::fake()->createWithContent('import.csv', "student,amount\nalovelace,100\n"),
            'mapping' => ['standardFields' => ['student' => 'student', 'amount' => 'amount']],
        ], ['Accept' => 'application/json'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mapping.standardFields.category']);
    }
}
