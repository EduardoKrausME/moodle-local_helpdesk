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
 * Team management service.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use core\lock\lock_config;
use core_text;
use moodle_exception;
use stdClass;

/**
 * Organise teams without granting roles or changing ticket routing.
 */
final class team_service {
    /**
     * Require global team administration.
     *
     * @return void
     */
    public static function require_manage(): void {
        require_capability("local/helpdesk:teammanage", context_system::instance());
    }

    /**
     * Retrieve a team, including the parent department status.
     *
     * @param int $id Team ID.
     * @return stdClass
     */
    public function get(int $id): stdClass {
        global $DB;
        self::require_manage();
        return $DB->get_record_sql(
            "SELECT t.*, d.name AS departmentname, d.active AS departmentactive
               FROM {local_helpdesk_team} t
               JOIN {local_helpdesk_department} d ON d.id = t.departmentid
              WHERE t.id = :id",
            ["id" => $id],
            MUST_EXIST
        );
    }

    /**
     * List departments for filtering and team creation.
     *
     * @return array
     */
    public function departments(): array {
        global $DB;
        self::require_manage();
        return $DB->get_records("local_helpdesk_department", null, "sortorder, name, id", "id, name, active");
    }

    /**
     * Search teams with stable, bounded pagination.
     *
     * @param string $search Name search.
     * @param int $departmentid Filter or zero.
     * @param int $page Zero-based page.
     * @return array
     */
    public function listing(string $search, int $departmentid, int $page): array {
        global $DB;
        self::require_manage();
        $conditions = ["1 = 1"];
        $params = [];
        if ($search !== "") {
            $conditions[] = $DB->sql_like("t.name", ":search", false);
            $params["search"] = "%" . $DB->sql_like_escape($search) . "%";
        }
        if ($departmentid) {
            $conditions[] = "t.departmentid = :departmentid";
            $params["departmentid"] = $departmentid;
        }
        $from = " FROM {local_helpdesk_team} t
                  JOIN {local_helpdesk_department} d ON d.id = t.departmentid
                 WHERE " . implode(" AND ", $conditions);
        $total = $DB->count_records_sql("SELECT COUNT(1)" . $from, $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / 25) - 1));
        $sql = "SELECT t.*, d.name AS departmentname, d.active AS departmentactive,
                       (SELECT COUNT(1) FROM {local_helpdesk_team_user} m
                         WHERE m.teamid = t.id AND m.active = 1) AS membercount,
                       (SELECT COUNT(1) FROM {local_helpdesk_team_cat} c
                         WHERE c.teamid = t.id) AS categorycount"
            . $from . " ORDER BY d.sortorder, d.id, t.sortorder, t.name, t.id";
        return ["records" => $DB->get_records_sql($sql, $params, $page * 25, 25), "page" => $page, "total" => $total];
    }

    /**
     * Fingerprint a team, including parent availability.
     *
     * @param stdClass $team Current record.
     * @return string
     */
    public function fingerprint(stdClass $team): string {
        return hash("sha256", serialize([
            (int)$team->id, (int)$team->departmentid, $team->name, $team->description,
            (int)$team->active, (int)$team->sortorder, (int)$team->timemodified, (int)$team->departmentactive,
            $team->distributionmode, (int)$team->distributionlimit,
        ]));
    }

    /**
     * Serialise team and department mutations with the existing department lock.
     *
     * @param callable $callback Mutation.
     * @return mixed
     */
    private function mutate(callable $callback) {
        global $DB;
        self::require_manage();
        $factory = lock_config::get_lock_factory("local_helpdesk_department");
        $lock = $factory->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $result = $callback();
                $transaction->allow_commit();
                return $result;
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Reject additions to an unavailable team.
     *
     * @param stdClass $team Team.
     * @return void
     */
    private function require_active(stdClass $team): void {
        if (!$team->active || !$team->departmentactive) {
            throw new moodle_exception("teaminactiveerror", "local_helpdesk");
        }
    }

    /**
     * Create or update a team; its department is immutable.
     *
     * @param int $id Zero for create.
     * @param int $departmentid Department ID.
     * @param string $name Team name.
     * @param string $description Plain text.
     * @param int $sortorder Sort order.
     * @param string $expected Fingerprint for edits.
     * @return int
     */
    public function save(int $id, int $departmentid, string $name, string $description, int $sortorder,
            string $expected = ""): int {
        global $DB;
        self::require_manage();
        $name = trim($name);
        if ($id < 0 || $departmentid <= 0 || $name === "" || core_text::strlen($name) > 255
                || $sortorder < 0 || $sortorder > 2147483647) {
            throw new moodle_exception("departmentinvalid", "local_helpdesk");
        }
        return $this->mutate(function() use ($DB, $id, $departmentid, $name, $description, $sortorder, $expected) {
            $department = $DB->get_record("local_helpdesk_department", ["id" => $departmentid], "*", MUST_EXIST);
            if ($id) {
                $team = $this->get($id);
                if ((int)$team->departmentid !== $departmentid || !hash_equals($this->fingerprint($team), $expected)) {
                    throw new moodle_exception("departmentstale", "local_helpdesk");
                }
            } else if (!$department->active) {
                throw new moodle_exception("departmentinactiveerror", "local_helpdesk");
            }
            $siblings = $DB->get_records("local_helpdesk_team", ["departmentid" => $departmentid], "", "id, name");
            foreach ($siblings as $sibling) {
                if ((int)$sibling->id !== $id && core_text::strtolower($sibling->name) === core_text::strtolower($name)) {
                    throw new moodle_exception("teamduplicate", "local_helpdesk");
                }
            }
            $record = (object)[
                "departmentid" => $departmentid, "name" => $name, "description" => $description,
                "sortorder" => $sortorder, "timemodified" => time(),
            ];
            if ($id) {
                $record->id = $id;
                $DB->update_record("local_helpdesk_team", $record);
                $this->event(\local_helpdesk\event\team_updated::class, $id);
            } else {
                $record->active = 1;
                $record->timecreated = $record->timemodified;
                $id = $DB->insert_record("local_helpdesk_team", $record);
                $this->event(\local_helpdesk\event\team_created::class, $id);
            }
            return (int)$id;
        });
    }

    /**
     * Activate or deactivate a team without deleting links.
     *
     * @param int $id Team ID.
     * @param bool $active Desired state.
     * @param string $expected Fingerprint.
     * @return void
     */
    public function set_active(int $id, bool $active, string $expected): void {
        global $DB;
        $this->mutate(function() use ($DB, $id, $active, $expected) {
            $team = $this->get($id);
            if (!hash_equals($this->fingerprint($team), $expected)) {
                throw new moodle_exception("departmentstale", "local_helpdesk");
            }
            if ($active && !$team->departmentactive) {
                throw new moodle_exception("departmentinactiveerror", "local_helpdesk");
            }
            if ((bool)$team->active !== $active) {
                $DB->update_record("local_helpdesk_team", (object)[
                    "id" => $id, "active" => (int)$active, "timemodified" => time(),
                ]);
                $this->event($active ? \local_helpdesk\event\team_activated::class
                    : \local_helpdesk\event\team_deactivated::class, $id);
            }
        });
    }

    /**
     * Add or reactivate selected users atomically.
     *
     * @param int $id Team ID.
     * @param array $userids User IDs.
     * @return void
     */
    public function add_members(int $id, array $userids): void {
        global $DB;
        $this->mutate(function() use ($DB, $id, $userids) {
            $team = $this->get($id);
            $this->require_active($team);
            foreach (array_unique($userids) as $userid) {
                $userid = (int)$userid;
                $user = $DB->get_record("user", ["id" => $userid], "id, deleted, suspended, confirmed", MUST_EXIST);
                if ($user->deleted || $user->suspended || !$user->confirmed || isguestuser($userid)) {
                    throw new moodle_exception("teaminvaliduser", "local_helpdesk");
                }
                $link = $DB->get_record("local_helpdesk_team_user", ["teamid" => $id, "userid" => $userid]);
                if ($link && $link->active) {
                    continue;
                }
                if ($link) {
                    $link->active = 1;
                    $link->timemodified = time();
                    $DB->update_record("local_helpdesk_team_user", $link);
                } else {
                    $DB->insert_record("local_helpdesk_team_user", (object)[
                        "teamid" => $id, "userid" => $userid, "active" => 1,
                        "timecreated" => time(), "timemodified" => time(),
                    ]);
                }
                $this->event(\local_helpdesk\event\team_member_added::class, $id, [], $userid);
            }
        });
    }

    /**
     * Deactivate a membership without affecting Moodle roles.
     *
     * @param int $id Team ID.
     * @param int $userid User ID.
     * @return void
     */
    public function remove_member(int $id, int $userid): void {
        global $DB;
        $this->mutate(function() use ($DB, $id, $userid) {
            $this->get($id);
            $link = $DB->get_record("local_helpdesk_team_user", ["teamid" => $id, "userid" => $userid], "*", MUST_EXIST);
            if ($link->active) {
                $link->active = 0;
                $link->timemodified = time();
                $DB->update_record("local_helpdesk_team_user", $link);
                $this->event(\local_helpdesk\event\team_member_removed::class, $id, [], $userid);
            }
        });
    }

    /**
     * List memberships using Moodle identity fields, including inactive memberships.
     *
     * @param int $id Team ID.
     * @param int $page Zero-based page.
     * @return array
     */
    public function members(int $id, int $page): array {
        global $DB;
        $this->get($id);
        $total = $DB->count_records("local_helpdesk_team_user", ["teamid" => $id]);
        $page = min(max(0, $page), max(0, (int)ceil($total / 25) - 1));
        $records = $DB->get_records_sql(
            "SELECT m.id, m.userid, m.active, u.firstname, u.lastname, u.suspended, u.deleted,
                    u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename
               FROM {local_helpdesk_team_user} m
               JOIN {user} u ON u.id = m.userid
              WHERE m.teamid = :teamid
           ORDER BY m.active DESC, u.lastname, u.firstname, m.id",
            ["teamid" => $id], $page * 25, 25
        );
        return ["records" => $records, "total" => $total, "page" => $page];
    }

    /**
     * List categories belonging to the team department and their link status.
     *
     * @param int $id Team ID.
     * @param string $search Name search.
     * @param int $page Zero-based page.
     * @return array
     */
    public function categories(int $id, string $search, int $page): array {
        global $DB;
        $team = $this->get($id);
        $params = ["departmentid" => $team->departmentid];
        $where = " WHERE c.departmentid = :departmentid";
        if ($search !== "") {
            $where .= " AND " . $DB->sql_like("c.name", ":search", false);
            $params["search"] = "%" . $DB->sql_like_escape($search) . "%";
        }
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {local_helpdesk_category} c" . $where, $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / 25) - 1));
        $params["teamid"] = $id;
        $records = $DB->get_records_sql(
            "SELECT c.id, c.name, tc.id AS linkid
               FROM {local_helpdesk_category} c
          LEFT JOIN {local_helpdesk_team_cat} tc ON tc.categoryid = c.id AND tc.teamid = :teamid"
            . $where . " ORDER BY c.name, c.id",
            $params, $page * 25, 25
        );
        return ["records" => $records, "total" => $total, "page" => $page];
    }

    /**
     * Link or unlink a category without changing the legacy category recipients.
     *
     * @param int $id Team ID.
     * @param int $categoryid Category ID.
     * @param bool $linked Desired link state.
     * @return void
     */
    public function set_category(int $id, int $categoryid, bool $linked): void {
        global $DB;
        $this->mutate(function() use ($DB, $id, $categoryid, $linked) {
            $team = $this->get($id);
            $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
            if ((int)$category->departmentid !== (int)$team->departmentid) {
                throw new moodle_exception("teamcategorydepartment", "local_helpdesk");
            }
            $params = ["teamid" => $id, "categoryid" => $categoryid];
            $exists = $DB->record_exists("local_helpdesk_team_cat", $params);
            if ($linked && !$exists) {
                $this->require_active($team);
                $DB->insert_record("local_helpdesk_team_cat", (object)($params + ["timecreated" => time()]));
                $this->event(\local_helpdesk\event\team_category_linked::class, $id, ["categoryid" => $categoryid]);
            } else if (!$linked && $exists) {
                if ($DB->record_exists("local_helpdesk_ticket", $params)) {
                    throw new moodle_exception("workflowroutinglinked", "local_helpdesk");
                }
                $DB->delete_records("local_helpdesk_team_cat", $params);
                $this->event(\local_helpdesk\event\team_category_unlinked::class, $id, ["categoryid" => $categoryid]);
            }
        });
    }

    /**
     * Record an administrative action with only necessary identifiers.
     *
     * @param string $class Event class.
     * @param int $id Team ID.
     * @param array $other Event metadata.
     * @param int|null $userid Related user.
     * @return void
     */
    private function event(string $class, int $id, array $other = [], ?int $userid = null): void {
        $data = ["context" => context_system::instance(), "objectid" => $id, "other" => $other];
        if ($userid !== null) {
            $data["relateduserid"] = $userid;
        }
        $class::create($data)->trigger();
    }
}
