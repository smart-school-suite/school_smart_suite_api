# Course learning materials

Teachers share documents with the classes of the courses they teach; students of those classes download them. MySQL says what exists and who may use it. The files are in a private R2 bucket of their own (`R2_MATERIALS_BUCKET`), and travel directly between the phones and R2: the API only signs short-lived links and looks at what arrived.

| Where | What |
| --- | --- |
| `App\Services\CourseMaterial\MaterialAccess` | Who can use what. The only place that decides it |
| `MaterialUploads` | Starting, finishing and cancelling an upload |
| `CourseMaterialService` | Lists, editing, deleting, download links |
| `MaterialStorage` | The bucket: links, checks, copies, deletions |
| `MaterialFileInspector` | Whether a file is really the document it claims to be |
| `MaterialLimits` | Allowed types and sizes for a branch. Plan-based limits or storage quotas would go here |
| `MaterialCleanup` | `course-materials:clean`, every hour |

## Who can do what

- **Teachers** upload to the courses `TeacherLessons::courses()` says they teach now (assigned to them, or on their timetable), in any branch where they are active and activated. They see their own materials and what colleagues published for the same course. Only the uploader edits, unpublishes or deletes.
- **Students** see published materials of the active courses of their class: the same courses as on their Courses page.
- The branch always comes from the account and the course. Ids of another branch, course or teacher answer 404, as if they did not exist.
- Losing a course means losing its materials, on both sides. The files stay for the course's other teachers and students.

`GET course/teacher/courses` says for each course what has been added: `materials: {count, hidden_count, last_added_at}`, as that teacher sees it.

## Uploading

```
app  → POST course/teacher/courses/{courseId}/material-uploads     checks teacher, course, type, size; signs a link
app  → PUT  {target.url}, with target.headers                      the file goes to R2: course-material-uploads/{id}.{ext}
app  → POST course/teacher/material-uploads/{id}/complete          checks the file that arrived, moves it, creates the material
```

- **The link takes one file.** The size and type are part of its signature, so R2 refuses anything else. It lasts 15 minutes to *start* sending. Ask for another by starting again with the same `client_upload_id`; the upload itself stays open for 2 hours.
- **Nothing the app says is trusted.** `complete` reads the stored file's size and type from R2, and the parts of the file that tell what it is: a PDF's header, the parts list of an Office file, the streams of an old Office file. Renamed programs, archives and installers are refused, as are files with macros or a password.
- **Checked files are moved** to `schools/{branch}/courses/{course}/materials/{id}.{ext}`, inside R2 and only if unchanged since the check. No upload link ever points there, so an old link can't replace a published file.
- **Repeating is safe.** The material has the upload's id, so an upload can't become two. One request at a time can check an upload (`verifying`); the others get `UPLOAD_BEING_CHECKED`. If the check crashed it can be taken over after 5 minutes.
- **When something fails**, a refused file is deleted. If R2 or the database failed, the upload goes back to `pending` and can be finished again; a copy without a material is deleted.

Upload states: `pending` → `verifying` → `completed`, or `failed`, `cancelled`, `expired`.

A virus scan would go in `MaterialUploads::verify()`; if it takes long, as a new state between `verifying` and `completed`. Students can't see a file before `completed`.

## Endpoints

All under `/api/v1/course`, with the usual `{status, message, data, errors, meta}`. Errors have the code in `message` and a sentence for people in `errors.description`.

### Teachers

| Request | Notes |
| --- | --- |
| `GET teacher/materials` | Filters: `course_id`, `semester_id`, `academic_year_id`, `status` (`draft`, `published`), `mine`, `type`, `search`, `page`, `per_page` (up to 50). `meta.pagination`, and `meta.limits`: `{max_file_size, extensions}` |
| `GET teacher/materials/{id}` | |
| `PATCH teacher/materials/{id}` | Any of `title`, `description`, `published` |
| `DELETE teacher/materials/{id}` | Deletes the file too |
| `POST teacher/materials/{id}/download` | `{url, expires_at}` |
| `POST teacher/courses/{courseId}/material-uploads` | Body below. 201 with a `target`; 200 with the `material` if this upload was already finished |
| `POST teacher/material-uploads/{id}/complete` | The material |
| `DELETE teacher/material-uploads/{id}` | Cancels it |

```json
{
  "client_upload_id": "a UUID made once per chosen file, sent again on every retry",
  "filename": "Week 1.pdf", "mime_type": "application/pdf", "size_bytes": 482133,
  "title": "Introduction", "description": "Read before class.", "publish": true
}
```

```json
{
  "id": "…", "status": "pending", "expires_at": "…", "material": null,
  "target": { "method": "PUT", "url": "https://…", "headers": { "Content-Type": "application/pdf" }, "expires_at": "…" }
}
```

### Students

| Request | Notes |
| --- | --- |
| `GET student/materials` | Same filters, without `status` and `mine` |
| `GET student/materials/{id}` | |
| `POST student/materials/{id}/download` | `{url, expires_at}`: 5 minutes to start the download |

A material:

```json
{
  "id": "…", "title": "Introduction", "description": "Read before class.",
  "filename": "Week 1.pdf", "extension": "pdf", "mime_type": "application/pdf", "size_bytes": 482133,
  "course": { "id": "…", "code": "SWE101", "title": "Data Structures" },
  "semester": { "id": "…", "name": "first semester" }, "academic_year": { "id": "…", "name": "2026/2027" },
  "uploaded_by": { "id": "…", "name": "…" }, "published_at": "…",
  "status": "published", "can_manage": true, "school_branch_id": "…", "created_at": "…", "updated_at": "…"
}
```

The last line is for teachers only. A material's file never changes: to replace it, upload a new one and delete the old. So a phone that has the file of an id never needs it again.

| Code | Status | Meaning |
| --- | --- | --- |
| `COURSE_NOT_FOUND`, `MATERIAL_NOT_FOUND`, `UPLOAD_NOT_FOUND` | 404 | It doesn't exist, or isn't theirs |
| `NOT_YOUR_MATERIAL` | 403 | A colleague's material |
| `FILE_TYPE_NOT_ALLOWED`, `FILE_TOO_LARGE` | 422 | Refused before sending |
| `FILE_NOT_RECEIVED` | 409 | Nothing arrived: send the file again |
| `FILE_SIZE_MISMATCH`, `FILE_TYPE_MISMATCH`, `FILE_CONTENT_MISMATCH`, `FILE_HAS_MACROS`, `FILE_PASSWORD_PROTECTED` | 422 | The file that arrived is refused, for good |
| `UPLOAD_BEING_CHECKED` | 409 | Ask again in a moment |
| `UPLOAD_MISMATCH` | 409 | This `client_upload_id` belongs to another file |
| `UPLOAD_CLOSED` | 410 | Failed, cancelled or expired: start with a new `client_upload_id` |
| `UPLOAD_COMPLETED` | 409 | Too late to cancel |
| `TOO_MANY_UPLOADS` | 429 | 10 unfinished uploads |

Rate limits, per person and minute: 40 upload requests, 60 download links.

## Clean-up

Deleting a material hides it at once and deletes its file; if R2 is down, the hourly `course-materials:clean` does it later. The same command removes the files of uploads an hour after they expired, and upload records after 30 days. A course can't be deleted while it has materials.

## Configuration

The `R2_*` account and key that pictures already use, and a bucket only for course materials.

That bucket must not be `R2_BUCKET`: pictures are public there, at the CDN's address, and a signed link shows a file's path, so anyone with a link could make a permanent one. Until `R2_MATERIALS_BUCKET` names another bucket, uploads and downloads answer 500 and say so in the log.

1. In Cloudflare, create an R2 bucket. Leave its public access off: no `r2.dev` address and no custom domain.
2. Let the API token of `R2_ACCESS_KEY_ID` read and write objects in it.
3. Set `R2_MATERIALS_BUCKET` to its name on the server.

| Variable | Default | |
| --- | --- | --- |
| `R2_MATERIALS_BUCKET` | none | The private bucket. Required |
| `COURSE_MATERIAL_MAX_MB` | 50 | Largest file. Optional |

Other limits are in [`config/course_materials.php`](../config/course_materials.php).

Recommended in Cloudflare, as a second safety net: a lifecycle rule on the bucket that deletes objects with the prefix `course-material-uploads/` after 2 days. The apps need no CORS rule; a browser client would (`PUT` and `GET` from its origin, with the `Content-Type` header).
