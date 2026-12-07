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
 * Upgrade steps for assignfeedback_aicorrection.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

/**
 * Apply upgrade steps.
 *
 * No steps yet — the plugin has not had a released schema change. Each future
 * change gets its own block guarded by the version it was introduced in.
 *
 * @param int $oldversion the currently installed version
 * @return bool
 */
function xmldb_assignfeedback_aicorrection_upgrade($oldversion) {
    global $DB;

    $dbman = $DB->get_manager();

    if ($oldversion < 2026082001) {
        // Counts redelivery requests so a job the service can never deliver is
        // dropped instead of being asked for on every cron run, forever.
        $table = new xmldb_table('assignfeedback_aicorrection');
        $field = new xmldb_field(
            'reconcileattempts',
            XMLDB_TYPE_INTEGER,
            '4',
            null,
            XMLDB_NOTNULL,
            null,
            '0',
            'schemaversion'
        );

        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        upgrade_plugin_savepoint(true, 2026082001, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026091400) {
        $table = new xmldb_table('assignfeedback_aicorrection');
        $fields = [
            new xmldb_field('promptmode', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'standard', 'itemscores'),
            new xmldb_field('configsnapshot', XMLDB_TYPE_TEXT, null, null, null, null, null, 'promptmode'),
            new xmldb_field('confighash', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'configsnapshot'),
            new xmldb_field('reviewedby', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'reconcileattempts'),
            new xmldb_field('reviewedat', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'reviewedby'),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }

        $key = new xmldb_key('reviewedby', XMLDB_KEY_FOREIGN, ['reviewedby'], 'user', ['id']);
        $dbman->add_key($table, $key);
        upgrade_plugin_savepoint(true, 2026091400, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026091600) {
        // Refreshes the event observer cache for submission removal handling.
        upgrade_plugin_savepoint(true, 2026091600, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026091702) {
        // Reviews published before submission locking was introduced need the
        // same closed state as new reviews. Only lock a reviewed correction
        // that still belongs to the latest submitted attempt. A retry already
        // has a newer attempt and must remain open.
        $sql = "SELECT c.id AS correctionid, g.assignment, g.userid
                  FROM {assignfeedback_aicorrection} c
                  JOIN {assign_grades} g ON g.id = c.grade
                  JOIN {assign_submission} s
                    ON s.assignment = g.assignment
                   AND s.userid = g.userid
                   AND s.attemptnumber = g.attemptnumber
                 WHERE c.status = :published
                   AND c.reviewedat IS NOT NULL
                   AND c.reviewedat > 0
                   AND s.status = :submitted
                   AND NOT EXISTS (
                       SELECT 1
                         FROM {assign_submission} newer
                        WHERE newer.assignment = g.assignment
                          AND newer.userid = g.userid
                          AND newer.attemptnumber > g.attemptnumber
                   )";
        $reviewedsubmissions = $DB->get_records_sql($sql, [
            'published' => 'published', 'submitted' => ASSIGN_SUBMISSION_STATUS_SUBMITTED,
        ]);
        foreach ($reviewedsubmissions as $reviewedsubmission) {
            $conditions = [
                'assignment' => (int) $reviewedsubmission->assignment, 'userid' => (int) $reviewedsubmission->userid,
            ];
            $flags = $DB->get_record('assign_user_flags', $conditions);
            if ($flags) {
                if (empty($flags->locked)) {
                    $flags->locked = 1;
                    $DB->update_record('assign_user_flags', $flags);
                }
                continue;
            }

            $DB->insert_record('assign_user_flags', (object) [
                'assignment' => $conditions['assignment'], 'userid' => $conditions['userid'], 'locked' => 1, 'extensionduedate' => 0, 'workflowstate' => '', 'mailed' => 2,
            ]);
        }

        upgrade_plugin_savepoint(true, 2026091702, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026092500) {
        $table = new xmldb_table('assignfeedback_aicsim');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('assignment', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('jobid', XMLDB_TYPE_CHAR, '64');
            $table->add_field('status', XMLDB_TYPE_CHAR, '32', null, XMLDB_NOTNULL, null, 'queued');
            $table->add_field('grade100', XMLDB_TYPE_NUMBER, '6, 2');
            $table->add_field('feedbackhtml', XMLDB_TYPE_TEXT);
            $table->add_field('itemscores', XMLDB_TYPE_TEXT);
            $table->add_field('configsnapshot', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('confighash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
            $table->add_field('serviceconfighash', XMLDB_TYPE_CHAR, '64');
            $table->add_field('runtimefingerprint', XMLDB_TYPE_CHAR, '64');
            $table->add_field('approvalhash', XMLDB_TYPE_CHAR, '64');
            $table->add_field('errormessage', XMLDB_TYPE_TEXT);
            $table->add_field('processingtime', XMLDB_TYPE_NUMBER, '10, 2');
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('assignment', XMLDB_KEY_FOREIGN, ['assignment'], 'assign', ['id']);
            $table->add_key('userid', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('jobid', XMLDB_INDEX_NOTUNIQUE, ['jobid']);
            $table->add_index('assignment-time', XMLDB_INDEX_NOTUNIQUE, ['assignment', 'timecreated']);
            $dbman->create_table($table);
        }

        // Refreshes scheduled tasks so the native queue worker is registered.
        upgrade_plugin_savepoint(true, 2026092500, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026092501) {
        $table = new xmldb_table('assignfeedback_ailog');
        if (!$dbman->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('assignment', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('actorid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('gradeid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('submissionid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('simulationid', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('attemptnumber', XMLDB_TYPE_INTEGER, '10');
            $table->add_field('jobid', XMLDB_TYPE_CHAR, '64');
            $table->add_field('level', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL, null, 'info');
            $table->add_field('eventtype', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
            $table->add_field('message', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('detailsjson', XMLDB_TYPE_TEXT);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('assignment', XMLDB_KEY_FOREIGN, ['assignment'], 'assign', ['id']);
            $table->add_index('assignment-time', XMLDB_INDEX_NOTUNIQUE, ['assignment', 'timecreated']);
            $table->add_index('jobid', XMLDB_INDEX_NOTUNIQUE, ['jobid']);
            $table->add_index('submissionid', XMLDB_INDEX_NOTUNIQUE, ['submissionid']);
            $table->add_index('level-time', XMLDB_INDEX_NOTUNIQUE, ['level', 'timecreated']);
            $dbman->create_table($table);
        }

        // Also refreshes scheduled-task definitions for log retention.
        upgrade_plugin_savepoint(true, 2026092501, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026092502) {
        $table = new xmldb_table('assignfeedback_aicsim');
        if ($dbman->table_exists($table)) {
            $gradefield = new xmldb_field('grade100', XMLDB_TYPE_NUMBER, '6, 2');
            if ($dbman->field_exists($table, $gradefield)) {
                $dbman->change_field_precision($table, $gradefield);
            }

            $timefield = new xmldb_field('processingtime', XMLDB_TYPE_NUMBER, '10, 2');
            if ($dbman->field_exists($table, $timefield)) {
                $dbman->change_field_precision($table, $timefield);
            }
        }

        upgrade_plugin_savepoint(true, 2026092502, 'assignfeedback', 'aicorrection');
    }

    if ($oldversion < 2026120702) {
        $simold = new xmldb_table('assignfeedback_aicsim');
        $simnew = new xmldb_table('assignfeedback_aicorrection_sim');
        if ($dbman->table_exists($simold) && !$dbman->table_exists($simnew)) {
            $dbman->rename_table($simold, 'assignfeedback_aicorrection_sim');
        }

        $logold = new xmldb_table('assignfeedback_ailog');
        $lognew = new xmldb_table('assignfeedback_aicorrection_log');
        if ($dbman->table_exists($logold) && !$dbman->table_exists($lognew)) {
            $dbman->rename_table($logold, 'assignfeedback_aicorrection_log');
        }

        upgrade_plugin_savepoint(true, 2026120702, 'assignfeedback', 'aicorrection');
    }

    return true;
}
