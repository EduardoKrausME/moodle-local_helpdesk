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
 * Team management page controller.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use local_helpdesk\form\team_candidate_selector;
use moodle_url;

/**
 * Validate POST actions and prepare data for Mustache.
 */
final class team_page {
    /**
     * Construct the native user selector.
     *
     * @param int $id Team ID.
     * @return team_candidate_selector
     */
    private function selector(int $id): team_candidate_selector {
        return new team_candidate_selector("candidates", [
            "teamid" => $id, "accesscontext" => context_system::instance(), "multiselect" => true,
        ]);
    }

    /**
     * Process a submitted action.
     *
     * @param team_service $service Team service.
     * @param moodle_url $url Page URL.
     * @param string $action Action.
     * @param int $id Team ID.
     * @return void
     */
    private function submit(team_service $service, moodle_url $url, string $action, int $id): void {
        require_sesskey();
        $target = [];
        switch ($action) {
            case "save":
                $id = $service->save($id, required_param("departmentid", PARAM_INT), required_param("name", PARAM_TEXT),
                    required_param("description", PARAM_TEXT), required_param("sortorder", PARAM_INT),
                    optional_param("expected", "", PARAM_ALPHANUM));
                $target = ["action" => "edit", "id" => $id];
                break;
            case "distribution":
                distribution_policy::save($id, required_param("distributionmode", PARAM_ALPHA),
                    required_param("distributionlimit", PARAM_INT), required_param("distributionexpected", PARAM_ALPHANUM));
                $target = ["action" => "distribution", "id" => $id];
                break;
            case "activate":
            case "deactivate":
                $service->set_active($id, $action === "activate", required_param("expected", PARAM_ALPHANUM));
                break;
            case "addmembers":
                $selector = $this->selector($id);
                $selected = $selector->get_selected_users();
                $submitted = array_unique(optional_param_array("candidates", [], PARAM_INT));
                if (!$selected || array_diff($submitted, array_keys($selected))) {
                    throw new \moodle_exception("teaminvaliduser", "local_helpdesk");
                }
                $service->add_members($id, array_keys($selected));
                $target = ["action" => "members", "id" => $id];
                break;
            case "removemember":
                $service->remove_member($id, required_param("userid", PARAM_INT));
                $target = ["action" => "members", "id" => $id];
                break;
            case "link":
            case "unlink":
                $service->set_category($id, required_param("categoryid", PARAM_INT), $action === "link");
                $target = ["action" => "categories", "id" => $id];
                break;
            default:
                throw new \moodle_exception("departmentinvalid", "local_helpdesk");
        }
        redirect(new moodle_url($url, $target), get_string("teamsaved", "local_helpdesk"));
    }

    /**
     * Display the administrative page.
     *
     * @return void
     */
    public function display(): void {
        global $OUTPUT;
        $service = new team_service();
        $service::require_manage();
        $url = new moodle_url("/local/helpdesk/teams.php");
        $action = optional_param("action", "", PARAM_ALPHA);
        $id = optional_param("id", 0, PARAM_INT);
        if (data_submitted()) {
            $this->submit($service, $url, $action, $id);
        }
        $search = trim(optional_param("search", "", PARAM_TEXT));
        $page = optional_param("page", 0, PARAM_INT);
        $departmentid = optional_param("departmentid", 0, PARAM_INT);
        $data = [
            "url" => $url->out(false), "listurl" => $url->out(true), "sesskey" => sesskey(),
            "id" => $id, "teamid" => $id, "search" => $search, "action" => $action,
            "canagent" => has_capability("local/helpdesk:agentmanage", context_system::instance()),
            "agentsurl" => (new moodle_url("/local/helpdesk/agents.php"))->out(true),
            "newurl" => (new moodle_url($url, ["action" => "new", "departmentid" => $departmentid]))->out(true),
        ];
        if ($action === "") {
            $data["listing"] = true;
            $data["departments"] = $this->department_options($service, $departmentid, false);
            $result = $service->listing($search, $departmentid, $page);
            $data["rows"] = [];
            foreach ($result["records"] as $team) {
                $row = (array)$team;
                $row["available"] = $team->active && $team->departmentactive;
                $row["editurl"] = (new moodle_url($url, ["action" => "edit", "id" => $team->id]))->out(true);
                $row["statusurl"] = (new moodle_url($url, [
                    "action" => $team->active ? "deactivate" : "activate", "id" => $team->id,
                ]))->out(true);
                $row["canchange"] = $team->active || $team->departmentactive;
                $data["rows"][] = $row;
            }
            $data["paging"] = $OUTPUT->paging_bar($result["total"], $result["page"], 25,
                new moodle_url($url, ["search" => $search, "departmentid" => $departmentid]));
        } else if ($action === "new") {
            $data["editing"] = true;
            $data["isnew"] = true;
            $data["id"] = 0;
            $data["departments"] = $this->department_options($service, $departmentid, true);
            $data["sortorder"] = 0;
        } else {
            $team = $service->get($id);
            $data += (array)$team;
            $data["expected"] = $service->fingerprint($team);
            $data["available"] = $team->active && $team->departmentactive;
            foreach (["edit", "members", "categories", "distribution"] as $view) {
                $data[$view . "url"] = (new moodle_url($url, ["action" => $view, "id" => $id]))->out(true);
            }
            $data["detail"] = true;
            if ($action === "edit") {
                $data["editing"] = true;
            } else if ($action === "distribution") {
                $data["distributionview"] = true;
                $data["distributionexpected"] = distribution_policy::fingerprint($team);
                $data["distributionmodes"] = [];
                foreach (distribution_policy::strategies() as $mode) {
                    $data["distributionmodes"][] = [
                        "key" => $mode, "label" => get_string("distributionmode_" . $mode, "local_helpdesk"),
                        "selected" => $mode === $team->distributionmode,
                    ];
                }
            } else if ($action === "activate" || $action === "deactivate") {
                $data["changingstatus"] = true;
                $data["activate"] = $action === "activate";
            } else if ($action === "members") {
                $data["memberview"] = true;
                if ($data["available"]) {
                    $data["selector"] = $this->selector($id)->display(true);
                }
                $result = $service->members($id, $page);
                $data["members"] = [];
                foreach ($result["records"] as $member) {
                    $data["members"][] = [
                        "userid" => $member->userid,
                        "name" => $member->deleted ? get_string("deleteduser") : fullname($member),
                        "active" => $member->active,
                        "unavailable" => $member->deleted || $member->suspended,
                    ];
                }
                $data["paging"] = $OUTPUT->paging_bar($result["total"], $result["page"], 25,
                    new moodle_url($url, ["action" => $action, "id" => $id]));
            } else if ($action === "categories") {
                $data["categoryview"] = true;
                $result = $service->categories($id, $search, $page);
                $data["categories"] = [];
                foreach ($result["records"] as $category) {
                    $data["categories"][] = [
                        "categoryid" => $category->id, "name" => $category->name, "linked" => (bool)$category->linkid,
                        "canlink" => $data["available"] && !$category->linkid,
                    ];
                }
                $data["paging"] = $OUTPUT->paging_bar($result["total"], $result["page"], 25,
                    new moodle_url($url, ["action" => $action, "id" => $id, "search" => $search]));
            } else {
                throw new \moodle_exception("departmentinvalid", "local_helpdesk");
            }
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/teams", $data);
        \local_helpdesk\output\page::finish();
    }

    /**
     * Prepare safe options for department filters and creation.
     *
     * @param team_service $service Team service.
     * @param int $selected Department ID.
     * @param bool $activeonly Whether to omit inactive departments.
     * @return array
     */
    private function department_options(team_service $service, int $selected, bool $activeonly): array {
        $options = [];
        foreach ($service->departments() as $department) {
            if (!$activeonly || $department->active) {
                $options[] = [
                    "id" => $department->id, "name" => $department->name, "inactive" => !$department->active,
                    "selected" => (int)$department->id === $selected,
                ];
            }
        }
        return $options;
    }
}
