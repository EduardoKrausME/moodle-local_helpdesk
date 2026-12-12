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
 * Simulate one automation rule without writing records.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Simulate the selected rule against the current operational state.
 */
final class automation_simulator {
    /**
     * Use the same conditions and authorization as execution, but never enqueue or change a ticket.
     *
     * @param ticket $item Ticket.
     * @param \stdClass $rule Stored rule.
     * @param string $previous Hypothetical previous status.
     * @return string
     */
    public static function run(ticket $item, \stdClass $rule, string $previous = ""): string {
        automation_rules::require_manage();
        access::require_manage_ticket($item);
        $context = access::ticket_context($item);
        if (!$context || !has_capability("local/helpdesk:automationmanage", $context)) {
            return "unavailable";
        }
        if ($previous !== "" && ($rule->eventtype !== "transition" || !in_array($previous, ticket::statuses(), true))) {
            return "invalid";
        }
        $state = automation_conditions::snapshot($item, $previous);
        return automation_conditions::matches($rule, $state) ? automation_actions::execute($item, $rule, true) : "skipped";
    }
}
