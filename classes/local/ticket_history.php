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
 * Central Helpdesk ticket authorisation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use local_helpdesk\access;
use local_helpdesk\model\ticket;
use stdClass;

/**
 * Structured history: no message bodies or retroactive synthetic events.
 */
final class ticket_history {
    /**
     * Record an operation in the transaction held by the workflow.
     *
     * @param ticket $item Ticket.
     * @param int $actor Acting user, zero for cron.
     * @param string $action Operation.
     * @param string $before Previous operational value.
     * @param string $after New operational value.
     * @param string $reason Optional plain-text reason.
     * @param int $olduser Previous assignee.
     * @param int $newuser New assignee.
     * @return void
     */
    public static function record(ticket $item, int $actor, string $action, string $before, string $after,
            string $reason = "", int $olduser = 0, int $newuser = 0): void {
        global $DB;
        $historyid = $DB->insert_record("local_helpdesk_ticket_history", (object)[
            "ticketid" => $item->get_id(), "userid" => $actor ?: null, "action" => $action,
            "oldvalue" => $before, "newvalue" => $after, "reason" => $reason ?: null,
            "olduserid" => $olduser ?: null, "newuserid" => $newuser ?: null, "timecreated" => time(),
        ]);
        \local_helpdesk\event\workflow_changed::create([
            "context" => access::ticket_context($item) ?? context_system::instance(),
            "objectid" => $item->get_id(), "userid" => $actor, "other" => ["action" => $action],
        ])->trigger();
        if (in_array($action, ["status", "reopen"], true)) {
            $previous = json_decode($before, true);
            automation_dispatcher::enqueue($item, "transition", (int)$historyid, $previous["status"]);
        }
    }

    /**
     * Fingerprint all current operational data, not only second-resolution timestamps.
     *
     * @param ticket $item Ticket.
     * @return string
     */
    public static function fingerprint(ticket $item): string {
        global $DB;
        $last = $DB->get_field_sql("SELECT MAX(id) FROM {local_helpdesk_ticket_history} WHERE ticketid = :id",
            ["id" => $item->get_id()]);
        return hash("sha256", serialize([
            (int)$item->get_id(), (string)$item->get_status(), (string)$item->get_priority(),
            (int)$item->get_categoryid(), $item->get_departmentid(),
            $item->get_teamid(), $item->get_assigneduserid(), (int)$item->get_updatedat(), (int)$last,
        ]));
    }

    /**
     * Staff-only operational history, with bounded result size.
     *
     * @param ticket $item Ticket.
     * @param int $page Page number.
     * @return stdClass[]
     */
    public static function listing(ticket $item, int $page = 0): array {
        global $DB;
        access::require_manage_ticket($item);
        return $DB->get_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()],
            "id DESC", "*", max(0, $page) * 25, 25);
    }
}
