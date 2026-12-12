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
 * Private ticket list views.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use core\lock\lock_config;
use moodle_exception;

/**
 * Saved filters belong exclusively to their owner and never bypass current ACL.
 */
final class saved_views {
    /**
     * List the current user's saved views.
     *
     * @return array
     */
    public static function listing(): array {
        global $DB, $USER;
        if (!\local_helpdesk\access::eligible()) {
            return [];
        }
        return $DB->get_records("local_helpdesk_saved_view", ["userid" => $USER->id], "name, id", "id, name");
    }

    /**
     * Load an owned view.
     *
     * @param int $id View ID.
     * @return array
     */
    public static function load(int $id): array {
        global $DB, $USER;
        if (!\local_helpdesk\access::eligible()) {
            throw new moodle_exception("nopermissions", "error", "", get_string("savedviews", "local_helpdesk"));
        }
        $record = $DB->get_record("local_helpdesk_saved_view", ["id" => $id, "userid" => $USER->id], "*", MUST_EXIST);
        $filters = json_decode($record->filters, true);
        return ticket_filters::normalise(is_array($filters) ? $filters : [], true);
    }

    /**
     * Save a new personal view, under a per-user lock to enforce the quota.
     *
     * @param string $name Name.
     * @param array $filters Normalised filters.
     * @return int
     */
    public static function save(string $name, array $filters): int {
        global $DB, $USER;
        if (!\local_helpdesk\access::eligible()) {
            throw new moodle_exception("nopermissions", "error", "", get_string("savedviews", "local_helpdesk"));
        }
        $name = trim(clean_param($name, PARAM_TEXT));
        if ($name === "" || \core_text::strlen($name) > 100) {
            throw new moodle_exception("viewinvalidname", "local_helpdesk");
        }
        $lock = lock_config::get_lock_factory("local_helpdesk_views")->get_lock("user_" . $USER->id, 10);
        if (!$lock) {
            throw new moodle_exception("workflowbusy", "local_helpdesk");
        }
        try {
            if ($DB->count_records("local_helpdesk_saved_view", ["userid" => $USER->id]) >= 50) {
                throw new moodle_exception("viewlimit", "local_helpdesk");
            }
            return (int)$DB->insert_record("local_helpdesk_saved_view", (object)[
                "userid" => $USER->id, "name" => $name, "filters" => json_encode(ticket_filters::normalise($filters, true)),
                "timecreated" => time(),
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete only a view belonging to the current user.
     *
     * @param int $id View ID.
     * @return void
     */
    public static function delete(int $id): void {
        global $DB, $USER;
        if (!\local_helpdesk\access::eligible()) {
            throw new moodle_exception("nopermissions", "error", "", get_string("savedviews", "local_helpdesk"));
        }
        $DB->delete_records("local_helpdesk_saved_view", ["id" => $id, "userid" => $USER->id]);
    }
}
