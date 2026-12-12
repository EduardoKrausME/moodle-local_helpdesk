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
 * Canned response management page.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use moodle_url;

/**
 * Prepare native form data and management listing.
 */
final class canned_page {
    /**
     * Handle authenticated management requests and display the selected page.
     *
     * @return void
     */
    public function display(): void {
        global $OUTPUT, $CFG;
        canned_responses::require_staff();
        $url = new moodle_url("/local/helpdesk/canned.php");
        $action = optional_param("action", "", PARAM_ALPHA);
        $id = optional_param("id", 0, PARAM_INT);
        $search = optional_param("search", "", PARAM_TEXT);
        $data = ["url" => $url->out(true), "sesskey" => sesskey(), "search" => $search,
            "newurl" => (new moodle_url($url, ["action" => "edit"]))->out(true),
            "centralurl" => (new moodle_url("/local/helpdesk/index.php"))->out(true)];
        if ($action === "edit") {
            require_once($CFG->libdir . "/formslib.php");
            $record = $id ? canned_responses::get($id) : null;
            $form = new \local_helpdesk\form\canned_response_form($url, [
                "teams" => canned_responses::editable_teams(),
                "global" => canned_responses::can_edit("global", 0, 0),
            ]);
            if ($form->is_cancelled()) {
                redirect($url);
            }
            if ($submitted = $form->get_data()) {
                require_sesskey();
                canned_responses::save($id, $submitted->scope, (int)$submitted->teamid,
                    $submitted->name, $submitted->body, (string)($submitted->expected ?? ""));
                redirect($url, get_string("cannedsaved", "local_helpdesk"));
            }
            $form->set_data($record ? (array)$record + ["expected" => canned_responses::fingerprint($record)]
                : ["id" => 0, "scope" => "personal", "teamid" => 0]);
        } else {
            if ($action === "delete" && data_submitted()) {
                require_sesskey();
                canned_responses::delete($id, required_param("expected", PARAM_ALPHANUM));
                redirect($url);
            }
            $result = canned_responses::listing($search, optional_param("page", 0, PARAM_INT));
            $data["listing"] = true;
            $data["records"] = [];
            foreach ($result["records"] as $record) {
                $data["records"][] = [
                    "id" => $record->id, "name" => $record->name,
                    "scope" => get_string("cannedscope_" . $record->scope, "local_helpdesk"),
                    "editurl" => (new moodle_url($url, ["action" => "edit", "id" => $record->id]))->out(true),
                    "expected" => canned_responses::fingerprint($record),
                ];
            }
            $data["paging"] = $OUTPUT->paging_bar(
                $result["total"], $result["page"], 25, new moodle_url($url, ["search" => $search])
            );
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        if (isset($form)) {
            $data["form"] = $form->render();
        }
        echo $OUTPUT->render_from_template("local_helpdesk/canned-responses", $data);
        \local_helpdesk\output\page::finish();
    }
}
