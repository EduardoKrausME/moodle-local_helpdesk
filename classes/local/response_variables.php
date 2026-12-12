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
 * Controlled canned response variables.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Expand a fixed set of text variables, never executable templates.
 */
final class response_variables {
    /**
     * Supported variable names.
     *
     * @return array
     */
    public static function names(): array {
        return ["requester.firstname", "ticket.idkey", "ticket.subject", "ticket.status",
            "agent.firstname", "team.name", "department.name"];
    }

    /**
     * Validate variable syntax without evaluating arbitrary template expressions.
     *
     * @param string $body Plain text.
     * @return void
     */
    public static function validate(string $body): void {
        $remaining = preg_replace_callback("/(?<!\{)\{\{([^{}]+)\}\}(?!\})/u", static function($match) {
            if (!in_array($match[1], self::names(), true)) {
                throw new \moodle_exception("cannedinvalidvariable", "local_helpdesk");
            }
            return "";
        }, $body);
        if ($remaining === null || strpos($remaining, "{{") !== false || strpos($remaining, "}}") !== false) {
            throw new \moodle_exception("cannedinvalidvariable", "local_helpdesk");
        }
    }

    /**
     * Expand only after checking current ticket management permission, then escape as HTML.
     *
     * @param ticket $item Ticket.
     * @param string $body Plain text.
     * @return string
     */
    public static function expand(ticket $item, string $body): string {
        global $DB, $USER;
        access::require_manage_ticket($item);
        self::validate($body);
        $owner = $DB->get_record("user", ["id" => $item->get_userid(), "deleted" => 0], "id, firstname");
        $category = $DB->get_record("local_helpdesk_category", ["id" => $item->get_categoryid()], "id, departmentid");
        $departmentid = $item->get_departmentid() ?: (int)($category->departmentid ?? 0);
        $values = [
            "requester.firstname" => $owner->firstname ?? "",
            "ticket.idkey" => (string)$item->get_idkey(),
            "ticket.subject" => $item->get_subject(),
            "ticket.status" => $item->get_status_translated(),
            "agent.firstname" => $USER->firstname,
            "team.name" => $item->get_teamid() ? $DB->get_field("local_helpdesk_team", "name",
                ["id" => $item->get_teamid()]) : "",
            "department.name" => $departmentid ? $DB->get_field("local_helpdesk_department", "name",
                ["id" => $departmentid]) : "",
        ];
        $expanded = preg_replace_callback("/\{\{([^{}]+)\}\}/u", static fn($match) => (string)$values[$match[1]], $body);
        return nl2br(s($expanded), false);
    }
}
