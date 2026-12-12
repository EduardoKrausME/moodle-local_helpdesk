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
 * Create immutable private ticket notes.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use local_helpdesk\access;
use local_helpdesk\event\internal_note_created;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;

/**
 * Store a private note and its files without invoking the public reply workflow.
 */
final class internal_notes {
    /**
     * Create a note as the current user under the ticket and organisation locks.
     *
     * @param int $ticketid Database ticket ID.
     * @param string $message Note HTML.
     * @param int $draftid Current user's draft area.
     * @return int
     */
    public static function add(int $ticketid, string $message, int $draftid = 0): int {
        global $USER, $CFG;
        require_once($CFG->libdir . "/filelib.php");
        $message = clean_param($message, PARAM_CLEANHTML);
        if (trim(html_to_text($message)) === "") {
            throw new \moodle_exception("internalnoteempty", "local_helpdesk");
        }
        return ticket_lock::run($ticketid, static function(ticket $item) use ($message, $draftid, $USER): int {
            if (!response_visibility::can_add($item, (int)$USER->id)) {
                throw new \required_capability_exception(access::ticket_context($item) ?? context_system::instance(),
                    "local/helpdesk:addinternalnotes", "nopermissions", "");
            }
            $entry = new response([
                "ticketid" => $item->get_id(), "userid" => $USER->id, "type" => response::TYPE_INTERNAL,
                "message" => $message, "createdat" => time(),
            ]);
            $id = (int)$entry->save($item);
            if ($draftid) {
                file_save_draft_area_files($draftid, context_system::instance()->id, "local_helpdesk", "response",
                    $id, ["subdirs" => false, "maxfiles" => 5, "maxbytes" => 0]);
            }
            internal_note_created::create([
                "context" => context_system::instance(), "objectid" => $id, "userid" => $USER->id,
                "other" => ["ticketid" => (int)$item->get_id()],
            ])->trigger();
            return $id;
        }, true);
    }
}
