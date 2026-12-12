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
        access::require_manage_ticket($item, $categoryid, $actor);
        return self::persist($item, $categoryid, $teamid, $userid, $actor, $reason);
    }

    /**
     * Create and distribute a new ticket atomically; never accepts an existing ticket.
     * The creator is not granted management authority by the automatic policy.
     *
     * @param ticket $item New ticket.
     * @param int $actor Authenticated creator.
     * @return void
     */
    public static function create(ticket $item, int $actor): void {
        $context = access::ticket_context($item);
        if ($item->get_id() || $item->get_status() !== ticket::STATUS_OPEN || $item->get_assigneduserid()
                || $item->get_teamid() || $item->get_departmentid() || !$context || !access::can_create($context, $actor)
                || ((int)$item->get_userid() !== $actor && !access::can_manage_all($context, $actor))) {
            throw new \required_capability_exception($context ?? \context_system::instance(),
                "local/helpdesk:view", "nopermissions", "");
        }
        ticket_lock::create(static function() use ($item, $actor) {
            global $DB;
            $context = access::ticket_context($item);
            if (!$context || !access::can_create($context, $actor)
                    || ((int)$item->get_userid() !== $actor && !access::can_manage_all($context, $actor))
                    || ($item->get_courseid() && !access::can_manage_all($context, $actor)
                        && !can_access_course(get_course((int)$item->get_courseid()), $actor, "", true))) {
                throw new \required_capability_exception($context ?? \context_system::instance(),
                    "local/helpdesk:view", "nopermissions", "");
            }
            $DB->get_record("local_helpdesk_category", ["id" => $item->get_categoryid()], "id", MUST_EXIST);
            $item->save();
            $choice = ticket_distribution::choose($item);
            if ($choice) {
                [$team, $userid, $cursor] = $choice;
                self::persist($item, (int)$item->get_categoryid(), (int)$team->id, $userid, $actor,
                    "automatic:" . $team->distributionmode);
                $DB->set_field("local_helpdesk_team", "distributioncursor", $cursor, ["id" => $team->id]);
            }
            automation_dispatcher::enqueue($item, "created", (int)$item->get_id());
        });
    }

    /**
     * Shared persistence for authorised manual and creation-time automatic routing.
     *
     * @param ticket $item Locked or newly inserted ticket.
     * @param int $categoryid Destination category.
     * @param int $teamid Destination team.
     * @param int $userid Assignee.
     * @param int $actor Authenticated actor.
     * @param string $reason Audit reason.
     * @return bool
     */
    private static function persist(ticket $item, int $categoryid, int $teamid, int $userid, int $actor,
            string $reason): bool {
        global $DB;
        $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
        $departmentid = (int)$category->departmentid;
        $before = self::routing($item);
        $after = ["categoryid" => $categoryid, "departmentid" => ($teamid || $userid) ? $departmentid : 0, "teamid" => $teamid];
        $olduser = $item->get_assigneduserid();
        if ($before === $after && $olduser === $userid) {
            return false;
        }
        self::validate_destination($item, $categoryid, $teamid, $userid);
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
     * Preview a destination with the same validation used at persistence.
     *
     * @param ticket $item Ticket.
     * @param int $categoryid Category.
     * @param int $teamid Team.
     * @param int $userid Agent.
     * @param int $actor Acting user.
     * @return void
     */
    public static function check_destination(ticket $item, int $categoryid, int $teamid, int $userid, int $actor): void {
        access::require_manage_ticket($item, $categoryid, $actor);
        self::validate_destination($item, $categoryid, $teamid, $userid);
    }

    /**
     * Validate a destination for an already authorised operation.
     *
     * @param ticket $item Ticket.
     * @param int $categoryid Category.
     * @param int $teamid Team.
     * @param int $userid Agent.
     * @return void
     */
    private static function validate_destination(ticket $item, int $categoryid, int $teamid, int $userid): void {
        global $DB;
        $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
        $departmentid = (int)$category->departmentid;
        if ($categoryid === (int)$item->get_categoryid() && $teamid === $item->get_teamid()
                && $userid === $item->get_assigneduserid()
                && (($teamid || $userid) ? $departmentid : 0) === $item->get_departmentid()) {
            return;
        }
        if ($item->has_closed() && ($categoryid !== (int)$item->get_categoryid() || $teamid || $userid)) {
            throw new moodle_exception("workflowclosed", "local_helpdesk");
        }
        self::validate($item, $categoryid, $departmentid, $teamid, $userid);
        if ($teamid && $userid && in_array($item->get_status(), distribution_candidates::active_statuses(), true)) {
            $limit = (int)$DB->get_field("local_helpdesk_team", "distributionlimit", ["id" => $teamid], MUST_EXIST);
            if ($limit && distribution_candidates::workload($userid, (int)$item->get_id()) >= $limit) {
                throw new moodle_exception("distributioncapacity", "local_helpdesk");
            }
        }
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
