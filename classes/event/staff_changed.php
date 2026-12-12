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
 * Staff administrative audit event.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\event;

/**
 * Record explicitly approved staff changes.
 */
final class staff_changed extends \core\event\base {
    /**
     * Initialise event.
     *
     * @return void
     */
    protected function init() {
        $this->data["crud"] = "u";
        $this->data["edulevel"] = self::LEVEL_OTHER;
    }

    /**
     * Localised event name.
     *
     * @return string
     */
    public static function get_name() {
        return get_string("eventstaffchanged", "local_helpdesk");
    }

    /**
     * Describe the event without personal content.
     *
     * @return string
     */
    public function get_description() {
        return "User {$this->userid} changed Helpdesk staff authorisation for user {$this->relateduserid}.";
    }
}
