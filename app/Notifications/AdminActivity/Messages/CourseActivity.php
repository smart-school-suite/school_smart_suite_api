<?php

namespace App\Notifications\AdminActivity\Messages;

use App\Notifications\AdminActivity\AdminActivity;
use App\Constant\Authorization\Permissions\Course\CoursePermissions;

class CourseActivity extends ResourceActivity
{
    protected static function key(): string
    {
        return 'course';
    }

    protected static function permission(): ?string
    {
        return CoursePermissions::VIEW;
    }

    /** "CSC101 – Introduction to Programming". */
    public static function label(object $course): string
    {
        $code = trim((string) ($course->course_code ?? ''));
        $title = trim((string) ($course->course_title ?? ''));

        return $code !== '' && $title !== '' ? "{$code} – {$title}" : ($title !== '' ? $title : $code);
    }

    protected static function one(?string $name): string
    {
        return 'the course ' . AdminActivity::name($name);
    }

    protected static function fieldLabels(): array
    {
        return ['course_title' => 'title', 'course_code' => 'code', 'credit' => 'credit value', 'semester_id' => 'semester', 'specialty_id' => 'specialty'];
    }

    protected static function consequence(string $action, bool $many): ?string
    {
        return match ($action) {
            'created' => 'It can now be assigned to teachers and added to timetables.',
            'deleted' => $many ? 'They have been removed from the course list.' : 'It has been removed from the course list.',
            'activated' => $many ? 'They can be scheduled and assigned again.' : 'It can be scheduled and assigned again.',
            'deactivated' => $many ? 'They won\'t appear in new timetables or exams until they are activated again.' : 'It won\'t appear in new timetables or exams until it is activated again.',
            default => null,
        };
    }
}
