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
 * Batch configuration, preview and results.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;
use moodle_url;

/**
 * Accept only explicit POST mutations, with confirmation and individual ACL checks.
 */
final class bulk_page {
    /**
     * Display the selected phase of a batch.
     *
     * @return void
     */
    public function display(): void {
        global $OUTPUT;
        canned_responses::require_staff();
        $url = new moodle_url("/local/helpdesk/bulk.php");
        $central = central_return::request();
        $action = optional_param("action", "", PARAM_ALPHA);
        $token = optional_param("token", "", PARAM_ALPHANUM);
        $data = ["url" => $url->out(true), "central" => $central, "sesskey" => sesskey(),
            "returnurl" => central_return::url($central)->out(true)];
        if (data_submitted()) {
            require_sesskey();
            if ($action === "configure") {
                $selection = bulk_preview::selection(required_param_array("tickets", PARAM_INT));
                $data += $this->configuration($selection);
            } else if ($action === "preview") {
                $operation = required_param("operation", PARAM_ALPHA);
                if (!in_array($operation, bulk_operations::operations(), true)) {
                    throw new \moodle_exception("bulkinvalid", "local_helpdesk");
                }
                $plan = bulk_operations::normalise($operation, required_param("value_" . $operation, PARAM_RAW_TRIMMED),
                    optional_param("destinationcategory", 0, PARAM_INT), optional_param("reason", "", PARAM_TEXT));
                $token = bulk_preview::create(required_param_array("tickets", PARAM_INT), $plan);
                redirect(new moodle_url($url, ["token" => $token, "central" => $central]));
            } else if ($action === "execute") {
                bulk_preview::execute($token);
                redirect(new moodle_url($url, ["token" => $token, "central" => $central]));
            } else {
                throw new \moodle_exception("bulkinvalid", "local_helpdesk");
            }
        } else if ($token !== "") {
            $data += $this->review(bulk_preview::get($token));
        } else {
            redirect(central_return::url($central));
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/bulk", $data);
        \local_helpdesk\output\page::finish();
    }

    /**
     * Provide destination options visible in at least one selected ticket context.
     *
     * @param array $selection Authorised tickets.
     * @return array
     */
    private function configuration(array $selection): array {
        global $DB, $USER;
        $items = $selection["tickets"];
        $categories = [];
        $departments = [];
        $teams = [];
        $agents = [];
        $allcategories = $DB->get_records("local_helpdesk_category", [], "name, id");
        $alldepartments = $DB->get_records("local_helpdesk_department", ["active" => 1], "name, id");
        $rows = [];
        foreach ($items as $id => $item) {
            $rows[] = ["id" => $id, "label" => $item->get_idkey() . " — " . $item->get_subject()];
            $context = access::ticket_context($item);
            foreach ($allcategories as $category) {
                if (access::can_manage_category((int)$category->id, $context)) {
                    $categories[$category->id] = ["id" => $category->id, "name" => $category->name];
                    if (isset($alldepartments[$category->departmentid])) {
                        $department = $alldepartments[$category->departmentid];
                        $departments[$department->id] = ["id" => $department->id, "name" => $department->name];
                    }
                }
            }
            foreach (distribution_candidates::teams($item) as $team) {
                $teams[$team->id] = ["id" => $team->id, "name" => $team->name];
            }
            // Candidate IDs originate only from existing category/team/dept relationships or the actor.
            $candidates = [$USER->id, $item->get_assigneduserid()];
            $categoryid = (int)$item->get_categoryid();
            $candidates = array_merge($candidates, $DB->get_fieldset_select("local_helpdesk_category_user", "userid",
                "categoryid = :category", ["category" => $categoryid]));
            if ($item->get_teamid()) {
                $candidates = array_merge($candidates, $DB->get_fieldset_select("local_helpdesk_team_user", "userid",
                    "teamid = :team AND active = 1", ["team" => $item->get_teamid()]));
            } else {
                foreach (distribution_candidates::teams($item) as $team) {
                    $candidates = array_merge($candidates, $DB->get_fieldset_select("local_helpdesk_team_user", "userid",
                        "teamid = :team AND active = 1", ["team" => $team->id]));
                }
            }
            $departmentid = (int)($allcategories[$categoryid]->departmentid ?? 0);
            if ($departmentid) {
                $candidates = array_merge($candidates, $DB->get_fieldset_select("local_helpdesk_dept_user", "userid",
                    "departmentid = :department AND active = 1", ["department" => $departmentid]));
            }
            foreach (array_unique(array_filter($candidates)) as $candidate) {
                try {
                    ticket_assignment::check_destination($item, $categoryid, $item->get_teamid(), (int)$candidate, (int)$USER->id);
                    if (!access::eligible((int)$candidate)) {
                        continue;
                    }
                    $user = $DB->get_record("user", ["id" => $candidate]);
                    if ($user) {
                        $agents[$candidate] = ["id" => $candidate, "name" => fullname($user)];
                    }
                } catch (\moodle_exception $error) {
                    // Do not expose identities outside the authorised destination.
                    continue;
                }
            }
        }
        $ops = [];
        foreach (bulk_operations::operations() as $operation) {
            $ops[] = ["key" => $operation, "label" => get_string("bulkoperation_" . $operation, "local_helpdesk")];
        }
        return ["configuring" => true, "tickets" => $rows, "hasselection" => !empty($rows),
            "selectionids" => array_map(static fn($id) => ["id" => $id], $selection["ids"]),
            "unavailable" => $selection["unavailable"], "operations" => $ops,
            "statuses" => ticket::get_status_options(""), "priorities" => ticket::get_priority_options(""),
            "categories" => array_values($categories), "departments" => array_values($departments),
            "teams" => array_values($teams), "agents" => array_values($agents)];
    }

    /**
     * Display the immutable plan and reauthorised outcomes; never expose revoked ticket data.
     *
     * @param \stdClass $record Stored preview.
     * @return array
     */
    private function review(\stdClass $record): array {
        global $DB;
        $payload = json_decode($record->payload, true, 8, JSON_THROW_ON_ERROR);
        $results = json_decode($record->results, true, 8, JSON_THROW_ON_ERROR);
        $ids = array_values(array_unique(array_merge(array_keys($payload["entries"]), array_keys($results))));
        $selection = $ids ? bulk_preview::selection($ids) : ["tickets" => [], "unavailable" => 0];
        $rows = [];
        $pending = 0;
        foreach ($ids as $id) {
            $item = $selection["tickets"][$id] ?? null;
            $outcome = $results[$id] ?? "pending";
            if ($outcome === "pending") {
                $pending++;
            }
            $rows[] = ["label" => $item ? "#" . $item->get_idkey() . " — " . $item->get_subject()
                    : get_string("bulkunavailable", "local_helpdesk"),
                "outcome" => get_string("bulkoutcome_" . ($item ? $outcome : "unavailable"), "local_helpdesk")];
        }
        $plan = $payload["plan"];
        $value = $plan["value"];
        if ($plan["operation"] === "status") {
            $value = ticket::status_translated($value);
        } else if ($plan["operation"] === "priority") {
            $value = ticket::priority_translated($value);
        } else {
            // Only resolve a destination label when at least one currently authorised ticket permits that destination.
            foreach ($selection["tickets"] as $item) {
                try {
                    bulk_operations::validate($item, $plan);
                    $table = match ($plan["operation"]) {
                        "category" => "local_helpdesk_category",
                        "department" => "local_helpdesk_department",
                        "team" => "local_helpdesk_team",
                        "agent" => "user",
                    };
                    if ((int)$value === 0) {
                        $value = get_string("workflowunassigned", "local_helpdesk");
                    } else if ($table === "user") {
                        $user = $DB->get_record("user", ["id" => (int)$value]);
                        if ($user && !$user->deleted) {
                            $value = fullname($user) . " (#{$value})";
                        }
                    } else {
                        $name = $DB->get_field($table, "name", ["id" => (int)$value]);
                        if ($name !== false) {
                            $value = $name . " (#{$value})";
                        }
                    }
                    break;
                } catch (\moodle_exception $error) {
                    continue;
                }
            }
        }
        return ["reviewing" => true, "token" => $record->token, "pending" => $pending,
            "canconfirm" => $pending > 0, "rows" => $rows, "unavailable" => $payload["unavailable"],
            "operationlabel" => get_string("bulkoperation_" . $plan["operation"], "local_helpdesk"),
            "value" => $value, "destinationcategory" => $plan["operation"] === "department" ? $plan["categoryid"] : 0,
            "reason" => $plan["reason"]];
    }
}
