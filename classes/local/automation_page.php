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
 * Automation rule management and dry-run page.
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
 * Render a structured rule editor and bounded execution audit.
 */
final class automation_page {
    /**
     * Read a validated form submission through Moodle parameter APIs.
     *
     * @return array
     */
    private static function submitted(): array {
        return [
            "name" => required_param("name", PARAM_TEXT), "categoryid" => required_param("categoryid", PARAM_INT),
            "eventtype" => required_param("eventtype", PARAM_ALPHA),
            "matchstatus" => optional_param("matchstatus", "", PARAM_ALPHA),
            "matchpriority" => optional_param("matchpriority", "", PARAM_ALPHA),
            "previousstatus" => optional_param("previousstatus", "", PARAM_ALPHA),
            "unassigned" => optional_param("unassigned", 0, PARAM_INT), "sortorder" => required_param("sortorder", PARAM_INT),
            "actiontype" => required_param("actiontype", PARAM_ALPHA),
            "actionvalue" => optional_param("actionvalue", "", PARAM_TEXT),
        ];
    }

    /**
     * Build select options with a translated empty condition.
     *
     * @param array $values Values.
     * @param string $selected Selected value.
     * @param string $prefix String prefix.
     * @param bool $empty Include any.
     * @return array
     */
    private static function options(array $values, string $selected, string $prefix, bool $empty = false): array {
        $options = $empty ? [["value" => "", "label" => get_string("automationany", "local_helpdesk"),
            "selected" => $selected === ""]] : [];
        foreach ($values as $value) {
            $options[] = ["value" => $value, "label" => get_string($prefix . $value, "local_helpdesk"),
                "selected" => $value === $selected];
        }
        return $options;
    }

    /**
     * Process authorised POST requests and render the page.
     *
     * @return void
     */
    public function display(): void {
        global $DB, $USER, $OUTPUT;
        automation_rules::require_manage();
        $url = new moodle_url("/local/helpdesk/automations.php");
        $id = optional_param("id", 0, PARAM_INT);
        $action = optional_param("action", "", PARAM_ALPHA);
        $data = ["url" => $url->out(false), "sesskey" => sesskey(), "admin" => is_siteadmin(),
            "globalenabled" => (bool)get_config("local_helpdesk", "automationenabled"),
            "newurl" => (new moodle_url($url, ["action" => "edit"]))->out(false),
            "recenturl" => (new moodle_url($url, ["action" => "audit"]))->out(false)];
        if (data_submitted()) {
            require_sesskey();
            if ($action === "save") {
                automation_rules::save($id, self::submitted(), (bool)optional_param("enabled", 0, PARAM_BOOL),
                    optional_param("revision", 0, PARAM_INT));
                redirect($url);
            } else if ($action === "delete") {
                automation_rules::delete($id, required_param("revision", PARAM_INT));
                redirect($url);
            } else if ($action === "toggle") {
                automation_rules::toggle((bool)required_param("enabled", PARAM_BOOL));
                redirect($url);
            } else if ($action === "simulate") {
                $rule = automation_rules::get($id);
                $record = $DB->get_record("local_helpdesk_ticket", ["idkey" => required_param("ticketkey", PARAM_INT)]);
                $item = $record ? new ticket($record) : null;
                $result = "unavailable";
                if ($item) {
                    try {
                        access::require_manage_ticket($item);
                        $result = automation_simulator::run($item, $rule, optional_param("simulateprevious", "", PARAM_ALPHA));
                    } catch (\Exception $error) {
                        $result = bulk_operations::outcome($error);
                    }
                }
                $data["simulation"] = get_string("automationoutcome_" . $result, "local_helpdesk");
            }
        }
        if ($action === "edit") {
            $rule = $id ? automation_rules::get($id) : (object)[
                "id" => 0, "name" => "", "categoryid" => 0, "eventtype" => "created",
                "matchstatus" => "", "matchpriority" => "", "previousstatus" => "", "unassigned" => 0,
                "sortorder" => 0, "actiontype" => "priority", "actionvalue" => "", "enabled" => 0, "revision" => 0,
            ];
            $data += (array)$rule;
            $data["editing"] = true;
            $data["events"] = self::options(automation_rules::events(), $rule->eventtype, "automationevent_");
            $data["statuses"] = self::options(ticket::statuses(), $rule->matchstatus, "automationstatus_", true);
            $data["previous"] = self::options(ticket::statuses(), $rule->previousstatus, "automationstatus_", true);
            $data["priorities"] = self::options(["low", "medium", "high", "urgent"], $rule->matchpriority,
                "automationpriority_", true);
            $data["actions"] = self::options(["status", "priority", "category", "team", "agent", "distribute"],
                $rule->actiontype, "automationaction_");
            $data["categories"] = [];
            foreach ($DB->get_records("local_helpdesk_category", [], "name ASC", "id, name") as $category) {
                $data["categories"][] = ["id" => $category->id, "name" => $category->name,
                    "selected" => (int)$category->id === (int)$rule->categoryid];
            }
        } else {
            $data["listing"] = true;
            $conditions = is_siteadmin() ? [] : ["userid" => $USER->id];
            $page = max(0, optional_param("page", 0, PARAM_INT));
            $data["rules"] = [];
            $rules = $DB->get_records("local_helpdesk_auto_rule", $conditions, "sortorder ASC, id ASC", "*", $page * 25, 25);
            foreach ($rules as $rule) {
                $row = (array)$rule;
                $row["eventlabel"] = get_string("automationevent_" . $rule->eventtype, "local_helpdesk");
                $row["actionlabel"] = get_string("automationaction_" . $rule->actiontype, "local_helpdesk");
                $row["editurl"] = (new moodle_url($url, ["action" => "edit", "id" => $rule->id]))->out(false);
                $row["auditurl"] = (new moodle_url($url, ["action" => "audit", "id" => $rule->id]))->out(false);
                $data["rules"][] = $row;
            }
            $data["paging"] = $OUTPUT->paging_bar($DB->count_records("local_helpdesk_auto_rule", $conditions), $page, 25, $url);
            if ($action === "audit") {
                $rule = $DB->get_record("local_helpdesk_auto_rule", ["id" => $id]);
                if ($rule) {
                    automation_rules::get($id);
                } else if ($id && !is_siteadmin() && !$DB->record_exists("local_helpdesk_auto_job",
                        ["ruleid" => $id, "userid" => $USER->id])) {
                    throw new \moodle_exception("automationinvalid", "local_helpdesk");
                }
                $data["audit"] = true;
                $data["jobs"] = [];
                $filter = $id ? ["ruleid" => $id] : [];
                if (!is_siteadmin() && !$rule) {
                    $filter["userid"] = $USER->id;
                }
                foreach ($DB->get_records("local_helpdesk_auto_job", $filter, "id DESC", "*", 0, 100) as $job) {
                    // Audit shows only authorised current ticket references, never event text or personal identities.
                    $record = $DB->get_record("local_helpdesk_ticket", ["id" => $job->ticketid]);
                    $item = $record ? new ticket($record) : null;
                    $context = $item ? access::ticket_context($item) : null;
                    if ($context && access::can_manage_ticket($item, $context)
                            && has_capability("local/helpdesk:automationmanage", $context)) {
                        $data["jobs"][] = ["ticketkey" => $item->get_idkey(), "attempts" => $job->attempts,
                            "date" => userdate($job->timemodified),
                            "outcome" => get_string("automationoutcome_" . $job->outcome, "local_helpdesk")];
                    }
                }
            }
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/automations", $data);
        \local_helpdesk\output\page::finish();
    }
}
