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
 * index file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define(["jquery"], function($) {
    return {
        /**
         * Keep selection local to the current server-rendered page.
         */
        init: function() {
            const root = document.getElementById("helpdesk-central");
            if (!root || root.dataset.centralReady) {
                return;
            }
            root.dataset.centralReady = "1";
            const bar = root.querySelector("#central-selection");
            const all = root.querySelector("#central-select-all");
            const rows = Array.from(root.querySelectorAll(".central-ticket-select"));
            if (bar && all && rows.length) {
                bar.hidden = false;
                bar.classList.add("d-flex");
                const count = root.querySelector("#central-selected-count");
                const clear = root.querySelector("#central-clear-selection");
                const update = function() {
                    const selected = rows.filter(function(row) {
                        return row.checked;
                    }).length;
                    count.textContent = String(selected);
                    all.checked = selected === rows.length;
                    all.indeterminate = selected > 0 && selected < rows.length;
                    clear.disabled = selected === 0;
                };
                all.addEventListener("change", function() {
                    rows.forEach(function(row) {
                        row.checked = all.checked;
                    });
                    update();
                });
                rows.forEach(function(row) {
                    row.addEventListener("change", update);
                });
                clear.addEventListener("click", function() {
                    rows.forEach(function(row) {
                        row.checked = false;
                    });
                    update();
                });
                update();
            }
            const exportAll = root.querySelector("#export_cb_all");
            if (exportAll) {
                const boxes = Array.from(root.querySelectorAll("input[name='export_status[]']")).filter(function(box) {
                    return box !== exportAll;
                });
                exportAll.addEventListener("change", function() {
                    boxes.forEach(function(box) {
                        box.checked = exportAll.checked;
                    });
                });
                boxes.forEach(function(box) {
                    box.addEventListener("change", function() {
                        exportAll.checked = boxes.every(function(item) {
                            return item.checked;
                        });
                    });
                });
            }
        }
    };
});
