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
 * Central internal note visibility policy.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;

/**
 * Internal notes require explicit native capabilities in the actual ticket scope.
 */
final class response_visibility {
    /**
     * Check whether internal notes may be read.
     *
     * @param ticket $item Ticket.
     * @param int|null $userid Viewer.
     * @return bool
     */
    public static function can_view_internal(ticket $item, ?int $userid = null): bool {
        global $USER;
        $userid = $userid ?? (int)$USER->id;
        $context = access::ticket_context($item);
        return $context && $userid !== (int)$item->get_userid()
            && access::can_manage_ticket($item, $context, $userid)
            && has_capability("local/helpdesk:viewinternalnotes", $context, $userid);
    }

    /**
     * Check creation authority without changing lifecycle rules.
     *
     * @param ticket $item Ticket.
     * @param int|null $userid Actor.
     * @return bool
     */
    public static function can_add(ticket $item, ?int $userid = null): bool {
        $context = access::ticket_context($item);
        return $context && self::can_view_internal($item, $userid)
            && has_capability("local/helpdesk:addinternalnotes", $context, $userid);
    }

    /**
     * Check access to the response and its parent, including direct file requests.
     *
     * @param ticket $item Ticket.
     * @param response $entry Response.
     * @param int|null $userid Viewer.
     * @return bool
     */
    public static function can_view(ticket $item, response $entry, ?int $userid = null): bool {
        $context = access::ticket_context($item);
        return $context && (int)$item->get_id() === (int)$entry->get_ticketid()
            && access::can_view_ticket($item, $context, $userid)
            && (self::is_public($entry) || ($entry->get_type() === response::TYPE_INTERNAL
                && self::can_view_internal($item, $userid)));
    }

    /**
     * Legacy responses remain public under the ticket ACL.
     *
     * @param response $entry Response.
     * @return bool
     */
    public static function is_public(response $entry): bool {
        return in_array($entry->get_type(), [response::TYPE_MESSAGE, response::TYPE_STATUS, response::TYPE_INFO], true);
    }

    /**
     * Public response types only; no integration opt-in to private notes.
     *
     * @return array
     */
    public static function public_types(): array {
        return [response::TYPE_MESSAGE, response::TYPE_STATUS, response::TYPE_INFO];
    }

    /**
     * Build a bound SQL predicate for a fixed type column.
     *
     * @param string $column Trusted column expression.
     * @param string $prefix Parameter prefix.
     * @param bool $internal Include authorised notes.
     * @param bool $info Include legacy informational records.
     * @return array
     */
    public static function condition(string $column, string $prefix, bool $internal = false, bool $info = true): array {
        global $DB;
        $types = $info ? self::public_types() : [response::TYPE_MESSAGE, response::TYPE_STATUS];
        if ($internal) {
            $types[] = response::TYPE_INTERNAL;
        }
        [$sql, $params] = $DB->get_in_or_equal($types, SQL_PARAMS_NAMED, $prefix);
        return ["{$column} {$sql}", $params];
    }
}
