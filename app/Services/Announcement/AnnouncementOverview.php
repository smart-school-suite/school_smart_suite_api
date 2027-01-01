<?php

namespace App\Services\Announcement;

use App\Models\Announcement;
use App\Models\Announcement\AnnouncementRecipient;
use App\Models\AnnouncementCategory;
use App\Models\Department;
use App\Models\Educationlevels;
use App\Models\Schooladmin;
use App\Models\Specialty;
use App\Models\Student;
use App\Models\Teacher;
use Illuminate\Support\Carbon;

/**
 * What the details drawers show beyond an announcement's own columns: who
 * wrote it, who it is for (in names, not ids), how many it reached and how
 * many have seen it, and its timeline. For a category: how many of its
 * announcements are in each state, and the latest ones.
 */
class AnnouncementOverview
{
    public const STATES = ['draft', 'scheduled', 'active', 'expired'];

    private const NAMES_KEY = ['department_ids' => 'departments', 'specialty_ids' => 'specialties', 'level_ids' => 'levels'];

    private const ACTORS = ['student' => Student::class, 'teacher' => Teacher::class, 'admin' => Schooladmin::class];

    public function forAnnouncement(Announcement $announcement): array
    {
        return [
            'state' => $this->state($announcement),
            'author' => $this->author($announcement),
            'tags' => array_values(array_filter($this->decode($announcement->tags), 'is_array')),
            'audience' => $this->audience($announcement),
            'reach' => $this->reach($announcement),
        ];
    }

    public function forCategory(AnnouncementCategory $category): array
    {
        $announcements = Announcement::where('school_branch_id', $category->school_branch_id)
            ->where('category_id', $category->id);

        $counts = (clone $announcements)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total', 'status');
        $byState = collect(self::STATES)->mapWithKeys(fn ($state) => [$state => (int) ($counts[$state] ?? 0)])->all();

        return [
            'announcement_count' => array_sum($byState),
            'by_state' => $byState,
            'latest' => (clone $announcements)
                ->with('announcementLabel')
                ->orderByDesc('updated_at')
                ->limit(5)
                ->get()
                ->map(fn (Announcement $announcement) => [
                    'id' => $announcement->id,
                    'title' => $announcement->title,
                    'status' => $announcement->status,
                    'label' => $announcement->announcementLabel?->name,
                    'published_at' => $announcement->published_at?->toIso8601String(),
                    'expires_at' => $announcement->expires_at?->toIso8601String(),
                    'updated_at' => $announcement->updated_at?->toIso8601String(),
                ])
                ->all(),
            'last_used_at' => (clone $announcements)->max('created_at'),
        ];
    }

    /**
     * Where the announcement stands now, and what happens next. An active
     * announcement past its expiry date is expired even before the job that
     * moves it has run.
     */
    private function state(Announcement $announcement): array
    {
        $now = Carbon::now();
        $status = $announcement->status;
        if ($status === 'active' && $announcement->expires_at && $announcement->expires_at->lte($now)) {
            $status = 'expired';
        }

        return [
            'status' => $status,
            'is_visible' => $status === 'active',
            'publishes_in_seconds' => $status === 'scheduled' && $announcement->published_at
                ? max(0, $now->diffInSeconds($announcement->published_at, false))
                : null,
            'expires_in_seconds' => $status === 'active' && $announcement->expires_at
                ? max(0, $now->diffInSeconds($announcement->expires_at, false))
                : null,
            'notification_sent_at' => $announcement->notification_sent_at
                ? Carbon::parse($announcement->notification_sent_at)->toIso8601String()
                : null,
        ];
    }

    private function author(Announcement $announcement): ?array
    {
        $author = $announcement->announcementAuthor->first();
        $person = $author?->authorable;
        if (!$author) {
            return null;
        }

        return [
            'name' => $person?->name ?: trim(($person?->first_name ?? '') . ' ' . ($person?->last_name ?? '')) ?: null,
            'type' => $this->actorOf($author->authorable_type),
        ];
    }

    /**
     * Who the announcement is for, as chosen: the whole school, or per group
     * (students, teachers, admins) the departments, specialties and levels by
     * name, and how many people were picked one by one.
     */
    private function audience(Announcement $announcement): array
    {
        $audience = $this->decode($announcement->audience);
        if (!empty($audience['school_wide'])) {
            return ['school_wide' => true, 'groups' => []];
        }

        $branch = $announcement->school_branch_id;
        $names = [
            'department_ids' => fn (array $ids) => Department::where('school_branch_id', $branch)->whereIn('id', $ids)->pluck('department_name')->all(),
            'specialty_ids' => fn (array $ids) => Specialty::where('school_branch_id', $branch)->whereIn('id', $ids)->pluck('specialty_name')->all(),
            'level_ids' => fn (array $ids) => Educationlevels::whereIn('id', $ids)->pluck('name')->all(),
        ];

        $groups = [];
        foreach (['student' => 'student_audience', 'teacher' => 'teacher_audience', 'admin' => 'admin_audience'] as $actor => $key) {
            $entries = array_filter($this->decode($audience[$key] ?? []), 'is_array');
            if (!$entries) {
                continue;
            }
            $ids = function (string $field) use ($entries): array {
                $all = [];
                foreach ($entries as $entry) {
                    foreach ((array) ($entry[$field] ?? []) as $id) {
                        $all[] = $id;
                    }
                }
                return array_values(array_unique($all));
            };
            $group = ['actor' => $actor];
            foreach ($names as $field => $lookup) {
                $picked = $ids($field);
                $group[self::NAMES_KEY[$field]] = $picked ? $lookup($picked) : [];
            }
            $group['individual_count'] = count($ids('individual_ids'));
            $groups[] = $group;
        }

        return ['school_wide' => false, 'groups' => $groups];
    }

    /** How many people it was sent to and how many have seen it, per group. */
    private function reach(Announcement $announcement): array
    {
        $rows = AnnouncementRecipient::where('announcement_id', $announcement->id)
            ->where('school_branch_id', $announcement->school_branch_id)
            ->selectRaw('recipient_type, count(*) as total, sum(case when seen_at is null then 0 else 1 end) as seen')
            ->groupBy('recipient_type')
            ->get();

        $byActor = [];
        foreach ($rows as $row) {
            $actor = $this->actorOf($row->recipient_type);
            $byActor[$actor] ??= ['actor' => $actor, 'total' => 0, 'seen' => 0];
            $byActor[$actor]['total'] += (int) $row->total;
            $byActor[$actor]['seen'] += (int) $row->seen;
        }

        return [
            'total' => array_sum(array_column($byActor, 'total')),
            'seen' => array_sum(array_column($byActor, 'seen')),
            'by_actor' => array_values($byActor),
        ];
    }

    private function actorOf(?string $type): string
    {
        foreach (self::ACTORS as $actor => $class) {
            if ($type === $class || $type === (new $class())->getMorphClass() || strtolower((string) $type) === $actor) {
                return $actor;
            }
        }
        return strtolower(class_basename((string) $type)) ?: 'unknown';
    }

    /** Tags and audience are stored JSON-encoded inside an array cast, so they can arrive as a string. */
    private function decode(mixed $value): array
    {
        while (is_string($value)) {
            $decoded = json_decode($value, true);
            if ($decoded === null && $value !== 'null') {
                return [];
            }
            $value = $decoded;
        }
        return is_array($value) ? $value : [];
    }
}
