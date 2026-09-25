// This file is part of Moodle - http://moodle.org/.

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
