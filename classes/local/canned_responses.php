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
 * Scoped canned response management.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Personal and shared plain-text reply templates.
 */
final class canned_responses {
    /**
     * Require current staff authority.
     *
     * @return void
     */
    public static function require_staff(): void {
        $context = context_system::instance();
        if (!access::is_staff($context)) {
            throw new \required_capability_exception($context, "local/helpdesk:ticketassist", "nopermissions", "");
        }
    }

    /**
     * Check an active team membership, optionally requiring supervision.
     *
     * @param int $teamid Team.
     * @param bool $supervisor Require supervisor.
     * @return bool
     */
    private static function member(int $teamid, bool $supervisor = false): bool {
        global $DB, $USER;
        $sql = "SELECT m.id FROM {local_helpdesk_team_user} m
                  JOIN {local_helpdesk_team} t ON t.id = m.teamid
                  JOIN {local_helpdesk_department} d ON d.id = t.departmentid
                 WHERE m.teamid = :teamid AND m.userid = :userid AND m.active = 1 AND t.active = 1 AND d.active = 1";
        if ($supervisor) {
            $sql .= " AND m.supervisor = 1";
        }
        return $DB->record_exists_sql($sql, ["teamid" => $teamid, "userid" => $USER->id]);
    }

    /**
     * Determine whether the current actor may edit a response scope.
     *
     * @param string $scope Scope.
     * @param int $teamid Team.
     * @param int $owner Owner.
     * @return bool
     */
    public static function can_edit(string $scope, int $teamid, int $owner): bool {
        global $DB, $USER;
        $context = context_system::instance();
        if (!access::is_staff($context)) {
            return false;
        }
        if ($scope === "personal") {
            return $owner === (int)$USER->id && !$teamid;
        }
        if (!has_capability("local/helpdesk:cannedmanage", $context)) {
            return false;
        }
        if ($scope === "global") {
            return !$teamid && access::can_manage_all($context);
        }
        return $scope === "team" && $teamid > 0 && $DB->record_exists_sql(
            "SELECT t.id FROM {local_helpdesk_team} t JOIN {local_helpdesk_department} d ON d.id = t.departmentid
              WHERE t.id = :teamid AND t.active = 1 AND d.active = 1", ["teamid" => $teamid])
            && (self::member($teamid, true)
            || (access::can_manage_all($context) && has_capability("local/helpdesk:teammanage", $context)));
    }

    /**
     * Return active teams whose shared templates the current actor can manage.
     *
     * @return array
     */
    public static function editable_teams(): array {
        global $DB;
        $teams = $DB->get_records_sql("SELECT t.id, t.name FROM {local_helpdesk_team} t
            JOIN {local_helpdesk_department} d ON d.id = t.departmentid
            WHERE t.active = 1 AND d.active = 1 ORDER BY t.name, t.id");
        return array_values(array_filter($teams, static fn($team) => self::can_edit("team", (int)$team->id, 0)));
    }

    /**
     * List manageable records without exposing templates outside the actor's scope.
     *
     * @param string $search Search title.
     * @param int $page Page.
     * @return array
     */
    public static function listing(string $search = "", int $page = 0): array {
        global $DB, $USER;
        self::require_staff();
        $ids = array_column(self::editable_teams(), "id");
        $where = "(scope = :personal AND userid = :owner)";
        $params = ["personal" => "personal", "owner" => $USER->id];
        if (self::can_edit("global", 0, 0)) {
            $where .= " OR scope = :global";
            $params["global"] = "global";
        }
        if ($ids) {
            [$sql, $args] = $DB->get_in_or_equal($ids, SQL_PARAMS_NAMED, "team");
            $where .= " OR (scope = :teamscope AND teamid {$sql})";
            $params += $args + ["teamscope" => "team"];
        }
        $where = "(" . $where . ")";
        if ($search !== "") {
            $where .= " AND " . $DB->sql_like("name", ":search", false);
            $params["search"] = "%" . $DB->sql_like_escape($search) . "%";
        }
        $total = $DB->count_records_select("local_helpdesk_canned", $where, $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / 25) - 1));
        return ["records" => $DB->get_records_select("local_helpdesk_canned", $where, $params,
            "name, id", "*", $page * 25, 25), "total" => $total, "page" => $page];
    }

    /**
     * Get a template for editing, with an explicit scope check.
     *
     * @param int $id Template.
     * @return \stdClass
     */
    public static function get(int $id): \stdClass {
        global $DB;
        $record = $DB->get_record("local_helpdesk_canned", ["id" => $id]);
        if (!$record || !self::can_edit($record->scope, (int)$record->teamid, (int)$record->userid)) {
            throw new \moodle_exception("cannedunavailable", "local_helpdesk");
        }
        return $record;
    }

    /**
     * Revision fingerprint for confirmation.
     *
     * @param \stdClass $record Template.
     * @return string
     */
    public static function fingerprint(\stdClass $record): string {
        return hash("sha256", serialize($record));
    }

    /**
     * Save a template under the shared organisation lock.
     *
     * @param int $id Existing template or zero.
     * @param string $scope Scope.
     * @param int $teamid Team.
     * @param string $name Title.
     * @param string $body Plain text.
     * @param string $expected Revision.
     * @return int
     */
    public static function save(int $id, string $scope, int $teamid, string $name, string $body, string $expected = ""): int {
        global $DB, $USER;
        $name = trim(clean_param($name, PARAM_TEXT));
        $body = trim($body);
        if ($name === "" || \core_text::strlen($name) > 100 || $body === "" || \core_text::strlen($body) > 10000) {
            throw new \moodle_exception("cannedinvalid", "local_helpdesk");
        }
        response_variables::validate($body);
        $result = 0;
        ticket_lock::create(static function() use ($DB, $USER, $id, $scope, $teamid, $name, $body, $expected, &$result) {
            $record = $id ? self::get($id) : null;
            $owner = $record ? (int)$record->userid : (int)$USER->id;
            if (!self::can_edit($scope, $teamid, $owner)
                    || ($record && !hash_equals(self::fingerprint($record), $expected))) {
                throw new \moodle_exception("cannedunavailable", "local_helpdesk");
            }
            $data = (object)["userid" => $owner, "scope" => $scope, "teamid" => $teamid ?: null,
                "name" => $name, "body" => $body, "timemodified" => time()];
            if ($id) {
                $data->id = $id;
                $DB->update_record("local_helpdesk_canned", $data);
                $result = $id;
            } else {
                $data->timecreated = time();
                $result = (int)$DB->insert_record("local_helpdesk_canned", $data);
            }
        });
        return $result;
    }

    /**
     * Delete only an editable template of the confirmed revision.
     *
     * @param int $id Template.
     * @param string $expected Revision.
     * @return void
     */
    public static function delete(int $id, string $expected): void {
        global $DB;
        ticket_lock::create(static function() use ($DB, $id, $expected) {
            $record = self::get($id);
            if (!hash_equals(self::fingerprint($record), $expected)) {
                throw new \moodle_exception("cannedunavailable", "local_helpdesk");
            }
            $DB->delete_records("local_helpdesk_canned", ["id" => $id]);
        });
    }

    /**
     * Check use of a template in the real ticket scope.
     *
     * @param ticket $item Ticket.
     * @param \stdClass $record Template.
     * @return bool
     */
    private static function usable(ticket $item, \stdClass $record): bool {
        global $USER;
        $context = access::ticket_context($item);
        if (!$context || !access::can_manage_ticket($item, $context) || $item->has_closed()) {
            return false;
        }
        return $record->scope === "global" || ($record->scope === "personal" && (int)$record->userid === (int)$USER->id)
            || ($record->scope === "team" && $item->get_teamid() === (int)$record->teamid
                && self::member((int)$record->teamid));
    }

    /**
     * Return available response choices, bounded and searchable.
     *
     * @param ticket $item Ticket.
     * @param string $search Search.
     * @return array
     */
    public static function options(ticket $item, string $search = ""): array {
        global $DB, $USER;
        $context = access::ticket_context($item);
        if (!$context || !access::can_manage_ticket($item, $context) || $item->has_closed()) {
            return [];
        }
        $where = "(scope = :global OR (scope = :personal AND userid = :owner)";
        $params = ["global" => "global", "personal" => "personal", "owner" => $USER->id];
        if ($item->get_teamid() && self::member($item->get_teamid())) {
            $where .= " OR (scope = :teamscope AND teamid = :teamid)";
            $params += ["teamscope" => "team", "teamid" => $item->get_teamid()];
        }
        $where .= ")";
        if ($search !== "") {
            $where .= " AND " . $DB->sql_like("name", ":search", false);
            $params["search"] = "%" . $DB->sql_like_escape($search) . "%";
        }
        return array_values($DB->get_records_select(
            "local_helpdesk_canned", $where, $params, "name, id", "id, name, scope", 0, 100
        ));
    }

    /**
     * Resolve a selected response for human review, never send it.
     *
     * @param ticket $item Ticket.
     * @param int $id Template.
     * @return string
     */
    public static function draft(ticket $item, int $id): string {
        global $DB;
        $record = $DB->get_record("local_helpdesk_canned", ["id" => $id]);
        // A template never grants ticket access or changes a public reply into an internal note.
        if (!$record || !self::usable($item, $record)) {
            throw new \moodle_exception("cannedunavailable", "local_helpdesk");
        }
        return response_variables::expand($item, $record->body);
    }
}
