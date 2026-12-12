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
 * Department administration page controller.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use moodle_url;

/**
 * Handle department administration requests and prepare Mustache data.
 */
final class department_page {
    /**
     * Process POST actions and render the requested administration view.
     *
     * @return void
     */
    public function display(): void {
        global $OUTPUT, $PAGE;
        $service = new department_service();
        $service::require_manage();
        $url = new moodle_url("/local/helpdesk/departments.php");
        $action = optional_param("action", "", PARAM_ALPHA);
        $id = optional_param("id", 0, PARAM_INT);
        if (data_submitted()) {
            require_sesskey();
            switch ($action) {
                case "save":
                    $service->save($id, required_param("name", PARAM_TEXT),
                        required_param("description", PARAM_TEXT), required_param("sortorder", PARAM_INT),
                        optional_param("expected", "", PARAM_ALPHANUM));
                    break;
                case "activate":
                case "deactivate":
                    if (!required_param("confirmed", PARAM_BOOL)) {
                        throw new \moodle_exception("departmentconfirmrequired", "local_helpdesk");
                    }
                    $service->set_active($id, $action === "activate", required_param("expected", PARAM_ALPHANUM));
                    break;
                case "associate":
                    if (!required_param("confirmed", PARAM_BOOL)) {
                        throw new \moodle_exception("departmentconfirmrequired", "local_helpdesk");
                    }
                    $service->associate($id, required_param("departmentid", PARAM_INT),
                        required_param("expecteddepartment", PARAM_INT), required_param("expectedcount", PARAM_INT));
                    redirect(new moodle_url($url, ["action" => "categories"]),
                        get_string("departmentsaved", "local_helpdesk"));
                    break;
                default:
                    throw new \moodle_exception("departmentinvalid", "local_helpdesk");
            }
            redirect($url, get_string("departmentsaved", "local_helpdesk"));
        }

        $data = [
            "url" => $url->out(false),
            "sesskey" => sesskey(),
            "id" => $id,
            "canviewtickets" => \local_helpdesk\access::can_view_all(\context_system::instance()),
            "ticketsurl" => (new moodle_url("/local/helpdesk/index.php"))->out(true),
            "listurl" => $url->out(true),
            "categoriesurl" => (new moodle_url($url, ["action" => "categories"]))->out(true),
            "newurl" => (new moodle_url($url, ["action" => "new"]))->out(true),
            "canteam" => has_capability("local/helpdesk:teammanage", \context_system::instance()),
            "teamsurl" => (new moodle_url("/local/helpdesk/teams.php"))->out(true),
        ];
        if ($action === "new" || $action === "edit") {
            $data["editing"] = true;
            $data["isnew"] = $action === "new";
            $record = $action === "edit" ? $service->get($id) : null;
            $data["id"] = $record ? $record->id : 0;
            $data["name"] = $record->name ?? "";
            $data["description"] = $record->description ?? "";
            $data["sortorder"] = $record->sortorder ?? 0;
            $data["expected"] = $record ? $service->fingerprint($record) : "";
        } else if ($action === "activate" || $action === "deactivate") {
            $record = $service->get($id);
            $data["changingstatus"] = true;
            $data["name"] = $record->name;
            $data["expected"] = $service->fingerprint($record);
            $data["statusaction"] = $action;
            $data["activate"] = $action === "activate";
        } else if ($action === "associate") {
            $association = $service->association($id);
            $category = $association["category"];
            $data["associating"] = true;
            $data["categoryname"] = $category->name;
            $data["expecteddepartment"] = (int)$category->departmentid;
            $data["expectedcount"] = $association["count"];
            $data["impact"] = get_string("departmentimpact", "local_helpdesk", $association["count"]);
            $data["none"] = !$category->departmentid;
            $data["choices"] = [];
            foreach ($association["choices"] as $choice) {
                $data["choices"][] = [
                    "id" => $choice->id,
                    "name" => $choice->name,
                    "inactive" => !$choice->active,
                    "selected" => (int)$choice->id === (int)$category->departmentid,
                ];
            }
        } else if ($action === "" || $action === "categories") {
            $search = trim(optional_param("search", "", PARAM_TEXT));
            $categories = $action === "categories";
            $result = $service->listing($search, optional_param("page", 0, PARAM_INT), $categories);
            $data["listing"] = true;
            $data["categorylisting"] = $categories;
            $data["listaction"] = $action;
            $data["search"] = $search;
            $data["rows"] = [];
            foreach ($result["records"] as $record) {
                $row = (array)$record;
                if ($categories) {
                    $row["departmentname"] = $record->departmentname ?? get_string("departmentnone", "local_helpdesk");
                    $row["associateurl"] = (new moodle_url($url, ["action" => "associate", "id" => $record->id]))->out(true);
                } else {
                    $row["editurl"] = (new moodle_url($url, ["action" => "edit", "id" => $record->id]))->out(true);
                    $row["statusurl"] = (new moodle_url($url, [
                        "action" => $record->active ? "deactivate" : "activate", "id" => $record->id,
                    ]))->out(true);
                }
                $data["rows"][] = $row;
            }
            $pageurl = new moodle_url($url, ["action" => $action, "search" => $search]);
            $data["paging"] = $OUTPUT->paging_bar($result["total"], $result["page"], 25, $pageurl);
        } else {
            throw new \moodle_exception("departmentinvalid", "local_helpdesk");
        }

        \local_helpdesk\output\page::start();
        if ($data["canviewtickets"]) {
            \local_helpdesk\navigation::set_secondarynav();
        }
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/departments", $data);
        \local_helpdesk\output\page::finish();
    }
}
