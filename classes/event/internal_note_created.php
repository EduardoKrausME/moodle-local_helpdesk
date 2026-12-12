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
 * Audit creation of an internal note.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\event;

/**
 * System-context audit record without note text or attachment information.
 */
final class internal_note_created extends \core\event\base {
    /**
     * Initialise event metadata.
     *
     * @return void
     */
    protected function init() {
        $this->data["crud"] = "c";
        $this->data["edulevel"] = self::LEVEL_OTHER;
        $this->data["objecttable"] = "local_helpdesk_response";
    }

    /**
     * Localised name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string("eventinternalnotecreated", "local_helpdesk");
    }

    /**
     * Describe the creation without private content.
     *
     * @return string
     */
    public function get_description() {
        return "User {$this->userid} created an internal Helpdesk note.";
    }
}
