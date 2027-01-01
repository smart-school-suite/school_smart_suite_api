# Teachers and their branches

A teacher is one person with one account who can work in several school branches, of the same
school or of different ones.

| Table | What it holds |
| --- | --- |
| `teachers` | Who they are: name, email, phone, password. No branch, no status |
| `teacher_school_branches` | Where they work: one row per teacher and branch, with `status`, `joined_at`, `left_at` and `history` |
| `teacher_levels`, `teacher_qualifications`, `teacher_specialty_preferences`, `teacher_course_preferences` | What a branch records about them, by `teacher_id` and `school_branch_id` |

`TeacherSchoolBranchSeeder` moved each teacher's branch, status and start date here. The migration
runs it before dropping the old columns and stops, with nothing dropped, if a teacher was not copied.
It also runs on every deploy, where it logs whether every teacher has a branch.

## Reading teachers

- `Teacher::inBranch($branchId, 'active')` gives a branch's teachers. They carry `school_branch_id`
  and `status` for that branch. These are not columns: change them through the membership, and
  don't expect them after `fresh()`.
- `->withBranchData($branchId, ['levels', 'qualifications'])` loads only what that branch recorded.
  Plain `->with('levels')` would include other branches' rows.

## Managing them

`App\Services\Teacher\TeacherBranchService` is the only place memberships change.

| Request (school admins) | Does |
| --- | --- |
| `GET /api/v1/teacher/assignable?search=` | Teachers of the school's other branches who aren't here yet |
| `POST /api/v1/teacher/lookup` | Says whether an `email` (with `phone`, `name`) is `new`, `existing`, `unconfirmed` or already `in_branch`, before anyone fills in the form |
| `POST /api/v1/teacher/assign-existing` | Adds one, by `teacher_id` (same school) or `email` + `phone` (anyone), with `allowed_level_ids` |
| `GET /api/v1/teacher/{id}/branches` | Their branches within this school, now and before, and where they can move |
| `POST /api/v1/teacher/{id}/transfer` | Moves them to another branch of the same school (`school_branch_id`) |
| `DELETE /api/v1/teacher/{id}`, `/bulk-delete` | Takes them out of this branch. Never deletes the teacher |

**Same person?** Registering an email that already has an account reuses it only if the person is
confirmed: within the school by the same name or phone number, otherwise by the same phone number.
Anything else is refused with 409. A name alone never matches, and existing duplicates are not merged.

**Leaving** is refused while the teacher is in a running timetable or has sessions to supervise.
Otherwise the membership gets `left_at`, their courses and specialties are written to `history` and
unassigned, and past slots, exams and records stay. Coming back reopens the same row.

**Between institutions** nothing is shared but the account: other institutions' branches are never
listed or named, and neither can change the name or contact details while both have the teacher.

## Signing in

The app names the branch in `X-School-Branch`. `TeacherBranchContext` checks it against the
memberships on every request; without it, the first branch where the teacher is active and
activated is used. `GET /api/v1/auth/teacher/branches` lists the choices. Activation is per branch.

`GET /api/v1/auth/teacher/schools` tells the teacher what each of their branches records about them:
status, start date, the specialties and levels they may teach, qualifications and number of courses.
A branch they left is not listed.

| 403 code | Meaning |
| --- | --- |
| `BRANCH_ACCESS_DENIED` | The teacher doesn't work in that branch |
| `ACCOUNT_DEACTIVATED` | They are deactivated in that branch |
| `SUBSCRIPTION_INACTIVE` | Their account isn't activated for that branch |

## Timetables

What a teacher is booked for in another branch blocks them here, in class timetables, joint courses,
exams and resits: when generating, when suggesting slots, and again when activating.

- Weekly lessons count only if the two semesters run at the same time on that weekday, from today on.
  Exam sessions count on their date. Only active timetables count, not drafts.
- A branch of the same school is named in the message; another institution is "another institution".
  Its courses, halls and students are never shown.
- Activating and saving lock the teachers' rows (`TeacherSharing::lock()`) before reading anything, so
  two branches can't book the same hour at once.

## Entering marks

`exam.score_entry` says who enters CA and exam scores: `admin` (default), `teacher`, `both`, or
`by_level`, which follows `exam.level_score_entry` (`[{ level_id, score_entry }]`, a level left out is
`admin`). `App\Services\ExamEvaluation\ScoreEntry` reads it and both sides ask it. Resits are always
evaluated by the administration.

| Request (teachers) | Does |
| --- | --- |
| `GET /api/v1/exam/teacher/exams` | The exams their courses are written in, at all their branches, with `mark_entry` (`can_enter`, `reason`) and marks entered per course |
| `GET /api/v1/exam/teacher/exams/{exam}/grades` | The grade scale of an exam or resit of theirs, whoever enters the marks. No grades until the school sets them |
| `GET /api/v1/exam/teacher/exams/{exam}/courses/{course}/marks` | The mark sheet: every candidate, and the grades to evaluate a mark as it is typed |
| `PUT` the same | Saves `marks: [{ candidate_id, mark }]`, all or none. A null mark removes it. Safe to send again |

- `mark` is the exam's own mark; the stored score adds the course's CA mark. Changing a CA mark moves
  the exam total, grade and resit with it.
- `mark_entry.reason`: `school`, `not_started`, `no_grades`, `no_ca` or `published`. `not_started` only
  applies with `SSS_MARKS_WAIT_FOR_EXAM_START=true`; it is off by default while mark entry is being tested.
- A candidate is evaluated only once every course is marked: `exam_candidates.pending_courses` counts
  the ones left. Until then there is no result, no standing, and the exam is not ready to publish.
- The administration's scoring endpoints refuse everyone but school admins, and refuse admins where
  the setting is `teacher`.
