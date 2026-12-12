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
 * Ticket central presentation and private view actions.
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
use user_picture;

/**
 * Prepare bounded page data and authorised filter options for Mustache.
 */
final class ticket_list_page {
    /**
     * Load filters, process private view actions, and prepare the list.
     *
     * @param context $context Page context.
     * @param bool $staff Staff list mode.
     * @param bool $canlistothers Other users can be displayed.
     * @param bool $cancreate Can create tickets.
     * @return array
     */
    public function prepare(context $context, bool $staff, bool $canlistothers, bool $cancreate): array {
        global $USER, $OUTPUT;
        $filters = ticket_filters::request($staff);
        $viewid = optional_param("viewid", 0, PARAM_INT);
        if ($staff && $viewid) {
            $filters = saved_views::load($viewid);
        }
        if ($staff && data_submitted()) {
            $action = optional_param("viewaction", "", PARAM_ALPHA);
            if ($action !== "") {
                require_sesskey();
                if ($action === "save") {
                    saved_views::save(required_param("viewname", PARAM_TEXT), $filters);
                } else if ($action === "delete") {
                    saved_views::delete(required_param("deleteviewid", PARAM_INT));
                } else {
                    throw new \invalid_parameter_exception("Invalid saved view action");
                }
                redirect($this->url($filters));
            }
        }
        $profiles = new profile_fields();
        $query = ticket_query::central((int)$USER->id, $staff, $profiles);
        $visible = $query->profile_facets();
        $result = $query->page($filters, optional_param("page", 0, PARAM_INT), $visible);
        $facets = $this->options($query->facets(), $filters);
        $tabs = [];
        foreach ($result["counts"] as $tab => $count) {
            $tabs[] = ["label" => get_string("centraltab_" . $tab, "local_helpdesk"), "count" => $count,
                "active" => $filters["tab"] === $tab, "url" => $this->url(array_replace($filters, ["tab" => $tab]))->out(true)];
        }
        $views = [];
        if ($staff) {
            foreach (saved_views::listing() as $view) {
                $views[] = ["id" => $view->id, "name" => $view->name,
                    "url" => (new moodle_url("/local/helpdesk/index.php", [
                        "viewid" => $view->id, "courseid" => $filters["courseid"],
                    ]))->out(true)];
            }
        }
        $hidden = [];
        foreach ($this->params($filters) as $key => $value) {
            $hidden[] = ["key" => $key, "value" => $value];
        }
        $size = $filters["pagesize"];
        $total = $result["total"];
        $data = [
            "profile_headings" => $staff ? array_values($profiles->headings()) : [],
            "profile_filters" => $staff ? $profiles->filters($visible, $filters["profile_filter"]) : [],
            "status_options" => ticket::get_status_options($filters["find_status"], true),
            "priority_options" => ticket::get_priority_options($filters["find_priority"]),
            "tickets" => $this->rows($result, $profiles, $staff, central_return::encode($filters, $result["page"])),
            "has_manage" => $staff, "has_viewall" => $canlistothers, "can_create" => $cancreate,
            "has_categorymanage" => has_capability("local/helpdesk:categorymanage", $context),
            "has_siteconfig" => has_capability("moodle/site:config", $context),
            "courseid" => $filters["courseid"], "search" => $filters["search"], "tab" => $filters["tab"],
            "tabs" => $tabs, "views" => $views, "hiddenfilters" => $hidden, "sesskey" => sesskey(),
            "bulkurl" => (new moodle_url("/local/helpdesk/bulk.php"))->out(true),
            "bulkcentral" => central_return::encode($filters, $result["page"]),
            "cannedurl" => (new moodle_url("/local/helpdesk/canned.php"))->out(true),
            "filterurl" => (new moodle_url("/local/helpdesk/index.php"))->out(true),
            "addurl" => (new moodle_url("/local/helpdesk/index.php", [
                "action" => "add", "courseid" => $filters["courseid"],
            ]))->out(true),
            "reseturl" => (new moodle_url("/local/helpdesk/index.php"))->out(true),
            "paging" => $OUTPUT->paging_bar($total, $result["page"], $size, $this->url($filters)),
            "resultcount" => get_string("centralresults", "local_helpdesk", (object)[
                "from" => $total ? $result["page"] * $size + 1 : 0,
                "to" => min($total, ($result["page"] + 1) * $size), "total" => $total,
            ]),
            "sort_options" => $this->choices(["priority", "newest", "oldest", "updated"], $filters["sort"], "centralsort_"),
            "assignment_options" => $this->choices(["", "assigned", "unassigned"], $filters["assignment"], "centralassign_"),
            "size_options" => array_map(static function(int $value) use ($size): array {
                return ["key" => $value, "label" => $value, "selected" => $value === $size];
            }, [25, 50, 100]),
            "dates" => [],
        ];
        foreach (["createdfrom", "createdto", "updatedfrom", "updatedto"] as $key) {
            $data["dates"][] = ["key" => $key, "label" => get_string("centraldate_" . $key, "local_helpdesk"),
                "value" => $this->date($filters[$key])];
        }
        return $data + $facets;
    }

    /**
     * Translate fixed enum values.
     *
     * @param array $values Allowed values.
     * @param string $selected Current value.
     * @param string $prefix Translation prefix.
     * @return array
     */
    private function choices(array $values, string $selected, string $prefix): array {
        $rows = [];
        foreach ($values as $value) {
            $rows[] = ["key" => $value, "label" => get_string($prefix . ($value === "" ? "all" : $value), "local_helpdesk"),
                "selected" => $value === $selected];
        }
        return $rows;
    }

    /**
     * Convert filter dates into local calendar values.
     *
     * @param int $timestamp Date.
     * @return string
     */
    private function date(int $timestamp): string {
        return $timestamp ? (new \DateTimeImmutable("@" . $timestamp))
            ->setTimezone(\core_date::get_user_timezone_object())->format("Y-m-d") : "";
    }

    /**
     * Flatten filters for links and private view forms.
     *
     * @param array $filters Filters.
     * @return array
     */
    private function params(array $filters): array {
        return central_return::parameters($filters);
    }

    /**
     * URL retaining the current filter selection.
     *
     * @param array $filters Filters.
     * @return moodle_url
     */
    private function url(array $filters): moodle_url {
        return new moodle_url("/local/helpdesk/index.php", $this->params($filters));
    }

    /**
     * Load records in bounded batches using only IDs from authorised rows.
     *
     * @param string $table Fixed table name.
     * @param array $ids Record IDs.
     * @return array
     */
    private function records(string $table, array $ids): array {
        global $DB;
        $rows = [];
        foreach (array_chunk(array_values(array_filter(array_unique(array_map("intval", $ids)))), 500) as $chunk) {
            $rows += $DB->get_records_list($table, "id", $chunk);
        }
        return $rows;
    }

    /**
     * Resolve facet labels from authorised IDs only.
     *
     * @param array $facets Authorised facet IDs.
     * @param array $filters Filters.
     * @return array
     */
    private function options(array $facets, array $filters): array {
        $tables = ["find_category" => "local_helpdesk_category", "courseid" => "course", "find_user" => "user",
            "departmentid" => "local_helpdesk_department", "teamid" => "local_helpdesk_team", "assigneduserid" => "user"];
        $data = [];
        foreach ($tables as $key => $table) {
            $options = [];
            foreach ($this->records($table, $facets[$key] ?? []) as $record) {
                if ($table === "user" && $record->deleted) {
                    continue;
                }
                $name = $table === "user" ? fullname($record) : ($record->fullname ?? $record->name);
                $options[] = ["key" => $record->id, "label" => $name, "selected" => (int)$record->id === $filters[$key]];
            }
            usort($options, static fn($a, $b) => strnatcasecmp($a["label"], $b["label"]) ?: ($a["key"] <=> $b["key"]));
            $data[$key . "_options"] = $options;
            $data[$key . "_unknown"] = $filters[$key]
                && !in_array($filters[$key], array_map("intval", array_column($options, "key")), true);
            $data[$key . "_value"] = $filters[$key];
        }
        return $data;
    }

    /**
     * Resolve page relations in batches, then present only allowed columns.
     *
     * @param array $result Query result.
     * @param profile_fields $profiles Native profile service.
     * @param bool $staff Staff list.
     * @param string $returntoken Encoded central navigation state.
     * @return array
     */
    private function rows(array $result, profile_fields $profiles, bool $staff, string $returntoken): array {
        global $PAGE, $USER;
        $records = $result["records"];
        $users = $this->records("user", array_merge(array_column($records, "userid"), array_column($records, "assigneduserid")));
        $courses = $this->records("course", array_column($records, "courseid"));
        $categories = $this->records("local_helpdesk_category", array_column($records, "categoryid"));
        $departments = $this->records("local_helpdesk_department", array_column($records, "effectivedepartment"));
        $teams = $this->records("local_helpdesk_team", array_column($records, "teamid"));
        $owners = [];
        foreach ($records as $record) {
            if (in_array((int)$record->id, $result["managed"], true) || (int)$record->userid === (int)$USER->id) {
                $owners[] = $record->userid;
            }
        }
        if ($staff) {
            $profiles->preload($owners);
        }
        $rows = [];
        foreach ($records as $record) {
            $user = $users[$record->userid] ?? null;
            $agent = $users[$record->assigneduserid] ?? null;
            $manage = in_array((int)$record->id, $result["managed"], true);
            $values = $staff && ($manage || (int)$record->userid === (int)$USER->id)
                ? $profiles->for_user((int)$record->userid) : [];
            $name = $user && !$user->deleted ? fullname($user) : get_string("userdeleted");
            $rows[] = [
                "user_picture" => $user && !$user->deleted ? (new user_picture($user))->get_url($PAGE)->out(true) : "",
                "user_fullname" => $name, "profile_columns" => $staff ? $profiles->columns($values) : [],
                "course_fullname" => $courses[$record->courseid]->fullname ?? "",
                "id" => $record->id, "idkey" => $record->idkey, "subject" => $record->subject,
                "status" => $record->status, "status_translated" => ticket::status_translated($record->status),
                "priority" => $record->priority, "priority_translated" => ticket::priority_translated($record->priority),
                "category_translate" => $categories[$record->categoryid]->name ?? "",
                "departmentname" => $manage ? ($departments[$record->effectivedepartment]->name ?? "") : "",
                "teamname" => $manage ? ($teams[$record->teamid]->name ?? "") : "",
                "agentname" => $manage
                    ? ($agent && !$agent->deleted ? fullname($agent) : get_string("workflowunassigned", "local_helpdesk")) : "",
                "createdat" => userdate($record->createdat, get_string("strftimedatetimeshort", "langconfig")),
                "can_manage_ticket" => $manage, "has_ticketdelete" => is_siteadmin(),
                "claimreview" => $manage && !$record->assigneduserid
                    && in_array($record->status, distribution_candidates::active_statuses(), true),
                "ticketurl" => central_return::ticket_url((int)$record->idkey, $returntoken)->out(true),
                "editurl" => (new moodle_url("/local/helpdesk/index.php", ["action" => "edit", "id" => $record->idkey]))->out(true),
                "delete_url" => central_return::ticket_url((int)$record->idkey, $returntoken, ["action" => "delete"])->out(true),
            ];
        }
        return $rows;
    }
}
