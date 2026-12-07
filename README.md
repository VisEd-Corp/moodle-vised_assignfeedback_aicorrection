# VisEd AI Correction (`assignfeedback_aicorrection`)

A Moodle assignment feedback subplugin (`mod_assign`) that sends submitted PDF documents to the external **VisEd `ai-correction`** service, tracks live processing state, receives HMAC-signed grading callbacks, and supports both teacher-reviewed publication (**Supervised** mode) and automated publication (**Autocorrected** mode).

> **Note:** This plugin handles Moodle integration, queueing, signed file/webhook exchange, review workflows, and operational observability. AI document parsing and rubric evaluation are performed by the external `ai-correction` service.

---

## Features & Workspace Tabs

- **VisEd AI Correction queue status (`queue.php`):** Live auto-refreshing monitor showing KPI badges, column filtering/sorting, progress bars, modal grade/feedback inspection, and batch actions (*Send to AI*, *Publish grades*, *Reset*).
- **Assignment configuration (`configure.php`):** Per-assignment toggle, publication mode (*Supervised* / *Autocorrected*), retry workflow management, and *Standard* or *Custom* weighted rubric editor.
- **Simulate correction (`simulate.php`):** Teacher-only sandbox that sends a sample PDF using the assignment's saved prompt configuration without creating student grades or affecting course completion.
- **Logs (`logs.php`):** Sanitised operational timeline with worker/recovery heartbeats, filters (level, operation, student, Job ID, period), and JSON/CSV export.
- **Service settings (`service_settings.php`):** Site-administrator settings for the external service URL, credentials, webhook HMAC secret/tolerance, reconciliation windows, and log retention.

---

## Compatibility & Requirements

| Component | Supported / Required |
|---|---|
| **Moodle** | 5.2 – 5.3+ (`requires = 2026042000`) |
| **PHP** | 8.2 – 8.4 |
| **Databases** | MariaDB / MySQL and PostgreSQL |
| **External service** | VisEd `ai-correction` v2 API (`POST /api/v1/correction`, `POST /api/v1/correction/simulate`) |

### Network & Cron Prerequisites

1. **Moodle site cron must run regularly:** Installing the plugin registers the scheduled tasks `process_correction_queue` (every minute), `reconcile_corrections` (every 15 minutes), and `cleanup_logs` (daily). An optional dedicated 30-second CLI worker is provided at `cli/correction_worker.php`.
2. **Outbound HTTP:** Moodle must reach the configured `serviceurl`.
3. **Inbound HTTP:** The `ai-correction` service must reach:
   - `{wwwroot}/mod/assign/feedback/aicorrection/file.php` (signed PDF download)
   - `{wwwroot}/mod/assign/feedback/aicorrection/webhook.php` (HMAC-signed grading callback)
   - `{wwwroot}/mod/assign/feedback/aicorrection/simulation_file.php` and `simulation_webhook.php` (simulation flow)

---

## Installation

The plugin directory **must** be named `aicorrection` inside `mod/assign/feedback/` (under `public/` in Moodle 5.x):

```bash
git clone https://github.com/VisEd-Corp/moodle-vised_assignfeedback_aicorrection.git \
  /var/www/html/public/mod/assign/feedback/aicorrection
php admin/cli/upgrade.php --non-interactive
php admin/cli/purge_caches.php
```

Alternatively, install the release ZIP package via *Site administration → Plugins → Install plugins* as plugin type **Assignment feedback plugin (`assignfeedback`)**.

---

## Configuration & Reviewer Evaluation

Configure site defaults at *Site administration → Plugins → Assignment feedback → VisEd AI Correction* or via the **Service settings** tab:

| Setting | Description |
|---|---|
| `serviceurl` | Base URL of the `ai-correction` service without trailing slash |
| `serviceusername` | Service account username (or Moodle Marketplace reviewer username) |
| `servicepassword` | Password used to obtain a bearer JWT from `/auth/token` |
| `webhooksecret` | Byte-identical HMAC-SHA256 shared secret for webhook verification |
| `webhooktolerance` | Replay protection window in seconds (default `300`) |

### Evaluation Sandbox (Reviewers)

Moodle Marketplace reviewers receive an isolated secondary client account on `ai-correction` provisioned via `scripts/manage_clients.py` with its own isolated `webhook_secret`, optional dedicated Gemini API key, and a default evaluation quota (10 corrections).

### Per-Assignment Settings

- **Submission types:** File submissions, accepted type `.pdf`, max 1 file, max size 10 MB.
- **Grade:** Numeric scale (0–100 recommended).
- **Feedback types:** Enable **VisEd AI Correction** and select *Supervised* (teacher review before publication) or *Autocorrected* (automatic gradebook publication).

---

## External Service, Privacy & GDPR Compliance

This plugin implements Moodle's Privacy API (`\assignfeedback_aicorrection\privacy\provider`) for data discovery, export, and deletion across all plugin tables and files:

- `assignfeedback_aicorrection` (stored AI grades, feedback HTML, item breakdowns, and teacher review metadata)
- `assignfeedback_aicsim` and `core_files` area `simulation` (teacher simulation runs and sample PDFs)
- `assignfeedback_ailog` (sanitised operational audit events; secrets, tokens, cookies, and file URLs are redacted before storage)
- **External transmission (`aicorrectionservice`):** Discloses transmission of `fileurl`, `studentname`, `studentid`, and `studentemail` to the configured `ai-correction` service, which anonymises PII prior to LLM inference.

Students are always shown an explicit disclosure indicating that the assessment was generated by artificial intelligence (and whether a teacher reviewed it).

---

## Database Schema Note (XMLDB 28-Character Limit)

Moodle enforces a strict 28-character table-name limit in XMLDB (`assignfeedback_aicorrection` itself uses 27 characters). Companion plugin tables therefore use standard shortened prefixes within that limit:

- `assignfeedback_aicorrection` — primary grade/feedback storage
- `assignfeedback_aicsim` — isolated teacher simulation runs
- `assignfeedback_ailog` — sanitised operational audit timeline

---

## Automated Tests

```bash
php admin/tool/phpunit/cli/init.php
vendor/bin/phpunit --testsuite assignfeedback_aicorrection_testsuite
```

---

## Source Code, Bug Tracker & Support

- **Source repository:** https://github.com/VisEd-Corp/moodle-vised_assignfeedback_aicorrection
- **Bug tracker:** https://github.com/VisEd-Corp/moodle-vised_assignfeedback_aicorrection/issues

## License

GNU General Public License v3 or later ([LICENSE](LICENSE)).
