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
 * Polls correction status on the assignment page and reloads automatically once ready.
 *
 * @module     assignfeedback_aicorrection/poll
 * @copyright  2026 VisEd
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define([], function() {
    const activeUrls = new Set();

    return {
        init: config => {
            if (!config || !config.pollUrl) {
                return;
            }
            const key = config.pollUrl;
            if (activeUrls.has(key)) {
                return;
            }
            activeUrls.add(key);

            const intervalMs = Math.max(2500, Number(config.intervalMs || 4500));
            const maxPolls = 120;
            let polls = 0;

            const tick = () => {
                if (polls >= maxPolls) {
                    return;
                }
                if (document.visibilityState === 'hidden') {
                    window.setTimeout(tick, intervalMs);
                    return;
                }
                polls++;
                window.fetch(config.pollUrl, {credentials: 'same-origin'})
                    .then(r => (r.ok ? r.json() : null))
                    .then(data => {
                        if (data && data.ispending === false) {
                            window.location.reload();
                            return;
                        }
                        window.setTimeout(tick, intervalMs);
                    })
                    .catch(() => {
                        window.setTimeout(tick, intervalMs);
                    });
            };

            window.setTimeout(tick, intervalMs);
        },
    };
});
