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
 * Eligible support agents and active workload.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Resolve eligible team members using the real ticket context.
 */
final class distribution_candidates {
    /**
     * Active ticket statuses counted for workload.
     *
     * @return array
     */
    public static function active_statuses(): array {
        return [ticket::STATUS_OPEN, ticket::STATUS_PROGRESS, ticket::STATUS_PENDING, ticket::STATUS_ONHOLD];
    }

    /**
     * Load the active teams connected to the ticket's category and department.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    public static function teams(ticket $item): array {
        global $DB;
        return $DB->get_records_sql(
            "SELECT t.*
               FROM {local_helpdesk_team} t
               JOIN {local_helpdesk_team_cat} tc ON tc.teamid = t.id
               JOIN {local_helpdesk_category} c ON c.id = tc.categoryid AND c.departmentid = t.departmentid
               JOIN {local_helpdesk_department} d ON d.id = t.departmentid
              WHERE c.id = :category AND t.active = 1 AND d.active = 1
           ORDER BY t.id",
            ["category" => $item->get_categoryid()]
        );
    }

    /**
     * Count active workload across teams, excluding the ticket being assigned.
     *
     * @param int $userid Agent.
     * @param int $exclude Ticket ID.
     * @return int
     */
    public static function workload(int $userid, int $exclude): int {
        global $DB;
        [$sql, $params] = $DB->get_in_or_equal(self::active_statuses(), SQL_PARAMS_NAMED, "loadstatus");
        return $DB->count_records_select("local_helpdesk_ticket",
            "assigneduserid = :agent AND id <> :exclude AND status {$sql}",
            $params + ["agent" => $userid, "exclude" => $exclude]);
    }

    /**
     * Check team membership, current ACL and configured capacity.
     *
     * @param ticket $item Ticket.
     * @param \stdClass $team Team.
     * @param int $userid Candidate.
     * @param int|null $load Optional precomputed workload.
     * @return bool
     */
    public static function eligible(ticket $item, \stdClass $team, int $userid, ?int $load = null): bool {
        global $DB;
        $context = access::ticket_context($item);
        if (!$context || !access::can_manage_category((int)$item->get_categoryid(), $context, $userid)
                || !$DB->record_exists("local_helpdesk_team_user", [
                    "teamid" => $team->id, "userid" => $userid, "active" => 1,
                ])) {
            return false;
        }
        $limit = (int)$team->distributionlimit;
        return !$limit || ($load ?? self::workload($userid, (int)$item->get_id())) < $limit;
    }

    /**
     * Resolve members and workloads in one query, then apply native capability checks.
     *
     * @param ticket $item Ticket.
     * @param \stdClass $team Team.
     * @return array
     */
    public static function listing(ticket $item, \stdClass $team): array {
        global $DB;
        [$sql, $params] = $DB->get_in_or_equal(self::active_statuses(), SQL_PARAMS_NAMED, "active");
        $rows = $DB->get_records_sql(
            "SELECT m.userid, COALESCE(w.workload, 0) AS workload, COALESCE(h.lastassignment, 0) AS lastassignment
               FROM {local_helpdesk_team_user} m
          LEFT JOIN (SELECT assigneduserid, COUNT(1) AS workload
                       FROM {local_helpdesk_ticket}
                      WHERE status {$sql} AND id <> :exclude
                   GROUP BY assigneduserid) w ON w.assigneduserid = m.userid
          LEFT JOIN (SELECT newuserid, MAX(id) AS lastassignment
                       FROM {local_helpdesk_ticket_history}
                      WHERE action = :routing AND newuserid IS NOT NULL
                   GROUP BY newuserid) h ON h.newuserid = m.userid
              WHERE m.teamid = :teamid AND m.active = 1
           ORDER BY m.userid",
            $params + ["exclude" => (int)$item->get_id(), "routing" => "routing", "teamid" => $team->id]
        );
        foreach ($rows as $row) {
            $row->eligible = self::eligible($item, $team, (int)$row->userid, (int)$row->workload);
        }
        return array_values($rows);
    }
}
