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
 * ticket file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

define(["jquery"], function ($) {
    return {
        /**
         * Style native form controls without hiding the reply editor or requiring JavaScript for changes.
         */
        init: function() {
            const resolved = document.getElementById("id_buttonar_resolvedbutton");
            const closed = document.getElementById("id_buttonar_closebutton");
            if (resolved) {
                resolved.classList.remove("btn-primary");
                resolved.classList.add("btn-info");
            }
            if (closed) {
                closed.classList.remove("btn-primary");
                closed.classList.add("btn-danger");
            }
        }
    };
});
