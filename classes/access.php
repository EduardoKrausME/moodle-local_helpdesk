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

namespace local_helpdesk;

use context;
use context_course;
use context_system;
use local_helpdesk\local\staff_scope;
use local_helpdesk\model\ticket;

/**
 * Keep global authority independent from explicit organisational grants.
 */
final class access {
    /**
     * Check that a user account can participate in Helpdesk.
     *
     * @param int|null $userid User ID or current user.
     * @return bool
     */
    public static function eligible(?int $userid = null): bool {
        global $DB, $USER;
        $userid = $userid ?? (int)$USER->id;
        return $userid > 0 && !isguestuser($userid)
            && $DB->record_exists("user", ["id" => $userid, "deleted" => 0, "suspended" => 0, "confirmed" => 1]);
    }

    /**
     * Global read access is not inferred from team membership.
     *
     * @param context $context Moodle context.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_view_all(context $context, ?int $userid = null): bool {
        return self::eligible($userid) && (has_capability("local/helpdesk:ticketmanage", $context, $userid)
            || has_capability("local/helpdesk:viewall", $context, $userid));
    }

    /**
     * Check global management authority.
     *
     * @param context $context Context.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_manage_all(context $context, ?int $userid = null): bool {
        return self::eligible($userid) && has_capability("local/helpdesk:ticketmanage", $context, $userid);
    }

    /**
     * Check explicit scoped capability, not access to a particular category.
     *
     * @param context $context Context.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function has_scoped_access(context $context, ?int $userid = null): bool {
        return self::eligible($userid)
            && has_capability("local/helpdesk:ticketassist", context_system::instance(), $userid)
            && has_capability("local/helpdesk:ticketassist", $context, $userid);
    }

    /**
     * Check staff authority before checking the individual ticket.
     *
     * @param context $context Context.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function is_staff(context $context, ?int $userid = null): bool {
        return self::can_manage_all($context, $userid) || self::has_scoped_access($context, $userid);
    }

    /**
     * Resolve the real ticket context. A missing course fails closed.
     *
     * @param ticket $ticket Ticket.
     * @return context|null
     */
    public static function ticket_context(ticket $ticket): ?context {
        if ($ticket->get_courseid()) {
            return context_course::instance((int)$ticket->get_courseid(), IGNORE_MISSING) ?: null;
        }
        return context_system::instance();
    }

    /**
     * Verify management of a category in the real ticket context.
     *
     * @param int $categoryid Category ID.
     * @param context $context Context.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_manage_category(int $categoryid, context $context, ?int $userid = null): bool {
        global $USER;
        return self::can_manage_all($context, $userid) || (self::has_scoped_access($context, $userid)
            && in_array($categoryid, staff_scope::category_ids($userid ?? (int)$USER->id), true));
    }

    /**
     * Manage a specific ticket, independent of untrusted caller context.
     *
     * @param ticket $ticket Ticket.
     * @param context $context Context retained for API compatibility.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_manage_ticket(ticket $ticket, context $context, ?int $userid = null): bool {
        $actual = self::ticket_context($ticket);
        return $actual && self::can_manage_category((int)$ticket->get_categoryid(), $actual, $userid);
    }

    /**
     * Read a specific ticket.
     *
     * @param ticket $ticket Ticket.
     * @param context $context Context retained for API compatibility.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_view_ticket(ticket $ticket, context $context, ?int $userid = null): bool {
        global $USER;
        $actual = self::ticket_context($ticket);
        if (!$actual || !self::eligible($userid)) {
            return false;
        }
        if (self::can_view_all($actual, $userid) || self::can_manage_ticket($ticket, $actual, $userid)) {
            return true;
        }
        $userid = $userid ?? (int)$USER->id;
        return (int)$ticket->get_userid() === $userid && has_capability("local/helpdesk:view", $actual, $userid);
    }

    /**
     * Preserve original requester and read-only creation rules.
     *
     * @param context $context Context.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_create(context $context, ?int $userid = null): bool {
        return self::eligible($userid) && (self::can_manage_all($context, $userid)
            || (!has_capability("local/helpdesk:viewall", $context, $userid)
                && has_capability("local/helpdesk:view", $context, $userid)));
    }

    /**
     * Reply as authorised staff or as requester.
     *
     * @param ticket $ticket Ticket.
     * @param context $context Context retained for API compatibility.
     * @param int|null $userid User ID.
     * @return bool
     */
    public static function can_reply(ticket $ticket, context $context, ?int $userid = null): bool {
        global $USER;
        $actual = self::ticket_context($ticket);
        if (!$actual || !self::eligible($userid)) {
            return false;
        }
        if (self::can_manage_ticket($ticket, $actual, $userid)) {
            return true;
        }
        if (has_capability("local/helpdesk:viewall", $actual, $userid)) {
            return false;
        }
        $userid = $userid ?? (int)$USER->id;
        return (int)$ticket->get_userid() === $userid && has_capability("local/helpdesk:view", $actual, $userid);
    }

    /**
     * Require management of the current ticket and optional destination category.
     *
     * @param ticket $ticket Ticket.
     * @param int|null $destination Destination category.
     * @param int|null $userid User ID.
     * @return void
     */
    public static function require_manage_ticket(ticket $ticket, ?int $destination = null, ?int $userid = null): void {
        $context = self::ticket_context($ticket);
        if (!$context || !self::can_manage_ticket($ticket, $context, $userid)
                || ($destination !== null && !self::can_manage_category($destination, $context, $userid))) {
            throw new \required_capability_exception(
                $context ?? context_system::instance(), "local/helpdesk:ticketmanage", "nopermissions", ""
            );
        }
    }
}
