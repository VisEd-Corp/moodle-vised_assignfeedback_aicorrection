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
 * Accessible rubric editor for assignment-level AI correction settings.
 *
 * @module     assignfeedback_aicorrection/configuration
 * @copyright  2026 VisEd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {
    const SELECTORS = {
        editor: '[data-region="rubric-editor"]',
        rows: '[data-region="rubric-rows"]',
        total: '[data-region="weight-total"]',
        errors: '[data-region="rubric-errors"]',
        hidden: '[name="assignfeedback_aicorrection_rubricjson"]',
        mode: '[name="assignfeedback_aicorrection_promptmode"]',
        projectType: '[name="assignfeedback_aicorrection_projecttype"]',
        objective: '[name="assignfeedback_aicorrection_evaluationobjective"]',
        instructions: '[name="assignfeedback_aicorrection_correctioninstructions"]',
    };

    const STANDARD_BASELINE = {
        projectType: 'academic_paper',
        objective: 'Evaluate the academic paper for clear argumentation, evidence, structure, conclusions and references.',
        instructions: 'Give specific, evidence-based feedback for every scored criterion.',
        rubric: [
            {
                id: 'introduction',
                name: 'Introduction',
                description: 'Clarity of the topic, problem, purpose and scope.',
                weight_bps: 1500,
            },
            {
                id: 'development',
                name: 'Development and analysis',
                description: 'Depth, coherence, evidence and critical analysis.',
                weight_bps: 6000,
            },
            {
                id: 'conclusion',
                name: 'Conclusion',
                description: 'Synthesis of findings and alignment with the stated objective.',
                weight_bps: 2000,
            },
            {
                id: 'references',
                name: 'References',
                description: 'Quality, consistency and appropriate use of references.',
                weight_bps: 500,
            },
        ],
    };

    const parseRubric = hidden => {
        try {
            const value = JSON.parse(hidden.value || '[]');
            return Array.isArray(value) ? value : [];
        } catch (error) {
            return [];
        }
    };

    const slugify = value => value.normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .replace(/[^a-z0-9_-]+/g, '-')
        .replace(/^-+|-+$/g, '')
        .slice(0, 50);

    const setValue = (selector, value) => {
        const field = document.querySelector(selector);
        if (field) {
            field.value = value;
            field.dispatchEvent(new Event('change', {bubbles: true}));
        }
    };

    const createInput = (type, label, value, maxLength) => {
        const wrapper = document.createElement('div');
        wrapper.className = type === 'textarea' ? 'col-12 col-lg-5' : 'col-12 col-md-4 col-lg-2';

        const labelElement = document.createElement('label');
        labelElement.className = 'form-label small fw-semibold';
        labelElement.textContent = label;

        const field = document.createElement(type === 'textarea' ? 'textarea' : 'input');
        field.className = 'form-control form-control-sm';
        field.value = value || '';
        if (type === 'textarea') {
            field.rows = 3;
        } else {
            field.type = type;
        }
        if (maxLength) {
            field.maxLength = maxLength;
        }

        labelElement.append(field);
        wrapper.append(labelElement);
        return {wrapper, field};
    };

    const init = options => {
        const editor = document.querySelector(SELECTORS.editor);
        const hidden = document.querySelector(SELECTORS.hidden);
        if (!editor || !hidden) {
            return;
        }

        const rowsRegion = editor.querySelector(SELECTORS.rows);
        const totalRegion = editor.querySelector(SELECTORS.total);
        const errorsRegion = editor.querySelector(SELECTORS.errors);
        let rubric = parseRubric(hidden);

        const sync = () => {
            hidden.value = JSON.stringify(rubric);
            hidden.dispatchEvent(new Event('change', {bubbles: true}));
            const total = rubric.reduce((sum, item) => sum + (Number(item.weight_bps) || 0), 0) / 100;
            totalRegion.textContent = options.labels.weighttotal.replace('{$a}', total.toFixed(2));
            totalRegion.classList.toggle('bg-success', total === 100);
            totalRegion.classList.toggle('bg-danger', total !== 100);
            totalRegion.classList.remove('bg-secondary');
        };

        const showError = message => {
            errorsRegion.textContent = message;
            errorsRegion.classList.toggle('d-none', !message);
        };

        const render = () => {
            rowsRegion.replaceChildren();
            showError('');

            rubric.forEach((criterion, index) => {
                const card = document.createElement('fieldset');
                card.className = 'border rounded p-3';

                const legend = document.createElement('legend');
                legend.className = 'float-none w-auto px-2 fs-6';
                legend.textContent = `${options.labels.criterion} ${index + 1}`;
                card.append(legend);

                const row = document.createElement('div');
                row.className = 'row g-2 align-items-start';

                const idInput = createInput('text', options.labels.criterionid, criterion.id, 50);
                const nameInput = createInput('text', options.labels.criterionname, criterion.name, 150);
                const descriptionInput = createInput(
                    'textarea',
                    options.labels.criteriondescription,
                    criterion.description,
                    2000
                );
                const weightInput = createInput(
                    'number',
                    options.labels.criterionweight,
                    (Number(criterion.weight_bps || 0) / 100).toString()
                );
                weightInput.field.min = '0.01';
                weightInput.field.max = '100';
                weightInput.field.step = '0.01';

                idInput.field.addEventListener('input', event => {
                    rubric[index].id = slugify(event.target.value);
                    if (event.target.value !== rubric[index].id) {
                        event.target.value = rubric[index].id;
                    }
                    sync();
                });
                nameInput.field.addEventListener('input', event => {
                    rubric[index].name = event.target.value;
                    if (!rubric[index].id) {
                        rubric[index].id = slugify(event.target.value);
                        idInput.field.value = rubric[index].id;
                    }
                    sync();
                });
                descriptionInput.field.addEventListener('input', event => {
                    rubric[index].description = event.target.value;
                    sync();
                });
                weightInput.field.addEventListener('input', event => {
                    rubric[index].weight_bps = Math.round((Number(event.target.value) || 0) * 100);
                    sync();
                });

                [idInput, nameInput, descriptionInput, weightInput].forEach(input => row.append(input.wrapper));

                const actions = document.createElement('div');
                actions.className = 'col-12 col-lg-1 d-flex gap-1 pt-lg-4';

                const actionButton = (label, icon, handler, disabled) => {
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'btn btn-outline-secondary btn-sm';
                    button.textContent = icon;
                    button.title = label;
                    button.setAttribute('aria-label', label);
                    button.disabled = disabled;
                    button.addEventListener('click', handler);
                    return button;
                };

                actions.append(
                    actionButton(options.labels.moveup, '↑', () => {
                        [rubric[index - 1], rubric[index]] = [rubric[index], rubric[index - 1]];
                        render();
                    }, index === 0),
                    actionButton(options.labels.movedown, '↓', () => {
                        [rubric[index], rubric[index + 1]] = [rubric[index + 1], rubric[index]];
                        render();
                    }, index === rubric.length - 1),
                    actionButton(options.labels.removecriterion, '×', () => {
                        rubric.splice(index, 1);
                        render();
                    }, false)
                );
                row.append(actions);
                card.append(row);
                rowsRegion.append(card);
            });

            sync();
        };

        editor.querySelector('[data-action="add-criterion"]').addEventListener('click', () => {
            if (rubric.length >= Number(options.maxCriteria)) {
                showError(options.labels.maxcriteria);
                return;
            }
            rubric.push({id: '', name: '', description: '', weight_bps: 0});
            render();
            const cards = rowsRegion.querySelectorAll('fieldset');
            cards[cards.length - 1].querySelector('input').focus();
        });

        editor.querySelector('[data-action="load-baseline"]').addEventListener('click', () => {
            if (rubric.length > 0 && !window.confirm(options.labels.confirmbaseline)) {
                return;
            }
            rubric = STANDARD_BASELINE.rubric.map(item => Object.assign({}, item));
            setValue(SELECTORS.projectType, STANDARD_BASELINE.projectType);
            setValue(SELECTORS.objective, STANDARD_BASELINE.objective);
            setValue(SELECTORS.instructions, STANDARD_BASELINE.instructions);
            render();
        });

        render();
    };

    return {init};
});
