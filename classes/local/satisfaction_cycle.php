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
 * Capture immutable satisfaction opportunities at resolution.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Maintain one offered survey per completed cycle within the workflow transaction.
 */
final class satisfaction_cycle {
    /**
     * Whether the state completes a support cycle.
     *
     * @param string $status Status.
     * @return bool
     */
    public static function terminal(string $status): bool {
        return in_array($status, [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true);
    }

    /**
     * Capture routing before subsequent transfers and invalidate open surveys on reopening.
     *
     * @param ticket $item Locked ticket after transition.
     * @param string $before Previous state.
     * @param int $now Transition time.
     * @return void
     */
    public static function transition(ticket $item, string $before, int $now): void {
        global $DB;
        $id = (int)$item->get_id();
        $terminal = self::terminal($item->get_status());
        if (self::terminal($before)) {
            if (!$terminal) {
                $DB->set_field("local_helpdesk_satisfaction", "endedat", $now, ["ticketid" => $id, "endedat" => 0]);
            }
            return;
        }
        $owner = (int)$item->get_userid();
        $context = access::ticket_context($item);
        if (!$terminal || !get_config("local_helpdesk", "satisfactionenabled") || !$context
                || !access::eligible($owner) || !access::can_view_ticket($item, $context, $owner)) {
            return;
        }
        $last = (int)$DB->get_field_sql("SELECT MAX(cycle) FROM {local_helpdesk_satisfaction} WHERE ticketid = :ticket",
            ["ticket" => $id]);
        $department = $item->get_departmentid() ?: (int)$DB->get_field(
            "local_helpdesk_category", "departmentid", ["id" => $item->get_categoryid()]
        );
        $days = get_config("local_helpdesk", "satisfactiondays");
        $days = $days === false ? 30 : max(1, min(365, (int)$days));
        $DB->insert_record("local_helpdesk_satisfaction", (object)[
            "ticketid" => $id, "userid" => $owner, "cycle" => $last + 1,
            "categoryid" => (int)$item->get_categoryid(), "departmentid" => $department ?: null,
            "teamid" => $item->get_teamid() ?: null, "agentid" => $item->get_assigneduserid() ?: null,
            "offeredat" => $now, "expiresat" => $now + $days * DAYSECS,
            "endedat" => 0, "invite" => get_config("local_helpdesk", "satisfactioninvite") ? 0 : 2,
        ]);
    }

    /**
     * Get the currently offered cycle, without fabricating historical records.
     *
     * @param ticket $item Ticket.
     * @return \stdClass|null
     */
    public static function current(ticket $item): ?\stdClass {
        global $DB;
        if (!self::terminal($item->get_status())) {
            return null;
        }
        $records = $DB->get_records("local_helpdesk_satisfaction", ["ticketid" => $item->get_id(), "endedat" => 0],
            "cycle DESC", "*", 0, 1);
        return $records ? reset($records) : null;
    }

    /**
     * Check eligibility for the current owner and original offer.
     *
     * @param ticket $item Ticket.
     * @param \stdClass $cycle Offered cycle.
     * @param int $actor User.
     * @return bool
     */
    public static function eligible(ticket $item, \stdClass $cycle, int $actor): bool {
        $context = access::ticket_context($item);
        return get_config("local_helpdesk", "satisfactionenabled") && self::terminal($item->get_status())
            && $context && $actor === (int)$item->get_userid() && $actor === (int)$cycle->userid
            && access::can_view_ticket($item, $context, $actor) && !$cycle->endedat && $cycle->rating === null
            && (int)$cycle->expiresat >= time();
    }
}
