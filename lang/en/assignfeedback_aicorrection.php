<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * English strings for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['pluginname'] = 'AI correction';

// Assignment-level settings.
$string['enabled'] = 'AI correction';
$string['enabled_help'] = 'If enabled, submissions to this assignment are sent to the AI correction service for grading and written feedback. Only written document submissions (Paper) are supported — objective tests are not.';
$string['default'] = 'Enabled by default';
$string['default_help'] = 'If set, this feedback method will be enabled by default for all new assignments.';

$string['mode'] = 'Publication mode';
$string['mode_help'] = 'Autocorrected publishes the AI score and feedback without human review. Supervised holds the result for a teacher to review, and optionally edit, before it is published to the student.';
$string['mode_autocorrected'] = 'Autocorrected — publish automatically';
$string['mode_supervised'] = 'Supervised — hold for teacher review';

// Service configuration.
$string['serviceurl'] = 'Service URL';
$string['serviceurl_desc'] = 'Base URL of the ai-correction service, without a trailing slash. Use the container hostname when both run on the same Docker network, for example http://ai_correction_api:8000.';
$string['serviceusername'] = 'Service username';
$string['serviceusername_desc'] = 'Username used to obtain a JWT from the service.';
$string['servicepassword'] = 'Service password';
$string['servicepassword_desc'] = 'Password used to obtain a JWT from the service.';
$string['webhooksecret'] = 'Webhook secret';
$string['webhooksecret_desc'] = 'Shared secret used to verify the HMAC signature of incoming webhooks. Must match WEBHOOK_SECRET on the service.';
$string['webhooktolerance'] = 'Signature tolerance (seconds)';
$string['webhooktolerance_desc'] = 'Webhooks whose timestamp is older than this are rejected as replays. Must match WEBHOOK_SIGNATURE_TOLERANCE_SECONDS on the service.';

// Status shown to teachers and students.
$string['status'] = 'Status';
$string['status_pending'] = 'Awaiting submission';
$string['status_queued'] = 'Queued for correction';
$string['status_awaitingcorrection'] = 'Awaiting correction';
$string['status_completed'] = 'Corrected';
$string['status_published'] = 'Grade published';
$string['status_failed'] = 'Correction failed';

// Result display.
$string['score'] = 'AI score';
$string['scoreof'] = '{$a->score} / 100';
$string['countingscore'] = 'Counting toward the grade: {$a->score} / 100 — the best score across all attempts by this student, not this attempt.';
$string['feedback'] = 'AI feedback';
$string['itembreakdown'] = 'Item breakdown';
$string['correctedon'] = 'Corrected on {$a}';
$string['aidisclosure'] = 'This assessment was produced automatically by artificial intelligence.';
$string['aidisclosuresupervised'] = 'This assessment was produced automatically by artificial intelligence and reviewed by a teacher.';
$string['nofeedbackyet'] = 'No AI correction available yet.';

// Errors.
$string['error_nosubmission'] = 'No file submission found for this attempt.';
$string['error_notpdf'] = 'The AI correction service only accepts PDF submissions.';
$string['error_servicefailed'] = 'The AI correction service returned an error: {$a}';
$string['error_signature'] = 'Webhook signature verification failed.';
$string['error_missingconfig'] = 'AI correction is not configured. Set the service URL and credentials in the plugin settings.';

// Privacy.
$string['privacy:metadata:assignfeedback_aicorrection'] = 'Stores the AI correction result for a grade.';
$string['privacy:metadata:assignfeedback_aicorrection:grade'] = 'The grade the correction belongs to.';
$string['privacy:metadata:assignfeedback_aicorrection:grade100'] = 'The score returned by the service, from 0 to 100.';
$string['privacy:metadata:assignfeedback_aicorrection:feedbackhtml'] = 'The written feedback returned by the service.';
$string['privacy:metadata:assignfeedback_aicorrection:itemscores'] = 'The per-item score breakdown returned by the service.';
$string['privacy:metadata:assignfeedback_aicorrection:timecreated'] = 'When the correction was requested.';
$string['privacy:metadata:assignfeedback_aicorrection:timemodified'] = 'When the correction was last updated.';

$string['privacy:metadata:aicorrectionservice'] = 'Submission data is sent to the AI correction service so it can be graded.';
$string['privacy:metadata:aicorrectionservice:fileurl'] = 'A time-limited URL from which the service downloads the submitted document.';
$string['privacy:metadata:aicorrectionservice:studentname'] = 'The student name, which the service anonymises before sending the document to the language model.';
$string['privacy:metadata:aicorrectionservice:studentid'] = 'The student identifier in this site.';
$string['privacy:metadata:aicorrectionservice:studentemail'] = 'The student email address, when available.';

// Reconciliation.
$string['task_reconcile'] = 'Recover corrections whose result never arrived';
$string['reconcilegrace'] = 'Grace period';
$string['reconcilegrace_desc'] = 'How long to leave a correction alone before asking the service to send its result again. Shorter than the time a correction normally takes and the task will chase results that are simply still on their way.';
$string['reconcilemaxattempts'] = 'Maximum redelivery requests';
$string['reconcilemaxattempts_desc'] = 'How many times one correction may be asked for again before it is marked as failed. Reaching this limit usually means the service cannot reach this site at all.';
$string['reconcilemaxage'] = 'Give up after';
$string['reconcilemaxage_desc'] = 'How long a correction may stay unfinished on the service before it is marked as failed. This covers a job the service never completed, where there is no result to ask for.';
$string['error_reconcileexhausted'] = 'The result never arrived after {$a->attempts} requests to send it again. Check that the correction service can reach this site.';
$string['error_reconcilestale'] = 'The correction service still reported this as unfinished after {$a->hours} hours.';
