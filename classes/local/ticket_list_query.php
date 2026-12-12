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
 * Server-side authorised ticket central queries.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * All ticket list facets, counts and pages share the same contextual ACL.
 */
final class ticket_list_query {
    /** @var string Fixed FROM clause. */
    private const FROM = " FROM {local_helpdesk_ticket} t LEFT JOIN {local_helpdesk_category} c ON c.id = t.categoryid";
    /** @var string Department of the operational routing or its category fallback. */
    private const DEPARTMENT = "COALESCE(NULLIF(t.departmentid, 0), c.departmentid)";
    /** @var ticket_list_acl Compiled context policy. */
    private ticket_list_acl $acl;
    /** @var int Viewer ID. */
    private int $userid;
    /** @var bool Staff list mode. */
    private bool $staff;
    /** @var profile_fields Profile data service. */
    private profile_fields $profiles;

    /**
     * Prepare a request-scoped authorised query.
     *
     * @param int $userid Current viewer.
     * @param bool $staff Staff list mode.
     * @param profile_fields $profiles Native profile service.
     */
    public function __construct(int $userid, bool $staff, profile_fields $profiles) {
        $this->acl = new ticket_list_acl($userid);
        $this->userid = $userid;
        $this->staff = $staff;
        $this->profiles = $profiles;
    }

    /**
     * Fetch all authorised facet IDs before applying the chosen filters.
     *
     * @return array
     */
    public function facets(): array {
        global $DB;
        [$scope, $params] = $this->acl->condition("facet");
        $fields = ["find_category" => "t.categoryid", "courseid" => "t.courseid", "find_user" => "t.userid"];
        if ($this->staff) {
            $fields += ["departmentid" => self::DEPARTMENT, "teamid" => "t.teamid", "assigneduserid" => "t.assigneduserid"];
        }
        [$manage, $manageparams] = $this->acl->condition("facetwrite", true);
        $result = [];
        foreach ($fields as $key => $column) {
            $operational = in_array($key, ["departmentid", "teamid", "assigneduserid"], true);
            $where = $operational ? $manage : $scope;
            $bound = $operational ? $manageparams : $params;
            $result[$key] = array_values(array_filter(array_map("intval", $DB->get_fieldset_sql(
                "SELECT DISTINCT {$column}" . self::FROM . " WHERE {$where}", $bound
            ))));
        }
        return $result;
    }

    /**
     * Identify only profile owners whose data the current staff member may see.
     *
     * @return array
     */
    public function profile_facets(): array {
        global $DB;
        if (!$this->staff || !$this->profiles->has_menu()) {
            return [];
        }
        [$scope, $params] = $this->acl->condition("profileview");
        [$manage, $bound] = $this->acl->condition("profilewrite", true);
        $ids = $DB->get_fieldset_sql("SELECT DISTINCT t.userid" . self::FROM
            . " WHERE {$scope} AND ({$manage} OR t.userid = :profileowner)", $params + $bound + ["profileowner" => $this->userid]);
        $this->profiles->preload($ids);
        $values = [];
        foreach ($ids as $id) {
            $values[(int)$id] = $this->profiles->for_user((int)$id);
        }
        return $values;
    }

    /**
     * Build bound combined filters, excluding the operational tab.
     *
     * @param array $filters Normalised filters.
     * @param array $profiles Visible profile values by owner ID.
     * @return array
     */
    private function where(array $filters, array $profiles): array {
        global $DB;
        [$scope, $params] = $this->acl->condition("listview");
        $where = [$scope];
        $columns = ["find_category" => "t.categoryid", "courseid" => "t.courseid", "find_user" => "t.userid",
            "departmentid" => self::DEPARTMENT, "teamid" => "t.teamid", "assigneduserid" => "t.assigneduserid",
            "find_priority" => "t.priority"];
        foreach ($columns as $key => $column) {
            if ($filters[$key]) {
                $where[] = "{$column} = :{$key}";
                $params[$key] = $filters[$key];
            }
        }
        if ($filters["find_status"] === "") {
            $where[] = "t.status NOT IN (:resolved, :closed)";
            $params += ["resolved" => ticket::STATUS_RESOLVED, "closed" => ticket::STATUS_CLOSED];
        } else if ($filters["find_status"] !== "all") {
            $where[] = "t.status = :filterstatus";
            $params["filterstatus"] = $filters["find_status"];
        }
        if ($filters["departmentid"] || $filters["teamid"] || $filters["assigneduserid"] || $filters["assignment"] !== "") {
            [$manage, $bound] = $this->acl->condition("operationalwrite", true);
            $where[] = $manage;
            $params += $bound;
        }
        if ($filters["assignment"] !== "") {
            $where[] = $filters["assignment"] === "assigned" ? "t.assigneduserid > 0"
                : "(t.assigneduserid IS NULL OR t.assigneduserid = 0)";
        }
        foreach (["created" => "t.createdat", "updated" => "t.updatedat"] as $key => $column) {
            if ($filters[$key . "from"]) {
                $where[] = "{$column} >= :{$key}from";
                $params[$key . "from"] = $filters[$key . "from"];
            }
            if ($filters[$key . "to"]) {
                $where[] = "{$column} < :{$key}to";
                $date = new \DateTimeImmutable("@" . $filters[$key . "to"]);
                $params[$key . "to"] = $date->setTimezone(\core_date::get_user_timezone_object())->modify("+1 day")->getTimestamp();
            }
        }
        if ($filters["search"] !== "") {
            $search = $filters["search"];
            $like = "%" . $DB->sql_like_escape($search) . "%";
            $conditions = [$DB->sql_like("t.subject", ":hdsubject", false), $DB->sql_like("t.description", ":hddesc", false)];
            $params += ["hdsubject" => $like, "hddesc" => $like];
            $number = ltrim($search, "#");
            if (ctype_digit($number) && strlen($number) <= 18) {
                $conditions[] = "t.idkey = :publickey";
                $params["publickey"] = (int)$number;
            }
            $where[] = "(" . implode(" OR ", $conditions) . ")";
        }
        if ($filters["profile_filter"] && !$this->profiles->matches([], $filters["profile_filter"])) {
            $ids = [];
            foreach ($profiles as $id => $values) {
                if ($this->profiles->matches($values, $filters["profile_filter"])) {
                    $ids[] = $id;
                }
            }
            [$sql, $bound] = ticket_list_acl::in("t.userid", $ids, "profilematch");
            [$manage, $extra] = $this->acl->condition("profilematchwrite", true);
            $where[] = $sql;
            $where[] = "({$manage} OR t.userid = :matchowner)";
            $params += $bound + $extra + ["matchowner" => $this->userid];
        }
        return [implode(" AND ", $where), $params];
    }

    /**
     * Return a tab predicate; tabs never expand the base ACL.
     *
     * @param string $tab Tab.
     * @return array
     */
    private function tab(string $tab): array {
        [$manage, $params] = $this->acl->condition("tabwrite", true);
        switch ($tab) {
            case "mine":
                return ["({$manage}) AND t.assigneduserid = :tabowner", $params + ["tabowner" => $this->userid]];
            case "unassigned":
                return ["({$manage}) AND (t.assigneduserid IS NULL OR t.assigneduserid = 0)", $params];
            case "departments":
                [$sql, $bound] = ticket_list_acl::in(self::DEPARTMENT, $this->acl->departments(), "tabdept");
                return ["({$manage}) AND {$sql}", $params + $bound];
            default:
                return ["1 = 1", []];
        }
    }

    /**
     * Count and fetch one page at the database, with stable ordering.
     *
     * @param array $filters Normalised filters.
     * @param int $page Zero-based page.
     * @param array $profiles Authorised profile facet values.
     * @return array
     */
    public function page(array $filters, int $page, array $profiles): array {
        global $DB;
        [$where, $params] = $this->where($filters, $profiles);
        $counts = [];
        $tabs = $this->staff ? ["all", "mine", "unassigned", "departments"] : ["all"];
        foreach ($tabs as $tab) {
            [$sql, $bound] = $this->tab($tab);
            $counts[$tab] = $DB->count_records_sql("SELECT COUNT(1)" . self::FROM . " WHERE {$where} AND {$sql}", $params + $bound);
        }
        $total = $counts[$filters["tab"]];
        $size = $filters["pagesize"];
        $page = min(max(0, $page), max(0, (int)ceil($total / $size) - 1));
        [$sql, $bound] = $this->tab($filters["tab"]);
        $rows = $DB->get_records_sql("SELECT t.*, " . self::DEPARTMENT . " AS effectivedepartment" . self::FROM
            . " WHERE {$where} AND {$sql} ORDER BY " . ticket_filters::order($filters["sort"]),
            $params + $bound, $page * $size, $size);
        // Separate read and management policies; never infer write access from a visible row.
        [$manage, $manageparams] = $this->acl->condition("rowmanage", true);
        $managed = [];
        if ($rows) {
            [$insql, $inparams] = ticket_list_acl::in("t.id", array_keys($rows), "pageids");
            $managed = array_map("intval", $DB->get_fieldset_sql("SELECT t.id" . self::FROM
                . " WHERE {$manage} AND {$insql}", $manageparams + $inparams));
        }
        return ["records" => $rows, "managed" => $managed, "total" => $total, "page" => $page, "counts" => $counts];
    }
}
