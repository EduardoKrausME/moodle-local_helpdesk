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
 * Staff administration page controller.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use local_helpdesk\access;
use moodle_url;

/**
 * Prepare searchable staff lists, explicit role previews and organisational actions.
 */
final class staff_page {
    /**
     * Process authorised POST requests and display the administrative page.
     *
     * @return void
     */
    public function display(): void {
        global $OUTPUT;
        $service = new staff_service();
        $service::require_manage();
        $url = new moodle_url("/local/helpdesk/agents.php");
        $userid = optional_param("userid", 0, PARAM_INT);
        if (data_submitted()) {
            require_sesskey();
            $action = required_param("action", PARAM_ALPHA);
            if (in_array($action, ["enable", "disable", "migrate"], true) && !required_param("confirmed", PARAM_BOOL)) {
                throw new \moodle_exception("departmentconfirmrequired", "local_helpdesk");
            }
            $service->change($userid, $action, optional_param("scopeid", 0, PARAM_INT),
                optional_param("expected", "", PARAM_ALPHANUM));
            redirect(new moodle_url($url, ["userid" => $userid]), get_string("staffsaved", "local_helpdesk"));
        }
        $data = [
            "url" => $url->out(false), "listurl" => $url->out(true), "sesskey" => sesskey(),
            "staffuserid" => $userid, "canroles" => is_siteadmin(),
        ];
        if ($userid) {
            $data += $this->detail($service, $userid);
        } else {
            $data += $this->listing($service, $url);
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/agents", $data);
        \local_helpdesk\output\page::finish();
    }

    /**
     * Prepare a paginated listing.
     *
     * @param staff_service $service Service.
     * @param moodle_url $url Page URL.
     * @return array
     */
    private function listing(staff_service $service, moodle_url $url): array {
        global $OUTPUT;
        $search = trim(optional_param("search", "", PARAM_TEXT));
        $result = $service->listing($search, optional_param("page", 0, PARAM_INT));
        $rows = [];
        foreach ($result["records"] as $user) {
            $rows[] = [
                "name" => fullname($user), "username" => $user->username,
                "active" => access::eligible((int)$user->id),
                "global" => access::can_manage_all(context_system::instance(), (int)$user->id),
                "scoped" => access::has_scoped_access(context_system::instance(), (int)$user->id),
                "editurl" => (new moodle_url($url, ["userid" => $user->id]))->out(true),
            ];
        }
        return [
            "listing" => true, "rows" => $rows, "search" => $search,
            "paging" => $OUTPUT->paging_bar($result["total"], $result["page"], 25, new moodle_url($url, ["search" => $search])),
        ];
    }

    /**
     * Prepare explicit designations and migration preview.
     *
     * @param staff_service $service Service.
     * @param int $userid User ID.
     * @return array
     */
    private function detail(staff_service $service, int $userid): array {
        $detail = $service->detail($userid);
        $user = $detail["user"];
        $context = context_system::instance();
        $eligible = access::eligible($userid);
        $data = [
            "detail" => true, "name" => fullname($user), "eligible" => $eligible,
            "global" => access::can_manage_all($context, $userid),
            "readonly" => $eligible && has_capability("local/helpdesk:viewall", $context, $userid),
            "scoped" => access::has_scoped_access($context, $userid),
            "owned" => staff_roles::owns_assignment($userid), "teams" => [], "departments" => [],
            "categories" => array_values($detail["categories"]), "assignments" => [],
            "canmigrate" => $detail["preview"]["safe"], "expected" => $detail["preview"]["fingerprint"],
        ];
        foreach ($detail["teams"] as $team) {
            $data["teams"][] = [
                "scopeid" => $team->teamid, "name" => $team->name, "departmentname" => $team->departmentname,
                "supervisor" => $team->supervisor, "active" => $team->active && $team->teamactive && $team->departmentactive,
                "canchange" => $team->supervisor || ($eligible && $team->active && $team->teamactive && $team->departmentactive),
                "action" => $team->supervisor ? "unsupervise" : "supervise",
            ];
        }
        foreach ($detail["departments"] as $department) {
            $data["departments"][] = [
                "scopeid" => $department->id, "name" => $department->name, "manager" => (bool)$department->manageractive,
                "active" => $department->active,
                "canchange" => $department->manageractive || ($eligible && $department->active),
                "action" => $department->manageractive ? "unmanage" : "manage",
            ];
        }
        foreach ($detail["preview"]["assignments"] as $assignment) {
            $data["assignments"][] = ["assignmentid" => $assignment->id, "manual" => $assignment->component === ""];
        }
        return $data;
    }
}
