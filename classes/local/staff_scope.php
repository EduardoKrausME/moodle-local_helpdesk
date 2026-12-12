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
 * Organisational support scope.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

/**
 * Resolve active category grants without granting any native capability.
 */
final class staff_scope {
    /**
     * Return categories from legacy, team and department relationships.
     *
     * @param int $userid User ID.
     * @return int[]
     */
    public static function category_ids(int $userid): array {
        global $DB;
        $sql = "SELECT DISTINCT c.id
                  FROM {local_helpdesk_category} c
             LEFT JOIN {local_helpdesk_department} d ON d.id = c.departmentid
                 WHERE (c.departmentid IS NULL OR d.active = 1)
                   AND (EXISTS (
                            SELECT 1 FROM {local_helpdesk_category_user} cu
                             WHERE cu.categoryid = c.id AND cu.userid = :legacyuser
                        ) OR EXISTS (
                            SELECT 1 FROM {local_helpdesk_team_cat} tc
                              JOIN {local_helpdesk_team} t ON t.id = tc.teamid
                              JOIN {local_helpdesk_team_user} m ON m.teamid = t.id
                             WHERE tc.categoryid = c.id AND t.departmentid = c.departmentid
                               AND t.active = 1 AND m.active = 1 AND m.userid = :teamuser
                        ) OR EXISTS (
                            SELECT 1 FROM {local_helpdesk_dept_user} du
                             WHERE du.departmentid = c.departmentid AND du.active = 1 AND du.userid = :deptuser
                        ))";
        return array_map("intval", $DB->get_fieldset_sql($sql, [
            "legacyuser" => $userid, "teamuser" => $userid, "deptuser" => $userid,
        ]));
    }
}
