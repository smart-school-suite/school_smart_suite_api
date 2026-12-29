<?php

namespace Tests\Feature\StudentBatch;

use App\Http\Requests\StudentBatch\BulkUpdateStudentBatchRequest;
use App\Http\Requests\StudentBatch\CreateStudentBatchRequest;
use App\Http\Requests\StudentBatch\UpdateStudentBatchRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Batch names are letters only, in the forms as in the import, like the desktop's nameSchema. */
class StudentBatchNameTest extends TestCase
{
    use RefreshDatabase;

    private function errors(string $requestClass, array $data): array
    {
        $request = new $requestClass();
        return Validator::make($data, $request->rules(), [], $request->attributes())->errors()->toArray();
    }

    public function test_create_accepts_letter_names(): void
    {
        foreach (['Pioneers', "Class d'Excellence", 'Trail-Blazers', 'Élite'] as $name) {
            $this->assertSame([], $this->errors(CreateStudentBatchRequest::class, ['name' => $name, 'description' => 'x']), $name);
        }
    }

    public function test_create_refuses_numbers_symbols_and_short_names(): void
    {
        $cases = [
            'Batch of 2027' => 'The batch name cannot contain numbers.',
            '2025/2026' => 'The batch name cannot contain numbers.',
            'Cohort_A' => 'The batch name can only contain letters, spaces, apostrophes and hyphens.',
            'Ab' => 'The batch name field must be at least 3 characters.',
        ];
        foreach ($cases as $name => $message) {
            $this->assertSame([$message], $this->errors(CreateStudentBatchRequest::class, ['name' => $name, 'description' => 'x'])['name'] ?? null, $name);
        }
        $this->assertArrayHasKey('name', $this->errors(CreateStudentBatchRequest::class, ['name' => str_repeat('a', 101), 'description' => 'x']));
    }

    public function test_update_and_bulk_update_use_the_same_rule(): void
    {
        $this->assertSame(['The batch name cannot contain numbers.'], $this->errors(UpdateStudentBatchRequest::class, ['name' => 'Batch of 2027'])['name']);
        $this->assertSame([], $this->errors(UpdateStudentBatchRequest::class, ['description' => 'only the description']));

        DB::table('student_batches')->insert(['id' => 'b-1', 'name' => 'Pioneers', 'description' => 'x', 'school_branch_id' => 'branch-1']);
        $errors = $this->errors(BulkUpdateStudentBatchRequest::class, ['student_batches' => [['student_batch_id' => 'b-1', 'name' => 'Batch 2027']]]);
        $this->assertSame(['The batch name cannot contain numbers.'], $errors['student_batches.0.name']);
    }
}
