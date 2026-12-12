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
 * Helpdesk workflow page.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context;
use local_helpdesk\access;
use local_helpdesk\model\ticket;
use moodle_url;

/**
 * Manual assignment and transfer preview, reopening and staff history.
 */
final class workflow_page {
    /**
     * Render an authorised workflow page or process its explicit POST action.
     *
     * @param ticket $item Ticket.
     * @return void
     */
    public function display(ticket $item): void {
        global $OUTPUT, $USER;
        $context = access::ticket_context($item);
        $staff = access::can_manage_ticket($item, $context);
        $terminal = in_array($item->get_status(), [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true);
        $reopen = $terminal && access::can_reply($item, $context);
        if (!$staff && !$reopen) {
            throw new \required_capability_exception($context, "local/helpdesk:ticketmanage", "nopermissions", "");
        }
        $returntoken = central_return::request();
        $returnurl = central_return::ticket_url((int)$item->get_idkey(), $returntoken);
        if (data_submitted()) {
            require_sesskey();
            $action = required_param("action", PARAM_ALPHA);
            $expected = required_param("expected", PARAM_ALPHANUM);
            $reason = optional_param("reason", "", PARAM_TEXT);
            if ($action === "assign" && $staff) {
                ticket_assignment::assign((int)$item->get_id(), required_param("categoryid", PARAM_INT),
                    required_param("teamid", PARAM_INT), required_param("assigneduserid", PARAM_INT), $expected, $reason);
            } else if ($action === "status" && $staff && !$item->has_closed()) {
                ticket_workflow::transition((int)$item->get_id(), required_param("status", PARAM_ALPHA), $reason,
                    (int)$USER->id, $expected);
            } else if ($action === "clear" && $staff) {
                ticket_assignment::assign((int)$item->get_id(), (int)$item->get_categoryid(), 0, 0, $expected, $reason);
            } else if ($action === "reopen" && $reopen) {
                ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_PROGRESS, $reason, (int)$USER->id, $expected);
            } else {
                throw new \moodle_exception("workflowinvalidaction", "local_helpdesk");
            }
            redirect($returnurl, get_string("workflowsaved", "local_helpdesk"));
        }
        $url = new moodle_url("/local/helpdesk/workflow.php", ["id" => $item->get_idkey(), "central" => $returntoken]);
        $data = [
            "url" => $url->out(true), "returnurl" => $returnurl->out(true), "central" => $returntoken,
            "id" => $item->get_idkey(), "subject" => $item->get_subject(), "sesskey" => sesskey(),
            "expected" => ticket_history::fingerprint($item), "canreopen" => $reopen, "staff" => $staff,
            "canassign" => $staff && !$item->has_closed(),
            "canchangestatus" => $staff && !$item->has_closed(),
            "statusoptions" => $staff ? ticket_workflow::options($item) : [],
            "canclear" => $staff && $item->has_closed()
                && ($item->get_departmentid() || $item->get_teamid() || $item->get_assigneduserid()),
        ];
        if ($data["canassign"]) {
            $data += $this->routing($item, $context);
        }
        if ($staff) {
            $data += $this->history($item, $url);
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/workflow", $data);
        \local_helpdesk\output\page::finish();
    }

    /**
     * Prepare allowed destinations, then eligible agents for the chosen category and team.
     *
     * @param ticket $item Ticket.
     * @param context $context Actual ticket context.
     * @return array
     */
    private function routing(ticket $item, context $context): array {
        global $DB;
        $categoryid = optional_param("categoryid", (int)$item->get_categoryid(), PARAM_INT);
        access::require_manage_ticket($item, $categoryid);
        $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
        $departmentid = (int)$category->departmentid;
        $categories = [];
        foreach ($DB->get_records("local_helpdesk_category", [], "name, id", "id, name") as $candidate) {
            if (access::can_manage_category((int)$candidate->id, $context)) {
                $categories[] = ["id" => $candidate->id, "name" => $candidate->name, "selected" => $candidate->id == $categoryid];
            }
        }
        $teams = $DB->get_records_sql("SELECT t.id, t.name
               FROM {local_helpdesk_team} t
               JOIN {local_helpdesk_team_cat} tc ON tc.teamid = t.id
               JOIN {local_helpdesk_department} d ON d.id = t.departmentid
              WHERE tc.categoryid = :categoryid AND t.departmentid = :departmentid AND t.active = 1 AND d.active = 1
           ORDER BY t.name, t.id", ["categoryid" => $categoryid, "departmentid" => $departmentid]);
        $teamid = optional_param("teamid", $categoryid === (int)$item->get_categoryid() ? $item->get_teamid() : 0, PARAM_INT);
        if (!isset($teams[$teamid])) {
            $teamid = 0;
        }
        $teamoptions = [];
        foreach ($teams as $team) {
            $teamoptions[] = ["id" => $team->id, "name" => $team->name, "selected" => $team->id == $teamid];
        }
        $search = trim(optional_param("search", "", PARAM_TEXT));
        $department = $departmentid ? $DB->get_record("local_helpdesk_department", ["id" => $departmentid]) : null;
        $current = $item->get_assigneduserid();
        return [
            "categories" => $categories, "teams" => $teamoptions, "categoryid" => $categoryid,
            "teamid" => $teamid, "search" => $search, "noteam" => !$teamid,
            "departmentname" => $department ? $department->name : get_string("departmentnone", "local_helpdesk"),
            "destinationcategory" => $category->name,
            "destinationteam" => $teamid ? $teams[$teamid]->name : get_string("workflowunassigned", "local_helpdesk"),
            "agents" => $this->agents($item, $context, $categoryid, $departmentid, $teamid, $search),
            "currentagent" => $current ? $this->name($current) : get_string("workflowunassigned", "local_helpdesk"),
            "currentteam" => $item->get_teamid()
                ? $DB->get_field("local_helpdesk_team", "name", ["id" => $item->get_teamid()])
                : get_string("workflowunassigned", "local_helpdesk"),
            "currentdepartment" => $this->department_name($item),
        ];
    }

    /**
     * Bound candidate search and verify every result against the actual category and team.
     *
     * @param ticket $item Ticket.
     * @param context $context Actual context.
     * @param int $categoryid Category.
     * @param int $departmentid Department.
     * @param int $teamid Team.
     * @param string $search Search.
     * @return array
     */
    private function agents(ticket $item, context $context, int $categoryid, int $departmentid,
            int $teamid, string $search): array {
        global $DB, $USER;
        $params = [];
        $where = "u.deleted = 0 AND u.suspended = 0 AND u.confirmed = 1";
        if ($teamid) {
            $where .= " AND EXISTS (SELECT 1 FROM {local_helpdesk_team_user} m
                WHERE m.userid = u.id AND m.teamid = :teamid AND m.active = 1)";
            $params["teamid"] = $teamid;
        } else if ($search === "") {
            $where .= " AND (u.id = :actor OR u.id = :current
                OR EXISTS (SELECT 1 FROM {local_helpdesk_category_user} cu WHERE cu.userid = u.id AND cu.categoryid = :cat)
                OR EXISTS (SELECT 1 FROM {local_helpdesk_dept_user} du
                    WHERE du.userid = u.id AND du.departmentid = :dept AND du.active = 1)
                OR EXISTS (SELECT 1 FROM {local_helpdesk_team_user} m
                    JOIN {local_helpdesk_team_cat} tc ON tc.teamid = m.teamid
                    WHERE m.userid = u.id AND m.active = 1 AND tc.categoryid = :teamcat))";
            $params += ["actor" => $USER->id, "current" => $item->get_assigneduserid(),
                "cat" => $categoryid, "dept" => $departmentid, "teamcat" => $categoryid];
        }
        if ($search !== "") {
            $like = "%" . $DB->sql_like_escape($search) . "%";
            $where .= " AND (" . $DB->sql_like("u.firstname", ":first", false) . " OR "
                . $DB->sql_like("u.lastname", ":last", false) . " OR "
                . $DB->sql_like("u.username", ":username", false) . ")";
            $params += ["first" => $like, "last" => $like, "username" => $like];
        }
        $users = $DB->get_records_sql("SELECT u.id, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic,
                u.middlename, u.alternatename FROM {user} u WHERE {$where} ORDER BY u.lastname, u.firstname, u.id",
            $params, 0, 100);
        $rows = [];
        foreach ($users as $user) {
            if (access::can_manage_category($categoryid, $context, (int)$user->id)) {
                $rows[] = ["id" => $user->id, "name" => fullname($user),
                    "selected" => (int)$user->id === $item->get_assigneduserid()];
            }
        }
        return $rows;
    }

    /**
     * Prepare staff-only, paginated audit history.
     *
     * @param ticket $item Ticket.
     * @param moodle_url $url Page URL.
     * @return array
     */
    private function history(ticket $item, moodle_url $url): array {
        global $DB, $OUTPUT;
        $page = max(0, optional_param("page", 0, PARAM_INT));
        $rows = [];
        foreach (ticket_history::listing($item, $page) as $record) {
            $routing = $record->action === "routing";
            $rows[] = [
                "action" => get_string("workflowaction_" . $record->action, "local_helpdesk"),
                "actor" => $this->name((int)$record->userid),
                "oldvalue" => $routing ? $this->route_label($record->oldvalue) : $this->state_label($record->oldvalue),
                "newvalue" => $routing ? $this->route_label($record->newvalue) : $this->state_label($record->newvalue),
                "oldagent" => $routing ? $this->name((int)$record->olduserid) : "",
                "newagent" => $routing ? $this->name((int)$record->newuserid) : "",
                "reason" => $record->reason, "date" => userdate($record->timecreated),
            ];
        }
        $count = $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]);
        return ["history" => $rows, "paging" => $OUTPUT->paging_bar($count, $page, 25, $url)];
    }

    /**
     * Resolve non-personal routing identifiers without losing historical IDs.
     *
     * @param string $value JSON snapshot.
     * @return string
     */
    private function route_label(string $value): string {
        $route = json_decode($value, true);
        return get_string("workflowrouteformat", "local_helpdesk", (object)[
            "category" => (int)($route["categoryid"] ?? 0),
            "department" => (int)($route["departmentid"] ?? 0),
            "team" => (int)($route["teamid"] ?? 0),
        ]);
    }

    /**
     * Resolve the operational department, falling back to the current category.
     *
     * @param ticket $item Ticket.
     * @return string
     */
    private function department_name(ticket $item): string {
        global $DB;
        $id = $item->get_departmentid() ?: (int)$DB->get_field("local_helpdesk_category", "departmentid",
            ["id" => $item->get_categoryid()]);
        return $id ? (string)$DB->get_field("local_helpdesk_department", "name", ["id" => $id])
            : get_string("departmentnone", "local_helpdesk");
    }

    /**
     * Present the state and preserved resolution/closure timestamps.
     *
     * @param string $value JSON snapshot.
     * @return string
     */
    private function state_label(string $value): string {
        $state = json_decode($value, true);
        $label = ticket::status_translated($state["status"] ?? $value);
        foreach (["resolvedat", "closedat"] as $field) {
            if (!empty($state[$field])) {
                $label .= " · " . get_string("workflow" . $field, "local_helpdesk", userdate($state[$field]));
            }
        }
        return (string)$label;
    }

    /**
     * Resolve an audit actor or assignee without exporting profile details.
     *
     * @param int $userid User ID.
     * @return string
     */
    private function name(int $userid): string {
        global $DB;
        $user = $userid ? $DB->get_record("user", ["id" => $userid, "deleted" => 0]) : null;
        return $user ? fullname($user) : get_string("workflowunknownuser", "local_helpdesk");
    }
}
