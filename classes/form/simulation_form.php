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
 * Simulation upload form.
 *
 * @package   assignfeedback_aicorrection
 * @copyright 2026 VisEd
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace assignfeedback_aicorrection\form;

defined('MOODLE_INTERNAL') || die();

/**
 * Uploads one non-student PDF for a teacher-only simulation.
 */
final class simulation_form extends \moodleform {
    /**
     * Define simulation upload form elements.
     *
     * @return void
     */
    protected function definition(): void {
        $mform = $this->_form;
        $mform->addElement('hidden', 'id', (int) $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement(
            'filepicker',
            'samplepdf',
            get_string('simulationfile', 'assignfeedback_aicorrection'),
            null,
            [
                'accepted_types' => ['.pdf'],
                'maxbytes' => \assignfeedback_aicorrection\helper::MAX_PDF_BYTES,
                'maxfiles' => 1,
                'subdirs' => 0,
            ]
        );
        $mform->addRule('samplepdf', get_string('required'), 'required', null, 'client');
        $mform->addHelpButton('samplepdf', 'simulationfile', 'assignfeedback_aicorrection');
        $this->add_action_buttons(true, get_string('runsimulation', 'assignfeedback_aicorrection'));
    }
}
