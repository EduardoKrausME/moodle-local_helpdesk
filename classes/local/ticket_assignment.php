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

use local_helpdesk\access;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;
use moodle_exception;

/**
 * Operational routing does not confer ticket authority.
 */
final class ticket_assignment {
    /**
     * Transfer or assign under the shared topology and ticket locks.
     *
     * @param int $id Ticket ID.
     * @param int $categoryid Destination category.
     * @param int $teamid Destination team or zero.
     * @param int $userid Assignee or zero.
     * @param string $expected Current workflow fingerprint.
     * @param string $reason Optional justification.
     * @return void
     */
    public static function assign(int $id, int $categoryid, int $teamid, int $userid,
            string $expected, string $reason = ""): void {
        global $USER;
        ticket_lock::run($id, static function(ticket $item) use ($categoryid, $teamid, $userid, $expected, $reason, $USER) {
            access::require_manage_ticket($item, $categoryid);
            if (!hash_equals(ticket_history::fingerprint($item), $expected)) {
                throw new moodle_exception("workflowstale", "local_helpdesk");
            }
            self::apply($item, $categoryid, $teamid, $userid, (int)$USER->id, $reason);
        }, true);
    }

    /**
     * Apply routing inside a transaction with both locks already held.
     *
     * @param ticket $item Fresh locked ticket.
     * @param int $categoryid Destination category.
     * @param int $teamid Destination team or zero.
     * @param int $userid Assignee or zero.
     * @param int $actor Acting user.
     * @param string $reason Optional reason.
     * @return bool
     */
    public static function apply(ticket $item, int $categoryid, int $teamid, int $userid, int $actor,
            string $reason = ""): bool {
        global $DB;
        access::require_manage_ticket($item, $categoryid, $actor);
        $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
        $departmentid = (int)$category->departmentid;
        $before = self::routing($item);
        $after = ["categoryid" => $categoryid, "departmentid" => ($teamid || $userid) ? $departmentid : 0, "teamid" => $teamid];
        $olduser = $item->get_assigneduserid();
        if ($before === $after && $olduser === $userid) {
            return false;
        }
        if ($item->has_closed() && ($categoryid !== (int)$item->get_categoryid() || $teamid || $userid)) {
            throw new moodle_exception("workflowclosed", "local_helpdesk");
        }
        self::validate($item, $categoryid, $departmentid, $teamid, $userid);
        $DB->update_record("local_helpdesk_ticket", (object)[
            "id" => $item->get_id(), "categoryid" => $categoryid, "departmentid" => $after["departmentid"] ?: null,
            "teamid" => $teamid ?: null, "assigneduserid" => $userid ?: null,
            "assignedat" => $userid ? ($userid === $olduser ? $item->get_assignedat() : time()) : null,
            "updatedat" => time(),
        ]);
        $item->refresh();
        ticket_history::record($item, $actor, "routing", json_encode($before), json_encode($after),
            ticket_workflow::reason($reason), $olduser, $userid);
        if ($before["categoryid"] !== $categoryid) {
            $log = get_string("lognewcategory", "local_helpdesk", s($category->name));
            (new response([
                "ticketid" => $item->get_id(), "userid" => $actor, "type" => response::TYPE_STATUS,
                "message" => $log, "createdat" => time(),
            ]))->save($item);
        }
        return true;
    }

    /**
     * Check destination and agent eligibility independently from actor authority.
     *
     * @param ticket $item Ticket.
     * @param int $categoryid Destination category.
     * @param int $departmentid Destination department.
     * @param int $teamid Team or zero.
     * @param int $userid Agent or zero.
     * @return void
     */
    private static function validate(ticket $item, int $categoryid, int $departmentid, int $teamid, int $userid): void {
        global $DB;
        if (($teamid || $userid) && $departmentid
                && !$DB->record_exists("local_helpdesk_department", ["id" => $departmentid, "active" => 1])) {
            throw new moodle_exception("departmentinactiveerror", "local_helpdesk");
        }
        if ($teamid && (!$departmentid || !$DB->record_exists("local_helpdesk_team",
                ["id" => $teamid, "departmentid" => $departmentid, "active" => 1])
                || !$DB->record_exists("local_helpdesk_team_cat", ["teamid" => $teamid, "categoryid" => $categoryid]))) {
            throw new moodle_exception("workflowinvalidteam", "local_helpdesk");
        }
        $context = access::ticket_context($item);
        if ($userid && (!$context || !access::can_manage_category($categoryid, $context, $userid)
                || ($teamid && !$DB->record_exists("local_helpdesk_team_user",
                    ["teamid" => $teamid, "userid" => $userid, "active" => 1])))) {
            throw new moodle_exception("workflowinvalidagent", "local_helpdesk");
        }
    }

    /**
     * Routing data without personal identifiers.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    private static function routing(ticket $item): array {
        return ["categoryid" => (int)$item->get_categoryid(), "departmentid" => $item->get_departmentid(),
            "teamid" => $item->get_teamid()];
    }
}
