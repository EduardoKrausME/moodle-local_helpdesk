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
 * Authorised automation actions and simulation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Reuse native workflow, bulk validation and distribution without impersonating a session.
 */
final class automation_actions {
    /**
     * Evaluate and optionally apply one action using the explicit rule executor.
     *
     * @param ticket $item Fresh ticket.
     * @param \stdClass $rule Rule.
     * @param bool $simulate Do not change any records.
     * @return string
     */
    public static function execute(ticket $item, \stdClass $rule, bool $simulate = false): string {
        global $DB;
        $actor = (int)$rule->userid;
        if (!automation_rules::allowed($actor)) {
            return "unavailable";
        }
        access::require_manage_ticket($item, null, $actor);
        $context = access::ticket_context($item);
        if (!$context || !has_capability("local/helpdesk:automationmanage", $context, $actor)) {
            return "unavailable";
        }
        if ($rule->actiontype === "distribute") {
            if ($item->get_assigneduserid() || !in_array($item->get_status(), distribution_candidates::active_statuses(), true)) {
                return "unchanged";
            }
            $choice = ticket_distribution::choose($item);
            if (!$choice || ($item->get_teamid() && $item->get_teamid() !== (int)$choice[0]->id)) {
                return "unchanged";
            }
            [$team, $userid, $cursor] = $choice;
            ticket_assignment::check_destination($item, (int)$item->get_categoryid(), (int)$team->id, $userid, $actor);
            if ($simulate) {
                return "matched";
            }
            $changed = ticket_assignment::apply($item, (int)$item->get_categoryid(), (int)$team->id, $userid,
                $actor, "automation:" . $rule->id);
            if ($changed) {
                $DB->set_field("local_helpdesk_team", "distributioncursor", $cursor, ["id" => $team->id]);
            }
            return $changed ? "success" : "unchanged";
        }
        $plan = bulk_operations::normalise($rule->actiontype, $rule->actionvalue, 0, "automation:" . $rule->id);
        bulk_operations::validate($item, $plan, $actor);
        if ($simulate) {
            return "matched";
        }
        return bulk_operations::apply($item, $plan, $actor) ? "success" : "unchanged";
    }
}
