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
 * filter_course.js
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define(["jquery", "core/modal", "core/notification"], function($, Modal, Notification) {
    return {
        /**
         * Initialise the picker using the native modal API available in Moodle 4.5 and later.
         */
        init: function() {
            const picker = document.getElementById("chart-course-button-open");
            const source = document.getElementById("chart-course-datatable-select");
            if (!picker || !source || picker.dataset.helpdeskReady) {
                return;
            }
            picker.dataset.helpdeskReady = "1";
            picker.style.display = "";
            const select = picker.querySelector(".select");
            const clear = picker.querySelector(".badge");
            const container = picker.closest("form") || document;
            const field = container.querySelector("[name=courseid]");
            if (!select || !clear || !field) {
                return;
            }
            const setValue = function(value, name) {
                field.value = value;
                select.textContent = name;
                clear.style.display = value ? "" : "none";
            };
            clear.addEventListener("click", function() {
                setValue(0, picker.dataset.defaultfullname);
            });
            select.setAttribute("role", "button");
            select.setAttribute("tabindex", "0");
            clear.setAttribute("role", "button");
            clear.setAttribute("tabindex", "0");
            [select, clear].forEach(function(element) {
                element.addEventListener("keydown", function(event) {
                    if (event.key === "Enter" || event.key === " ") {
                        event.preventDefault();
                        element.click();
                    }
                });
            });
            let modalPromise = null;
            select.addEventListener("click", function() {
                if (!modalPromise) {
                    modalPromise = Modal.create({
                        title: source.title,
                        body: source.innerHTML,
                        large: true
                    }).then(async function(modal) {
                        await modal.getBodyPromise();
                        const root = modal.getRoot()[0];
                        const input = root.querySelector(".course-search");
                        const tbody = root.querySelector("tbody");
                        let timer;
                        let sequence = 0;
                        input.addEventListener("input", function() {
                            clearTimeout(timer);
                            const request = ++sequence;
                            const query = input.value.trim();
                            tbody.replaceChildren();
                            if (query.length < 2) {
                                return;
                            }
                            timer = setTimeout(async function() {
                                try {
                                    const response = await fetch(source.dataset.urlajax, {
                                        method: "POST",
                                        credentials: "same-origin",
                                        body: new URLSearchParams({q: query, sesskey: source.dataset.sesskey})
                                    });
                                    if (!response.ok) {
                                        throw new Error("Search request failed");
                                    }
                                    const result = await response.json();
                                    if (request !== sequence) {
                                        return;
                                    }
                                    tbody.replaceChildren();
                                    (result.courses || []).forEach(function(item) {
                                        const row = document.createElement("tr");
                                        ["id", "fullname", "shortname", "category"].forEach(function(key) {
                                            const cell = document.createElement("td");
                                            cell.textContent = item[key] ?? "";
                                            row.appendChild(cell);
                                        });
                                        row.tabIndex = 0;
                                        row.addEventListener("click", function() {
                                            setValue(item.id, item.fullname);
                                            modal.hide();
                                        });
                                        row.addEventListener("keydown", function(event) {
                                            if (event.key === "Enter" || event.key === " ") {
                                                event.preventDefault();
                                                row.click();
                                            }
                                        });
                                        tbody.appendChild(row);
                                    });
                                } catch (error) {
                                    if (request === sequence) {
                                        tbody.replaceChildren();
                                    }
                                }
                            }, 250);
                        });
                        return modal;
                    }).catch(function(error) {
                        modalPromise = null;
                        Notification.exception(error);
                        return null;
                    });
                }
                modalPromise.then(function(modal) {
                    if (modal) {
                        modal.show();
                        modal.getRoot()[0].querySelector(".course-search").focus();
                    }
                });
            });
        }
    };
});
