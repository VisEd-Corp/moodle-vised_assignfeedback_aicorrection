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
 * Clarifies supervised AI review actions in Moodle's grading drawer.
 *
 * @module     assignfeedback_aicorrection/review
 * @copyright  2026 VisEd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {
    const ACTION = '[name="assignfeedback_aicorrection_reviewaction"]';
    const RECORRECT = '[name="assignfeedback_aicorrection_recorrect"]';
    const SAVE = '[data-region="grade-actions"] [name="savechanges"]';

    const applyLabel = labels => {
        const action = document.querySelector(ACTION);
        const save = document.querySelector(SAVE);
        if (!action || !save) {
            return;
        }
        save.value = action.value === 'retry' ? labels.retryLabel : labels.publishLabel;
        save.textContent = save.value;
    };

    return {
        init: labels => {
            const action = document.querySelector(ACTION);
            const recorrect = document.querySelector(RECORRECT);
            const marker = action || recorrect;
            if (!marker || marker.dataset.aiReviewInitialised) {
                return;
            }
            marker.dataset.aiReviewInitialised = '1';
            if (action) {
                action.addEventListener('change', () => applyLabel(labels));
            }

            document.querySelectorAll('[data-ai-review-action]').forEach(button => {
                button.addEventListener('click', () => {
                    const requested = button.dataset.aiReviewAction;
                    if (requested === 'recorrect') {
                        if (!window.confirm(labels.confirmRecorrection)) {
                            return;
                        }
                        if (recorrect) {
                            recorrect.value = '1';
                        }
                        if (action) {
                            action.value = '';
                        }
                    } else if (action) {
                        action.value = requested;
                        action.dispatchEvent(new Event('change', {bubbles: true}));
                    }
                    const save = document.querySelector(SAVE);
                    if (save) {
                        if (requested === 'recorrect') {
                            save.value = labels.recorrectLabel;
                            save.textContent = labels.recorrectLabel;
                        }
                        button.disabled = true;
                        save.click();
                    }
                });
            });

            if (action) {
                applyLabel(labels);
            }
        },
    };
});
