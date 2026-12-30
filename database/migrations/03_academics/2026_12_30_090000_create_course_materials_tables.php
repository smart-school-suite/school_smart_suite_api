<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One upload of one file, from asking for a link to the finished
        // material. A finished upload and its material share the same id, so
        // an upload can never become two materials.
        Schema::create('course_material_uploads', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('school_branch_id');
            $table->uuid('course_id');
            $table->uuid('teacher_id');
            // Chosen by the app: asking again with it continues the same upload.
            $table->uuid('client_upload_id');
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->boolean('publish')->default(true);
            $table->string('original_filename');
            $table->string('extension', 10);
            $table->string('mime_type', 120);
            $table->unsignedBigInteger('size_bytes');
            // Where the app sends the file, and where it is kept once checked.
            $table->string('upload_key');
            $table->string('object_key');
            $table->string('status', 20)->default('pending');
            $table->string('failure_code', 60)->nullable();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cleaned_at')->nullable();
            $table->timestamps();

            $table->unique(['teacher_id', 'client_upload_id'], 'material_uploads_client_unique');
            $table->index(['cleaned_at', 'expires_at'], 'material_uploads_cleanup_index');
            $table->index(['teacher_id', 'status'], 'material_uploads_teacher_status_index');
            $table->foreign('school_branch_id')->references('id')->on('school_branches');
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('teacher_id')->references('id')->on('teachers');
        });

        // The semester is the course's own, so it is not repeated here.
        Schema::create('course_materials', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('school_branch_id');
            $table->uuid('course_id');
            $table->uuid('teacher_id');
            $table->string('system_academic_year_id')->nullable();
            $table->string('title', 150);
            $table->text('description')->nullable();
            $table->string('original_filename');
            $table->string('object_key')->unique('course_materials_object_key_unique');
            $table->string('mime_type', 120);
            $table->string('extension', 10);
            $table->unsignedBigInteger('size_bytes');
            $table->string('status', 20)->default('published');
            $table->timestamp('published_at')->nullable();
            // Set once a deleted material's file is gone from storage too.
            $table->timestamp('file_deleted_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['course_id', 'status', 'published_at'], 'course_materials_course_index');
            $table->index(['school_branch_id', 'created_at'], 'course_materials_branch_index');
            $table->index(['teacher_id', 'created_at'], 'course_materials_teacher_index');
            $table->index(['deleted_at', 'file_deleted_at'], 'course_materials_cleanup_index');
            $table->foreign('school_branch_id')->references('id')->on('school_branches');
            $table->foreign('course_id')->references('id')->on('courses')->onDelete('cascade');
            $table->foreign('teacher_id')->references('id')->on('teachers');
            $table->foreign('system_academic_year_id')->references('id')->on('system_academic_years')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('course_materials');
        Schema::dropIfExists('course_material_uploads');
    }
};
