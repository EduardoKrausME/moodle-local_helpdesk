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
 * Evaluate structured automation conditions.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Evaluate allowlisted fields only; never inspect message content or private notes.
 */
final class automation_conditions {
    /**
     * Capture the operational state at the triggering event.
     *
     * @param ticket $item Ticket.
     * @param string $previous Previous status for transitions.
     * @return array
     */
    public static function snapshot(ticket $item, string $previous = ""): array {
        return ["categoryid" => (int)$item->get_categoryid(), "status" => $item->get_status(),
            "priority" => $item->get_priority(), "unassigned" => !$item->get_assigneduserid(), "previous" => $previous];
    }

    /**
     * Evaluate both the triggering state and the current state to avoid stale actions.
     *
     * @param \stdClass $rule Rule.
     * @param array $state Event or current state.
     * @return bool
     */
    public static function matches(\stdClass $rule, array $state): bool {
        return (int)$rule->categoryid === $state["categoryid"]
            && ($rule->matchstatus === "" || $rule->matchstatus === $state["status"])
            && ($rule->matchpriority === "" || $rule->matchpriority === $state["priority"])
            && ($rule->previousstatus === "" || $rule->previousstatus === $state["previous"])
            && (!$rule->unassigned || $state["unassigned"]);
    }
}
