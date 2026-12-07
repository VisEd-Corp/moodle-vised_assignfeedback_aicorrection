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

$string['pluginname'] = 'VisEd AI Correction';

// Assignment-level settings.
$string['enabled'] = 'VisEd AI Correction';
$string['enabled_help'] = 'If enabled, submissions to this assignment are sent to the AI correction service for grading and written feedback. Only written document submissions (Paper) are supported — objective tests are not.';
$string['default'] = 'Enabled by default';
$string['default_help'] = 'If set, this feedback method will be enabled by default for all new assignments.';
$string['submissionrequirements'] = 'Submission requirements';
$string['submissionrequirements_desc'] = 'AI correction processes one PDF file of up to 10 MB. The site, course and assignment upload limits must also allow 10 MB.';

$string['mode'] = 'Publication mode';
$string['mode_help'] = 'Autocorrected publishes the AI score and feedback without human review. Supervised holds the result for a teacher to review, and optionally edit, before it is published to the student.';
$string['mode_autocorrected'] = 'Autocorrected — publish automatically';
$string['mode_supervised'] = 'Supervised — hold for teacher review';

// Prompt configuration.
$string['promptmode'] = 'Correction prompt';
$string['promptmode_help'] = 'Standard correction uses the institutional paper structure. Custom correction replaces that pedagogical layer with the objective, instructions and weighted rubric defined here. Security, language and output rules remain controlled by the service.';
$string['promptmode_standard'] = 'Standard correction';
$string['promptmode_custom'] = 'Custom correction';
$string['defaultpublicationmode'] = 'Default publication mode';
$string['defaultpublicationmode_desc'] = 'Initial publication mode for new assignments. Supervised is recommended so a teacher reviews the result before students see it.';
$string['defaultpromptmode'] = 'Default correction prompt';
$string['defaultpromptmode_desc'] = 'Initial prompt mode for new assignments.';
$string['defaultinstitution'] = 'Default institution name';
$string['defaultinstitution_desc'] = 'Institution named in standard-mode feedback. It can be overridden on each assignment.';
$string['institution'] = 'Institution name';
$string['additionalinstructions'] = 'Additional instructions';
$string['additionalinstructions_help'] = 'Complements the standard institutional rules. It cannot replace security rules, the score scale, output format or language rules.';
$string['standardpoints'] = 'Standard section points';
$string['standardpoints_help'] = 'Points assigned to each canonical paper section. Zero-point sections are evaluated qualitatively. The total must be exactly 100.';
$string['section_title'] = 'Title';
$string['section_abstract'] = 'Abstract';
$string['section_introduction'] = 'Introduction';
$string['section_development'] = 'Development and analysis';
$string['section_conclusion'] = 'Conclusion';
$string['section_references'] = 'References';
$string['projecttype'] = 'Project type';
$string['evaluationobjective'] = 'Evaluation objective';
$string['correctioninstructions'] = 'Correction instructions';
$string['rubric'] = 'Weighted rubric';
$string['rubric_help'] = 'Add between 1 and {$a} criteria. Their weights must total exactly 100%. The displayed order is also the order sent to the corrector.';
$string['rubric_jsrequired'] = 'JavaScript is required to edit the structured rubric.';
$string['loadstandardbaseline'] = 'Import standard baseline';
$string['addcriterion'] = 'Add criterion';
$string['criterion'] = 'Criterion';
$string['criterionid'] = 'Identifier';
$string['criterionname'] = 'Name';
$string['criteriondescription'] = 'Description';
$string['criterionweight'] = 'Weight (%)';
$string['removecriterion'] = 'Remove criterion';
$string['moveup'] = 'Move criterion up';
$string['movedown'] = 'Move criterion down';
$string['weighttotal'] = 'Total: {$a}%';
$string['confirmbaseline'] = 'Importing the baseline replaces the current custom fields and rubric. Continue?';
$string['configsnapshot'] = 'Configuration snapshot';
$string['lastupdated'] = 'Last updated';

// Teacher review actions.
$string['publishreviewed'] = 'Publish this reviewed AI correction';
$string['publishreviewed_desc'] = 'Saves the grade, makes the AI feedback visible to the student and records who reviewed it. To use a different grade, clear the option above and enter the final grade manually.';
$string['publishreviewedbutton'] = 'Publish grade and close assessment';
$string['publishretrybutton'] = 'Save feedback and allow another attempt';
$string['retryworkflow'] = 'Enable the retry workflow';
$string['retryworkflow_desc'] = 'Configures this assignment for unlimited attempts granted manually. This lets a teacher save feedback and open a new attempt without closing the activity for the student.';
$string['useaiscore'] = 'Copy the AI score into Moodle’s grade field';
$string['requestrecorrection'] = 'Request a new AI correction';
$string['requestrecorrection_desc'] = 'Queues this submitted attempt again using the assignment’s current prompt configuration. Use after changing the rubric or instructions.';
$string['requestrecorrectionbutton'] = 'Resubmit this attempt for AI correction';
$string['confirmrecorrection'] = 'Discard the current AI result and request a new correction using the saved prompt configuration?';
$string['resubmissionbutton'] = 'Submit a new attempt';
$string['resubmissionbutton_desc'] = 'Opens Moodle’s submission form for the next attempt. The previous feedback remains available.';

// Teacher-only prompt simulation.
$string['simulatecorrection'] = 'Simulate correction';
$string['simulatecorrection_desc'] = 'Save the assignment first, then use a sample PDF to verify the saved prompt and correction parameters without creating or changing a student grade.';
$string['opensimulator'] = 'Open correction simulator';
$string['simulationnotice'] = 'Simulations use a teacher-provided sample PDF and the assignment’s currently saved configuration. They never create an attempt, grade, feedback record or course-completion change for a student.';
$string['simulationfile'] = 'Sample PDF';
$string['simulationfile_help'] = 'A PDF of up to 10 MB used only for this simulation. Do not use a real student submission or personal data.';
$string['runsimulation'] = 'Run simulation';
$string['newsimulation'] = 'Run another simulation';
$string['savedconfiguration'] = 'Saved configuration that will be tested';
$string['simulationresult'] = 'Simulation result';
$string['simulationpending'] = 'The sample is being corrected. This page refreshes automatically.';
$string['simulationdetails'] = 'Configuration and runtime details';
$string['processingtime'] = 'Processing time';
$string['simulationstatus_queued'] = 'Simulation queued';
$string['simulationstatus_awaitingcorrection'] = 'Simulation in progress';
$string['simulationstatus_completed'] = 'Simulation completed';
$string['simulationstatus_failed'] = 'Simulation failed';
$string['activitytab_configuration'] = 'Assignment configuration';
$string['activitytab_simulation'] = 'Simulate correction';
$string['activitytab_logs'] = 'Logs';
$string['activitytab_queue'] = 'VisEd AI Correction queue status';
$string['activitytab_servicesettings'] = 'Service settings';
$string['queuestatusheading'] = 'VisEd AI Correction queue status';
$string['openqueuemonitor'] = 'Open VisEd AI Correction queue status';
$string['openqueuemonitor_desc'] = 'Monitor live correction status, progress bars, scores, and run batch actions (Send to AI, Publish grades, Reset).';
$string['openqueuemonitor_settings_desc'] = 'Access the VisEd AI Correction queue status tab to inspect and manage corrections across all assignments.';
$string['allassignments'] = 'All AI-enabled assignments';
$string['allmyassignments'] = 'All assignments in my courses';
$string['selectcourseassignment'] = 'Course / assignment';
$string['noaccessibleassignments'] = 'No assignments found in courses where you have grading permission.';
$string['missingassignment'] = 'The requested assignment no longer exists or is not accessible. Showing available assignments instead.';
$string['noqueueitems'] = 'No student submissions have been made yet.';
$string['nologitems'] = 'No operational log entries found for the selected filters yet.';
$string['configindividualnotice'] = 'Individual settings for this assignment. Global defaults for new assignments are managed in Service settings.';
$string['otherassignmentsnoai'] = 'Other assignments (AI disabled)';
$string['autorefreshactive'] = 'Live updates active';
$string['queuecol_assignment'] = 'Assignment';
$string['queuesendtoai'] = 'Send to AI';
$string['queuepublishgrades'] = 'Publish grades';
$string['queuereset'] = 'Reset';
$string['queueview'] = 'View';
$string['queuependingcorrections'] = 'Pending corrections';
$string['queuependingpublications'] = 'Pending publications';
$string['queuecol_idstudent'] = 'Student ID';
$string['queuecol_student'] = 'Student';
$string['queuecol_try'] = 'Try';
$string['queuecol_submissiontime'] = 'Submission time';
$string['queuecol_status'] = 'Status';
$string['queuecol_progress'] = 'Progress';
$string['queuecol_score'] = 'Score';
$string['queuecol_actions'] = 'Actions';
$string['queuestatus_processing'] = 'Processing';
$string['queuestatus_pendingcorrection'] = 'Pending correction';
$string['queuestatus_pendingpublication'] = 'Pending publication';
$string['queuestatus_published'] = 'Published';
$string['queuestatus_failed'] = 'Failed';
$string['queuesenttoai_notice'] = '{$a} submission(s) queued and sent to the AI correction service.';
$string['queuepublished_notice'] = '{$a} AI grade(s) published to the gradebook.';
$string['queuereset_notice'] = '{$a} correction(s) reset and re-queued for AI processing.';
$string['queueshowinginitial'] = 'Showing 0-0 of 0 items';
$string['queueshowingtemplate'] = 'Showing __FROM__-__TO__ of __TOTAL__ items';
$string['queuedetailsheading'] = 'VisEd AI Correction details';
$string['queueselectatleastone'] = 'Select at least one student submission first.';
$string['queueserviceerrorprefix'] = 'Service error: ';
$string['queuenodetailedfeedback'] = 'No detailed feedback text stored for this attempt.';
$string['queuepublishgradevalue'] = 'Publish grade';
$string['queueresetandresend'] = 'Reset and resend to AI';
$string['queueopengrader'] = 'Open in Moodle grader';
$string['queuemodaltriescore'] = 'Try #__TRY__ (Score: __SCORE__/100)';
$string['jobid'] = 'Job ID';
$string['serviceconfighash'] = 'Service configuration hash';
$string['runtimefingerprint'] = 'Runtime fingerprint';
$string['approvalhash'] = 'Approval hash';
$string['servicesection_connection'] = 'AI correction service connection and webhook';
$string['servicepassword_configured'] = '•••••••• (configured)';
$string['logsettings_reconciliation'] = 'Operational log retention and reconciliation';
$string['seconds_short'] = '(s)';
$string['rubricjsonlabel'] = 'Weighted rubric (JSON)';
$string['csvcol_time'] = 'Time';
$string['csvcol_event'] = 'Event';
$string['openlogs'] = 'View AI correction logs';
$string['openlogs_desc'] = 'Open the operational timeline for this assignment, including queue, worker, webhook, review and simulation events.';
$string['logsheading'] = 'VisEd AI Correction Logs';
$string['logsintro'] = 'Operational events for this assignment. Credentials, file URLs, tokens and webhook secrets are never stored here.';
$string['loglevel'] = 'Level';
$string['loglevel_info'] = 'Information';
$string['loglevel_warning'] = 'Warning';
$string['loglevel_error'] = 'Error';
$string['logoperation'] = 'Operation';
$string['logstudent'] = 'Student';
$string['logattempt'] = 'Attempt';
$string['logmessage'] = 'Message';
$string['logperiod'] = 'Period';
$string['logperiod_all'] = 'All retained logs';
$string['logerrorsonly'] = 'Errors only';
$string['recentsimulations'] = 'Simulations in the last 24 hours';
$string['logdetails'] = 'Log details';
$string['viewdetails'] = 'View details';
$string['exportjson'] = 'Export JSON';
$string['exportcsv'] = 'Export CSV';
$string['logtaskheartbeat'] = 'Last native worker run: {$a->worker}. Last recovery task run: {$a->reconcile}.';
$string['logdetailids'] = 'Submission ID: {$a->submission}. Job ID: {$a->job}.';
$string['logsettings'] = 'Operational log retention';
$string['logsettings_desc'] = 'Controls how long the plugin keeps its sanitised assignment-level diagnostic timeline.';
$string['logretentiondays'] = 'General log retention (days)';
$string['logretentiondays_desc'] = 'Information and warning events older than this are removed by the daily cleanup task.';
$string['errorlogretentiondays'] = 'Error log retention (days)';
$string['errorlogretentiondays_desc'] = 'Error events are kept for this many days so delayed support requests can still be investigated.';
$string['logevent_submission_queued'] = 'Submission queued';
$string['logevent_submission_invalidated'] = 'Submission invalidated';
$string['logevent_worker_started'] = 'Worker started correction';
$string['logevent_service_accepted'] = 'Correction accepted by service';
$string['logevent_service_failed'] = 'Correction service error';
$string['logevent_webhook_completed'] = 'Correction result received';
$string['logevent_autocorrection_published'] = 'AI grade published automatically';
$string['logevent_webhook_failed'] = 'Correction failed';
$string['logevent_retry_scheduled'] = 'Automatic retry scheduled';
$string['logevent_review_published'] = 'Review published and assessment closed';
$string['logevent_retry_allowed'] = 'Feedback published and new attempt allowed';
$string['logevent_recorrection_requested'] = 'Teacher requested a new AI correction';
$string['logevent_simulation_requested'] = 'Simulation requested';
$string['logevent_simulation_completed'] = 'Simulation completed';
$string['logevent_simulation_failed'] = 'Simulation failed';
$string['logevent_redelivery_requested'] = 'Webhook redelivery requested';
$string['logevent_recovery_failed'] = 'Recovery stopped';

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
$string['status_awaitingreview'] = 'Awaiting teacher review';
$string['status_invalidated'] = 'Previous correction invalidated after submission removal';

// Result display.
$string['score'] = 'AI score';
$string['scoreof'] = '{$a->score} / 100';
$string['countingscore'] = 'Counting toward the grade: {$a->score} / 100 — the best score across all attempts by this student, not this attempt.';
$string['feedback'] = 'AI feedback';
$string['itembreakdown'] = 'Item breakdown';
$string['itemscore'] = 'Score';
$string['itemmaximum'] = 'Maximum';
$string['itemfeedback'] = 'Feedback';
$string['correctedon'] = 'Corrected on {$a}';
$string['aidisclosure'] = 'This assessment was produced automatically by artificial intelligence.';
$string['aidisclosuresupervised'] = 'This assessment was produced automatically by artificial intelligence and reviewed by a teacher.';
$string['nofeedbackyet'] = 'No AI correction available yet.';
$string['awaitingreviewstudent'] = 'The AI correction is ready and is awaiting teacher review. The score and detailed feedback will appear here after publication.';
$string['pendingmessage'] = 'The submission was saved and is awaiting AI correction. Please wait and keep this page open to follow its progress; processing continues if you leave.';
$string['reviewreadymessage'] = 'Correction complete. Review the result, then choose whether to close the assessment or publish feedback and allow another attempt.';
$string['transientretryqueued'] = 'The AI service was temporarily unavailable. Automatic retry {$a->attempt} of {$a->max} has been scheduled.';

// Assignment configuration validation.
$string['error_additionalinstructionslong'] = 'Additional instructions must be at most 20,000 characters.';
$string['error_institutionrequired'] = 'The institution name is required in standard mode.';
$string['error_standardpointstotal'] = 'Standard section points must total exactly 100; the current total is {$a}.';
$string['error_projecttyperequired'] = 'Project type is required in custom mode.';
$string['error_projecttypelong'] = 'Project type must be at most 100 characters.';
$string['error_objectiverequired'] = 'Evaluation objective is required in custom mode.';
$string['error_objectivelong'] = 'Evaluation objective must be at most 5,000 characters.';
$string['error_correctioninstructionslong'] = 'Correction instructions must be at most 20,000 characters.';
$string['error_rubricrequired'] = 'Custom mode requires at least one rubric criterion.';
$string['error_rubrictoomany'] = 'The rubric may contain at most {$a} criteria.';
$string['error_criterionid'] = 'Criterion {$a} needs a unique lowercase identifier using only letters, numbers, hyphens and underscores.';
$string['error_criterionduplicate'] = 'The rubric identifier “{$a}” is repeated.';
$string['error_criterionname'] = 'Criterion {$a} needs a name of at most 150 characters.';
$string['error_criteriondescription'] = 'Criterion {$a} needs a description of at most 2,000 characters.';
$string['error_criterionweight'] = 'Criterion {$a} needs a weight greater than zero and no greater than 100%.';
$string['error_rubricweighttotal'] = 'Rubric weights must total exactly 100%; the current total is {$a}%.';
$string['error_rubrictoolarge'] = 'The rubric is too large. Shorten its criterion descriptions.';

// Errors.
$string['error_nosubmission'] = 'No file submission found for this attempt.';
$string['error_notpdf'] = 'The AI correction service only accepts PDF submissions.';
$string['error_filetoolarge'] = 'The submitted PDF exceeds the AI correction limit of {$a}.';
$string['error_servicefailed'] = 'The AI correction service returned an error: {$a}';
$string['error_signature'] = 'Webhook signature verification failed.';
$string['error_missingconfig'] = 'AI correction is not configured. Set the service URL and credentials in the plugin settings.';
$string['error_invalidsimulationconfig'] = 'The saved prompt configuration cannot be simulated: {$a}';
$string['error_simulationpdfrequired'] = 'Select one PDF file for the simulation.';

// Privacy.
$string['privacy:metadata:assignfeedback_aicorrection'] = 'Stores the AI correction result for a grade.';
$string['privacy:metadata:assignfeedback_aicorrection:grade'] = 'The grade the correction belongs to.';
$string['privacy:metadata:assignfeedback_aicorrection:grade100'] = 'The score returned by the service, from 0 to 100.';
$string['privacy:metadata:assignfeedback_aicorrection:feedbackhtml'] = 'The written feedback returned by the service.';
$string['privacy:metadata:assignfeedback_aicorrection:itemscores'] = 'The per-item score breakdown returned by the service.';
$string['privacy:metadata:assignfeedback_aicorrection:reviewedby'] = 'The teacher who published a supervised AI correction.';
$string['privacy:metadata:assignfeedback_aicorrection:reviewedat'] = 'When a supervised AI correction was published.';
$string['privacy:metadata:assignfeedback_aicorrection:timecreated'] = 'When the correction was requested.';
$string['privacy:metadata:assignfeedback_aicorrection:timemodified'] = 'When the correction was last updated.';
$string['privacy:metadata:assignfeedback_aicorrection_sim'] = 'Stores teacher-requested correction simulations that are separate from student grades.';
$string['privacy:metadata:assignfeedback_aicorrection_sim:userid'] = 'The teacher who requested the simulation.';
$string['privacy:metadata:assignfeedback_aicorrection_sim:feedbackhtml'] = 'The simulated written feedback returned by the service.';
$string['privacy:metadata:assignfeedback_aicorrection_sim:itemscores'] = 'The simulated criterion breakdown returned by the service.';
$string['privacy:metadata:assignfeedback_aicorrection_sim:timecreated'] = 'When the simulation was requested.';
$string['privacy:metadata:assignfeedback_aicorrection_sim:timemodified'] = 'When the simulation was last updated.';
$string['privacy:metadata:assignfeedback_aicorrection_sim:samplefile'] = 'Stores the teacher-provided sample PDF used by a simulation.';
$string['privacy:metadata:assignfeedback_aicorrection_log'] = 'Stores a sanitised operational timeline used to diagnose AI correction workflows.';
$string['privacy:metadata:assignfeedback_aicorrection_log:userid'] = 'The student affected by an operational event, when applicable.';
$string['privacy:metadata:assignfeedback_aicorrection_log:actorid'] = 'The user who initiated an operational event, when applicable.';
$string['privacy:metadata:assignfeedback_aicorrection_log:message'] = 'A human-readable summary of the operational event.';
$string['privacy:metadata:assignfeedback_aicorrection_log:detailsjson'] = 'Sanitised technical context for administrators.';
$string['privacy:metadata:assignfeedback_aicorrection_log:timecreated'] = 'When the operational event occurred.';

$string['privacy:metadata:aicorrectionservice'] = 'Submission data is sent to the AI correction service so it can be graded.';
$string['privacy:metadata:aicorrectionservice:fileurl'] = 'A time-limited URL from which the service downloads the submitted document.';
$string['privacy:metadata:aicorrectionservice:studentname'] = 'The student name, which the service anonymises before sending the document to the language model.';
$string['privacy:metadata:aicorrectionservice:studentid'] = 'The student identifier in this site.';
$string['privacy:metadata:aicorrectionservice:studentemail'] = 'The student email address, when available.';
$string['privacy:path:simulations'] = 'Simulations';
$string['privacy:path:logs'] = 'Operational logs';

// Reconciliation.
$string['task_reconcile'] = 'Recover corrections whose result never arrived';
$string['task_processqueue'] = 'Process queued AI correction submissions';
$string['task_cleanuplogs'] = 'Remove expired AI correction operational logs';
$string['reconcilegrace'] = 'Grace period';
$string['reconcilegrace_desc'] = 'How long to leave a correction alone before asking the service to send its result again. Shorter than the time a correction normally takes and the task will chase results that are simply still on their way.';
$string['reconcilemaxattempts'] = 'Maximum redelivery requests';
$string['reconcilemaxattempts_desc'] = 'How many times one correction may be asked for again before it is marked as failed. Reaching this limit usually means the service cannot reach this site at all.';
$string['reconcilemaxage'] = 'Give up after';
$string['reconcilemaxage_desc'] = 'How long a correction may stay unfinished on the service before it is marked as failed. This covers a job the service never completed, where there is no result to ask for.';
$string['error_reconcileexhausted'] = 'The result never arrived after {$a->attempts} requests to send it again. Check that the correction service can reach this site.';
$string['error_reconcilestale'] = 'The correction service still reported this as unfinished after {$a->hours} hours.';
