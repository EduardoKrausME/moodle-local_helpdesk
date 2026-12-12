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
 * Scoped ticket queries and aggregates.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context;
use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Prefilter candidates and enforce real-context authorisation before disclosure.
 */
final class ticket_query {
    /**
     * Create a server-side list query without changing the integration contracts.
     *
     * @param int $userid Viewer.
     * @param bool $staff Staff list mode.
     * @param profile_fields $profiles Native profile data service.
     * @return ticket_list_query
     */
    public static function central(int $userid, bool $staff, profile_fields $profiles): ticket_list_query {
        return new ticket_list_query($userid, $staff, $profiles);
    }

    /**
     * Return SQL condition and bound parameters.
     *
     * @param context $context List context.
     * @param int $userid User ID.
     * @param bool $manageonly Limit to staff operations.
     * @param string $alias Fixed SQL alias or empty.
     * @return array
     */
    public static function condition(context $context, int $userid, bool $manageonly = false, string $alias = ""): array {
        global $DB;
        if (!access::eligible($userid)) {
            return ["1 = 0", []];
        }
        if (access::can_manage_all($context, $userid) || (!$manageonly && access::can_view_all($context, $userid))) {
            return ["1 = 1", []];
        }
        $prefix = $alias === "" ? "" : "{$alias}.";
        $conditions = [];
        $params = [];
        if (!$manageonly) {
            $conditions[] = "{$prefix}userid = :hdowner";
            $params["hdowner"] = $userid;
        }
        if (access::has_scoped_access($context, $userid)) {
            $ids = staff_scope::category_ids($userid);
            if ($ids) {
                [$insql, $inparams] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, "hdcategory");
                $conditions[] = "{$prefix}categoryid {$insql}";
                $params += $inparams;
            }
        }
        return [$conditions ? "(" . implode(" OR ", $conditions) . ")" : "1 = 0", $params];
    }

    /**
     * Enforce actual ticket contexts on every result.
     *
     * @param array $tickets Ticket models.
     * @param context $context List context.
     * @param int $userid User ID.
     * @param bool $manageonly Limit to staff operations.
     * @return array
     */
    public static function filter(array $tickets, context $context, int $userid, bool $manageonly = false): array {
        return array_filter($tickets, static function(ticket $ticket) use ($context, $userid, $manageonly): bool {
            return $manageonly ? access::can_manage_ticket($ticket, $context, $userid)
                : access::can_view_ticket($ticket, $context, $userid);
        });
    }

    /**
     * Count only manageable tickets, without returning other departments' totals.
     *
     * @param context $context Context.
     * @param int $userid User ID.
     * @param int $courseid Optional course filter.
     * @return array
     */
    public static function statistics(context $context, int $userid, int $courseid = 0): array {
        global $DB;
        $acl = new ticket_list_acl($userid);
        [$where, $params] = $acl->condition("stat", true);
        if ($courseid) {
            $where .= " AND t.courseid = :hdcourse";
            $params["hdcourse"] = $courseid;
        }
        $counts = ["total" => 0, "by_status" => [], "by_priority" => [], "urgent_open" => 0];
        $records = $DB->get_recordset_sql("SELECT t.status, t.priority, COUNT(1) AS total
              FROM {local_helpdesk_ticket} t WHERE {$where} GROUP BY t.status, t.priority", $params);
        foreach ($records as $record) {
            $total = (int)$record->total;
            $counts["total"] += $total;
            $counts["by_status"][$record->status] = ($counts["by_status"][$record->status] ?? 0) + $total;
            $counts["by_priority"][$record->priority] = ($counts["by_priority"][$record->priority] ?? 0) + $total;
            if (!in_array($record->status, ["closed", "resolved"], true)
                    && in_array($record->priority, ["urgent", "high"], true)) {
                $counts["urgent_open"] += $total;
            }
        }
        $records->close();
        return $counts;
    }
}
