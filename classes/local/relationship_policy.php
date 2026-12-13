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
 * Relationship access and compatibility policy.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Relationships never extend a ticket's original access policy.
 */
final class relationship_policy {
    /**
     * Check current management authority and the dedicated capability.
     *
     * @param ticket $item Ticket.
     * @param bool $merge Require merge authority too.
     * @param int|null $actor User.
     * @return bool
     */
    public static function allowed(ticket $item, bool $merge = false, ?int $actor = null): bool {
        $context = access::ticket_context($item);
        return $context && access::can_manage_ticket($item, $context, $actor)
            && has_capability("local/helpdesk:ticketrelate", $context, $actor)
            && (!$merge || has_capability("local/helpdesk:ticketmerge", $context, $actor));
    }

    /**
     * Require independent authority on each original record.
     *
     * @param ticket $item Ticket.
     * @param bool $merge Merge or reversal.
     * @return void
     */
    public static function require_manage(ticket $item, bool $merge = false): void {
        if (!self::allowed($item, $merge)) {
            throw new \moodle_exception("relationshipunavailable", "local_helpdesk");
        }
    }

    /**
     * Resolve the same department fallback used by the central.
     *
     * @param ticket $item Ticket.
     * @return int
     */
    public static function department(ticket $item): int {
        global $DB;
        return $item->get_departmentid() ?: (int)$DB->get_field(
            "local_helpdesk_category", "departmentid", ["id" => $item->get_categoryid()]
        );
    }

    /**
     * Fail closed on different requester, Moodle context or incompatible routing.
     *
     * @param ticket $primary Primary.
     * @param ticket $secondary Secondary.
     * @return bool
     */
    public static function compatible(ticket $primary, ticket $secondary): bool {
        $first = access::ticket_context($primary);
        $second = access::ticket_context($secondary);
        $department = self::department($primary);
        return $first && $second && $first->id === $second->id
            && (int)$primary->get_userid() > 0 && (int)$primary->get_userid() === (int)$secondary->get_userid()
            && $department === self::department($secondary)
            && ($department || (int)$primary->get_categoryid() === (int)$secondary->get_categoryid())
            && (!$primary->get_teamid() || !$secondary->get_teamid() || $primary->get_teamid() === $secondary->get_teamid());
    }
}
