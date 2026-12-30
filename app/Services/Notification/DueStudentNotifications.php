<?php

namespace App\Services\Notification;

use App\Models\Announcement;
use App\Models\SchoolEvent\SchoolEvent;
use Illuminate\Support\Facades\DB;

/**
 * Things that are published at a time (now or later): exam and resit
 * results, announcements, school events. Each is announced once, when its time
 * comes: results to students, announcements and events to teachers too.
 *
 * An item is claimed by setting its "notified" column where it is still
 * empty, so two runs (or a run and an immediate publish) never both send.
 * Only items published within the last `WINDOW_HOURS` are considered:
 * older ones, from before this existed, are never announced.
 */
class DueStudentNotifications
{
    public const WINDOW_HOURS = 48;

    public function __construct(private StudentNotifier $notifier, private TeacherNotifier $teachers) {}

    /** @return array<string, int> what was announced, by kind */
    public function run(): array
    {
        return [
            'exam_results' => $this->examResults(),
            'resit_results' => $this->resitResults(),
            'announcements' => $this->announcements(),
            'school_events' => $this->schoolEvents(),
        ];
    }

    public function examResults(?string $examId = null): int
    {
        return $this->sweep('exam_result_publications', 'notified_at', $examId ? ['exam_id' => $examId] : [],
            fn ($row) => $this->notifier->examResultsPublished($row->exam_id));
    }

    public function resitResults(?string $resitExamId = null): int
    {
        return $this->sweep('resit_result_publications', 'notified_at', $resitExamId ? ['resit_exam_id' => $resitExamId] : [],
            fn ($row) => $this->notifier->resitResultsPublished($row->resit_exam_id));
    }

    public function announcements(): int
    {
        return $this->sweep('announcements', 'notification_sent_at', [], function ($row) {
            if ($announcement = Announcement::find($row->id)) {
                $this->notifier->announcementPublished($announcement);
                $this->teachers->announcementPublished($announcement);
            }
        }, published: true);
    }

    public function schoolEvents(): int
    {
        return $this->sweep('school_events', 'notification_sent_at', [], function ($row) {
            if ($event = SchoolEvent::find($row->id)) {
                $this->notifier->schoolEventPublished($event);
                $this->teachers->schoolEventPublished($event);
            }
        }, published: true);
    }

    /** Claims each due row of $table and runs $send for it. */
    private function sweep(string $table, string $column, array $where, callable $send, bool $published = false): int
    {
        $now = now();
        $due = DB::table($table)
            ->where($where)
            ->whereNull($column)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', $now)
            ->where('published_at', '>=', $now->copy()->subHours(self::WINDOW_HOURS))
            // Announcements and events: only live ones (not drafts or expired).
            ->when($published, fn ($q) => $q->whereIn('status', ['active', 'scheduled']))
            ->orderBy('published_at')
            ->limit(200)
            ->get();

        $sent = 0;
        foreach ($due as $row) {
            $claimed = DB::table($table)->where('id', $row->id)->whereNull($column)->update([$column => $now]);
            if ($claimed === 1) {
                $send($row);
                $sent++;
            }
        }
        return $sent;
    }
}
