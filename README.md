# AI Correction — `assignfeedback_aicorrection`

A feedback subplugin for `mod_assign`. When a student submits a PDF to an
assignment, it sends the file to the VisEd AI correction service, receives the
score and written feedback over a signed webhook, and — in Autocorrected mode —
publishes the grade.

The plugin does the plumbing. The grading itself happens in the service.

## Requirements

| | |
|---|---|
| Moodle | **5.2** or later (`requires = 2026042000`, the 5.2 branching date) |
| PHP | **8.0** or later |
| Service | must expose the **v2 contract** — see below |

The service side is not optional. This plugin sends `attempt_id` /
`assignment_id`, declares `assignment_kind`, reads `grade_100` from the webhook
root, and requires an HMAC signature on every delivery. A service without those
will reject the submission with 422 and have its callbacks rejected with 401.
Check before installing:

```bash
curl -s https://YOUR_SERVICE/openapi.json \
  | python3 -c 'import json,sys; p=json.load(sys.stdin)["components"]["schemas"]["CorrectionRequest"]["properties"]; print({k: k in p for k in ("attempt_id","assignment_id","assignment_kind")})'
```

All three must be `True`.

### Three environment requirements

These are what make the plugin work or silently do nothing:

1. **Moodle's global cron must be running.** The plugin registers a native
   scheduled worker that drains its correction queue every minute, as well as
   the recovery task for lost results. A submission only *queues* work, so with
   no site cron nothing is ever sent. A dedicated 30-second worker is also
   available when lower latency is required; see below.
2. **Moodle must reach the service** (outbound HTTP).
3. **The service must reach Moodle** (inbound HTTP), specifically
   `{wwwroot}/mod/assign/feedback/aicorrection/file.php` — where it downloads
   the PDF — and `.../webhook.php`, where it posts the result. Both live outside
   `/webservice/`, so a WAF rule blocking that prefix does not affect them.

## Install

The directory inside Moodle **must** be named `aicorrection`. The component is
`assignfeedback_aicorrection` — type `assignfeedback`, name `aicorrection` — and
Moodle resolves the path from the name alone.

```
public/mod/assign/feedback/aicorrection/     # Moodle 5.x, docroot is public/
```

Baked into an image:

```dockerfile
COPY plugins/assignfeedback/aicorrection/ /var/www/html/public/mod/assign/feedback/aicorrection/
```

Or by hand:

```bash
git clone https://github.com/VisEd-Corp/vised-moodle-aicorrection.git \
  /var/www/html/public/mod/assign/feedback/aicorrection
```

Then:

```bash
php admin/cli/upgrade.php --non-interactive
php admin/cli/purge_caches.php
```

### Queue worker

Installing or upgrading the plugin automatically registers **Process queued AI
correction submissions** in Moodle's native scheduled-task list. It runs every
minute and processes only this plugin's pending correction tasks. The existing
**Recover corrections whose result never arrived** task continues to run every
15 minutes. Both are visible at:

*Site administration → Server → Tasks → Scheduled tasks*

The only infrastructure requirement is that Moodle's global cron itself runs,
because every Moodle component depends on it:

```bash
php admin/cli/cron.php --keep-alive=60
```

Moodle's scheduled-task expressions have one-minute resolution. If corrections
must start within about 30 seconds, the plugin also includes a dedicated worker
that processes only AI correction submission tasks. Its default interval
performs two small queue checks per minute while idle and does not create
overlapping workers:

```bash
php public/mod/assign/feedback/aicorrection/cli/correction_worker.php --interval=30
```

The worker checks the queue immediately when it starts and then every 30
seconds. It does not send an HTTP request to the AI service while the queue is
empty. The interval may be set from 10 to 3600 seconds, but 30 seconds is the
recommended balance between response time and database load. A Moodle lock
allows only one copy of this worker to run at a time, so an accidental duplicate
exits without processing the same correction twice.

Run the command from the Moodle root. For example, in PowerShell on Windows:

```powershell
Set-Location "C:\path\to\moodle"
php .\public\mod\assign\feedback\aicorrection\cli\correction_worker.php --interval=30
```

Keep the process alive with the environment's service manager and configure it
to restart after a failure or reboot. On Linux, use systemd or Supervisor; on
Windows, use Task Scheduler; in a container deployment, define a dedicated
long-running service in Docker Compose. The command must run as the same
operating-system user as Moodle and from the Moodle root.

Installing or upgrading a Moodle plugin cannot create an operating-system
service by itself. Therefore the **native one-minute worker is automatic once
the site cron is active**, but keeping the optional 30-second CLI worker alive
still requires the environment's service manager. The dedicated worker is not a
replacement for Moodle's global cron: reconciliation and tasks belonging to
Moodle core or other plugins still require `admin/cli/cron.php`.

For diagnostics or a one-shot local run:

```bash
php public/mod/assign/feedback/aicorrection/cli/correction_worker.php --once
```

## Configure

*Site administration → Plugins → Assignment feedback → AI correction*

| Setting | Value |
|---|---|
| `serviceurl` | Service base URL, no trailing slash. Inside Docker, use the container hostname — never `localhost`, which resolves to the service's own container. |
| `serviceusername` | `lms_service` |
| `servicepassword` | The service's `LMS_PASSWORD` |
| `webhooksecret` | The service's `WEBHOOK_SECRET`, **byte-identical**. A mismatch means every delivery is rejected with 401. |
| `webhooktolerance` | `300`, matching the service's `WEBHOOK_SIGNATURE_TOLERANCE_SECONDS` |

The same page also defines the defaults used by newly created assignments:
whether AI correction starts enabled, the publication mode, the prompt mode,
and the institution name. Existing assignments keep their own saved values.

The tolerance is a replay window compared against a signed timestamp. If the two
clocks drift apart by more than that, every delivery reads as a replay and is
refused. Check with `timedatectl` if unexplained 401s appear.

### Per assignment

In the assignment settings:

- **Submission types** → File submissions, accepted types `.pdf`, maximum 1 file, maximum size 10 MB.
  The plugin looks for exactly one PDF in the submission area and refuses files
  above 10 MB. The Moodle site and course upload limits must also be at least
  10 MB for this option to be available in the assignment form.
- **Grade** → a numeric maximum. A scale or "no grade" makes the plugin skip
  publishing, because mapping a percentage onto an arbitrary scale would invent
  a meaning the service never sent.
- **Grading method** → use **Simple direct grading**. The custom rubric described
  below configures the AI prompt; it is not a Moodle advanced-grading rubric and
  does not populate Moodle rubric cells.
- **Feedback** → enable **AI correction** and pick a mode:
  - **Autocorrected** — the score and feedback are published with no human gate
  - **Supervised** (default) — the result is held for a teacher to review
- Keep **Manage retry workflow automatically** enabled unless the course manages
  attempts itself. The plugin then sets the assignment to manual reopening with
  unlimited attempts, which supports both closing a reviewed submission and
  giving the student another attempt.

The student is always told the assessment was machine-produced, and whether a
human reviewed it.

### Prompt configuration

The prompt configuration is saved per assignment and frozen when the student
submits. Editing the assignment later does not change a correction that is
already queued or running.

- **Standard correction** uses the service's standard academic-paper prompt.
  Teachers can set the institution name, additional instructions, and the point
  distribution for Title, Abstract, Introduction, Development and Analysis,
  Conclusion, and References. Section points must total 100.
- **Custom correction** lets the teacher set the project type, evaluation
  objective, correction instructions, and a rubric of up to 20 criteria. Each
  criterion has a stable ID, name, description, and weight. Criterion weights
  must total 100%.

The exact configuration and its hash are stored with the attempt so a teacher
can audit which instructions produced a result.

### Simulate a correction

For an existing assignment, open its settings and use **AI correction →
Simulate correction → Open correction simulator**. Save any prompt changes
before opening the simulator, then upload one sample PDF of up to 10 MB.

The simulator sends the saved Standard or Custom configuration to
`POST /api/v1/correction/simulate`, displays the preview score, feedback,
criterion breakdown, configuration hash and runtime identifiers, and refreshes
while the service is processing it. A simulation has its own signed PDF URL and
webhook endpoint. It never creates a student attempt, changes a grade, publishes
feedback, or affects activity completion. The sample should therefore be a
purpose-made test document without student personal data.

### Assignment logs

For an existing AI-enabled assignment, use **AI correction → Logs → View AI
correction logs**. The plugin pages expose three related tabs: Configuration,
Simulate correction and Logs.

The log screen provides status totals, the last native-worker and recovery-task
heartbeats, and a filterable timeline for submission queueing, worker dispatch,
service acceptance, signed webhook delivery, retries, teacher review,
re-correction, simulation and lost-result recovery. Filters include student,
operation, level, Job ID and period. While work is pending the page refreshes
every ten seconds. The filtered result can be exported as JSON or CSV; only site
administrators receive the sanitised technical context in JSON exports.

Teachers with `mod/assign:grade` can read the operational timeline. Technical
JSON details are restricted to site administrators. Passwords, bearer tokens,
webhook secrets, cookies, prompt data and token-bearing file or webhook URLs are
redacted before storage. Logging is non-fatal: a database error while writing a
diagnostic entry never breaks a submission, webhook or grading action.

Information and warning entries are retained for 30 days by default; errors are
retained for 90 days. Both values are configurable in the plugin's site
settings. The daily **Remove expired AI correction operational logs** task
enforces those windows, and deleting an assignment deletes its timeline.

### Teacher review and student retries

In Supervised mode, the AI result reaches `completed` but remains private until
a user with `mod/assign:grade` reviews it:

1. Open the assignment and select **View all submissions**.
2. Select the correct student and choose **Grade**.
3. Review the score, feedback, and per-criterion breakdown in the **AI
   correction** panel.
4. Choose one of the plugin actions:
   - **Publish grade and close assessment** publishes the reviewed result and
     locks the submission. Moodle then hides **Edit submission** and **Remove
     submission** for that student.
   - **Publish feedback and allow another attempt** publishes the current
     feedback but leaves the workflow open by creating another Moodle attempt.
     The student then sees the explicit **Submit a new attempt** button, which
     opens Moodle's normal submission form.
   - **Resubmit this attempt for AI correction** discards the stored AI preview
     for that attempt and queues it again using the assignment's currently
     saved prompt configuration. This does not create a new student attempt.

The large user name in Moodle's grading screen is the person being evaluated,
not the signed-in account. Use separate accounts in tests and production:

- an administrator manages the Moodle installation;
- a teacher creates assignments and reviews results;
- a student submits work and cannot edit grades.

Site administrators can both submit and grade, so using the administrator as a
student can make the workflow appear to grant student grading access when it
does not. This plugin never assigns roles or grants `mod/assign:grade`.

If a student removes an open submission, the plugin invalidates its AI result
and clears the old grade. Saving a replacement PDF queues a new correction,
shows the pending state immediately, and associates the new result with the
replacement submission. A published-and-closed submission cannot be removed or
edited unless a teacher reopens it through Moodle's attempt workflow.

## How it works

```
student submits  →  submission event  →  pending state  →  ad hoc task (queue worker)
                                                        │
                                    POST /api/v1/correction
                                                        │
                              service downloads the PDF from file.php
                                                        │
                     POST webhook.php, HMAC-signed over the raw body
                                                        │
                    score stored  →  automatic publication (Autocorrected)
                                 └→  teacher review (Supervised)
```

Submission is idempotent per attempt on the service side: a repeated send
returns the original `job_id` with `status: "duplicate"` and does not produce a
second correction.

### What this plugin does not decide

It stores and displays the Score the service returns for one attempt. It does
not decide pass/fail, Letter Grade, or GPA — those come from the Program's Grade
Range. It does apply one combination rule: when an assignment allows several
attempts, the **best** Score among them is what reaches the gradebook, because
`mod_assign` on its own sends the most recent one.

## Recovering a lost result

A correction reaches its grade over a webhook, so a delivery lost for good would
otherwise leave the row at `awaitingcorrection` forever. The scheduled task
**Recover corrections whose result never arrived** watches for that, every
fifteen minutes.

It does not read the result and apply it. `GET /api/v1/correction/{job_id}`
returns the service's internal task dict, where the grade still sits inside
`analysis_data` and no `schema_version` is set — reading it would mean
reimplementing the promotion the service does when it builds a webhook payload.
Instead the task asks the service to **send the webhook again**, so the service
formats and signs it and `webhook.php` applies it through the same verified path
as a first delivery.

Three settings bound it:

| Setting | Default | What it decides |
|---|---|---|
| Grace period | 15 min | How long a correction is left alone. Below the time a correction normally takes, the task would chase results still on their way. |
| Maximum redelivery requests | 8 | After this many asks with nothing arriving, the correction is marked failed. Hitting it usually means the service cannot reach this site. |
| Give up after | 24 h | For a job the service never finished at all, where there is no result to ask for and so no request is ever spent. |

Being marked failed is not final: the webhook handler matches on `job_id` and
ignores the current status, so a delivery that shows up later still lands. What
it buys is visibility — a correction pending forever looks like nothing
happening, while a failed one carries a reason.

Short-lived provider failures such as HTTP 503, temporary unavailability, high
demand, or timeouts are requeued automatically with bounded exponential backoff
(30, 60, 120 seconds, capped at 300 seconds). Permanent failures remain visible
to the teacher instead of retrying forever.

The task needs site cron to be running, like the submission it recovers.

## Known limitations

**The best-score rule applies to Autocorrected only.** In Supervised mode the
teacher writes the grade through `mod_assign`'s own form, and the plugin is not
in that path — so the gradebook follows the last publication rather than the
best attempt. Overriding a teacher's grade silently would be worse than the
inconsistency.

**The HTTP client bypasses Moodle's cURL host blocklist.** `service_client` uses
`new curl(['ignoresecurity' => true])`, which is needed when the service sits on
a private address or a non-standard port. It means `curlsecurityblockedhosts`
does not protect this call path.

## Tests

```bash
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite assignfeedback_aicorrection_testsuite
```

`init.php` needs `$CFG->phpunit_prefix` and `$CFG->phpunit_dataroot` in
`config.php`; the Moodle installer does not write them.

## License

GPL v3 or later. See [LICENSE](LICENSE).
