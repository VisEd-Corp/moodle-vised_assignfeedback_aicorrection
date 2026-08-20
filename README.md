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

1. **Moodle cron must be running.** A submission only *queues* an ad hoc task.
   With no cron, nothing is ever sent. To run it by hand:
   `php admin/cli/adhoc_task.php --execute`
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

## Configure

*Site administration → Plugins → Assignment feedback → AI correction*

| Setting | Value |
|---|---|
| `serviceurl` | Service base URL, no trailing slash. Inside Docker, use the container hostname — never `localhost`, which resolves to the service's own container. |
| `serviceusername` | `lms_service` |
| `servicepassword` | The service's `LMS_PASSWORD` |
| `webhooksecret` | The service's `WEBHOOK_SECRET`, **byte-identical**. A mismatch means every delivery is rejected with 401. |
| `webhooktolerance` | `300`, matching the service's `WEBHOOK_SIGNATURE_TOLERANCE_SECONDS` |

The tolerance is a replay window compared against a signed timestamp. If the two
clocks drift apart by more than that, every delivery reads as a replay and is
refused. Check with `timedatectl` if unexplained 401s appear.

### Per assignment

In the assignment settings:

- **Submission types** → File submissions, accepted types `.pdf`, maximum 1 file.
  The plugin looks for exactly one PDF in the submission area.
- **Grade** → a numeric maximum. A scale or "no grade" makes the plugin skip
  publishing, because mapping a percentage onto an arbitrary scale would invent
  a meaning the service never sent.
- **Feedback** → enable **AI correction** and pick a mode:
  - **Autocorrected** — the score and feedback are published with no human gate
  - **Supervised** (default) — the result is held for a teacher to review

The student is always told the assessment was machine-produced, and whether a
human reviewed it.

## How it works

```
student submits  →  assessable_submitted event  →  ad hoc task (cron)
                                                        │
                                    POST /api/v1/correction
                                                        │
                              service downloads the PDF from file.php
                                                        │
                     POST webhook.php, HMAC-signed over the raw body
                                                        │
                          score stored  →  grade published (Autocorrected)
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
vendor/bin/phpunit public/mod/assign/feedback/aicorrection/tests/helper_test.php
```

`init.php` needs `$CFG->phpunit_prefix` and `$CFG->phpunit_dataroot` in
`config.php`; the Moodle installer does not write them.

## License

GPL v3 or later. See [LICENSE](LICENSE).
