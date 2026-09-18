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
            if (!action || action.dataset.aiReviewInitialised) {
                return;
            }
            action.dataset.aiReviewInitialised = '1';
            action.addEventListener('change', () => applyLabel(labels));

            document.querySelectorAll('[data-ai-review-action]').forEach(button => {
                button.addEventListener('click', () => {
                    action.value = button.dataset.aiReviewAction;
                    action.dispatchEvent(new Event('change', {bubbles: true}));
                    const save = document.querySelector(SAVE);
                    if (save) {
                        button.disabled = true;
                        save.click();
                    }
                });
            });

            applyLabel(labels);
        },
    };
});
