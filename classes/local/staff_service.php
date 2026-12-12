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
 * Administration of Helpdesk agents and supervisors.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use core\lock\lock_config;
use local_helpdesk\access;
use moodle_exception;

/**
 * Manage staff designations and explicit role changes.
 */
final class staff_service {
    /**
     * Require global staff-administration authority.
     *
     * @return void
     */
    public static function require_manage(): void {
        require_capability("local/helpdesk:agentmanage", context_system::instance());
    }

    /**
     * Search Moodle users. Empty search lists existing Helpdesk organisational users.
     *
     * @param string $search Name or username.
     * @param int $page Page.
     * @return array
     */
    public function listing(string $search, int $page): array {
        global $DB;
        self::require_manage();
        $params = ["guestid" => (int)$DB->get_field("user", "id", ["username" => "guest"])];
        $where = " WHERE u.deleted = 0 AND u.id <> :guestid";
        if ($search !== "") {
            $like = "%" . $DB->sql_like_escape($search) . "%";
            $where .= " AND (" . $DB->sql_like("u.firstname", ":first", false) . " OR "
                . $DB->sql_like("u.lastname", ":last", false) . " OR "
                . $DB->sql_like("u.username", ":username", false) . ")";
            $params += ["first" => $like, "last" => $like, "username" => $like];
        } else {
            $where .= " AND (EXISTS (SELECT 1 FROM {local_helpdesk_category_user} cu WHERE cu.userid = u.id)
                OR EXISTS (SELECT 1 FROM {local_helpdesk_team_user} tu WHERE tu.userid = u.id)
                OR EXISTS (SELECT 1 FROM {local_helpdesk_dept_user} du WHERE du.userid = u.id)
                OR EXISTS (SELECT 1 FROM {role_assignments} ra WHERE ra.userid = u.id
                    AND ra.roleid = :roleid AND ra.contextid = :contextid AND ra.component = :component)
                OR EXISTS (SELECT 1 FROM {role_assignments} ra
                    JOIN {role_capabilities} rc ON rc.roleid = ra.roleid AND rc.contextid = ra.contextid
                    WHERE ra.userid = u.id AND ra.contextid = :globalcontext
                      AND rc.permission = :allowed AND rc.capability IN (:globalwrite, :globalread)))";
            $params += ["roleid" => (int)get_config("local_helpdesk", "scopedroleid"),
                "contextid" => context_system::instance()->id, "component" => "local_helpdesk",
                "globalcontext" => context_system::instance()->id, "allowed" => CAP_ALLOW,
                "globalwrite" => "local/helpdesk:ticketmanage", "globalread" => "local/helpdesk:viewall"];
        }
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {user} u" . $where, $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / 25) - 1));
        $users = $DB->get_records_sql(
            "SELECT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename,
                    u.alternatename, u.username, u.suspended
               FROM {user} u" . $where . " ORDER BY u.lastname, u.firstname, u.id", $params, $page * 25, 25
        );
        return ["records" => $users, "total" => $total, "page" => $page];
    }

    /**
     * Load actual organisational relationships for review.
     *
     * @param int $userid User ID.
     * @return array
     */
    public function detail(int $userid): array {
        global $DB;
        self::require_manage();
        $user = $DB->get_record("user", ["id" => $userid, "deleted" => 0], "*", MUST_EXIST);
        $teams = $DB->get_records_sql(
            "SELECT m.id, m.teamid, m.supervisor, m.active, t.name, d.name AS departmentname,
                    t.active AS teamactive, d.active AS departmentactive
               FROM {local_helpdesk_team_user} m
               JOIN {local_helpdesk_team} t ON t.id = m.teamid
               JOIN {local_helpdesk_department} d ON d.id = t.departmentid
              WHERE m.userid = :userid ORDER BY d.name, t.name, m.id", ["userid" => $userid]
        );
        $departments = $DB->get_records_sql(
            "SELECT d.id, d.name, d.active, m.active AS manageractive
               FROM {local_helpdesk_department} d
          LEFT JOIN {local_helpdesk_dept_user} m ON m.departmentid = d.id AND m.userid = :userid
           ORDER BY d.sortorder, d.name, d.id", ["userid" => $userid]
        );
        $categoryids = staff_scope::category_ids($userid);
        $categories = $categoryids ? $DB->get_records_list("local_helpdesk_category", "id", $categoryids, "name", "id, name") : [];
        return ["user" => $user, "teams" => $teams, "departments" => $departments, "categories" => $categories,
            "preview" => staff_roles::preview($userid)];
    }

    /**
     * Perform an explicit change under the common organisational lock.
     *
     * @param int $userid User ID.
     * @param string $action Action.
     * @param int $scopeid Team or department ID.
     * @param string $expected Migration preview fingerprint.
     * @return void
     */
    public function change(int $userid, string $action, int $scopeid = 0, string $expected = ""): void {
        global $DB;
        self::require_manage();
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->get_record("user", ["id" => $userid, "deleted" => 0], "id", MUST_EXIST);
                switch ($action) {
                    case "enable":
                    case "disable":
                        staff_roles::set_active($userid, $action === "enable");
                        break;
                    case "migrate":
                        staff_roles::migrate($userid, $expected);
                        break;
                    case "supervise":
                    case "unsupervise":
                        $this->supervisor($userid, $scopeid, $action === "supervise");
                        break;
                    case "manage":
                    case "unmanage":
                        $this->manager($userid, $scopeid, $action === "manage");
                        break;
                    default:
                        throw new moodle_exception("departmentinvalid", "local_helpdesk");
                }
                \local_helpdesk\event\staff_changed::create([
                    "context" => context_system::instance(), "relateduserid" => $userid,
                    "other" => ["action" => $action, "scopeid" => $scopeid],
                ])->trigger();
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Designate an existing member as team supervisor.
     *
     * @param int $userid User ID.
     * @param int $teamid Team ID.
     * @param bool $active Desired designation.
     * @return void
     */
    private function supervisor(int $userid, int $teamid, bool $active): void {
        global $DB;
        $link = $DB->get_record("local_helpdesk_team_user", ["userid" => $userid, "teamid" => $teamid], "*", MUST_EXIST);
        $team = $DB->get_record("local_helpdesk_team", ["id" => $teamid], "*", MUST_EXIST);
        $department = $DB->get_record("local_helpdesk_department", ["id" => $team->departmentid], "*", MUST_EXIST);
        if ($active && (!$link->active || !$team->active || !$department->active || !access::eligible($userid))) {
            throw new moodle_exception("teaminactiveerror", "local_helpdesk");
        }
        $DB->update_record("local_helpdesk_team_user", (object)[
            "id" => $link->id, "supervisor" => (int)$active, "timemodified" => time(),
        ]);
    }

    /**
     * Grant or deactivate an explicit department manager relationship.
     *
     * @param int $userid User ID.
     * @param int $departmentid Department ID.
     * @param bool $active Desired relationship.
     * @return void
     */
    private function manager(int $userid, int $departmentid, bool $active): void {
        global $DB;
        $department = $DB->get_record("local_helpdesk_department", ["id" => $departmentid], "*", MUST_EXIST);
        if ($active && (!$department->active || !access::eligible($userid))) {
            throw new moodle_exception("departmentinactiveerror", "local_helpdesk");
        }
        $record = $DB->get_record("local_helpdesk_dept_user", ["userid" => $userid, "departmentid" => $departmentid]);
        if ($record) {
            $DB->update_record("local_helpdesk_dept_user", (object)[
                "id" => $record->id, "active" => (int)$active, "timemodified" => time(),
            ]);
        } else if ($active) {
            $DB->insert_record("local_helpdesk_dept_user", (object)[
                "userid" => $userid, "departmentid" => $departmentid, "active" => 1,
                "timecreated" => time(), "timemodified" => time(),
            ]);
        }
    }
}
