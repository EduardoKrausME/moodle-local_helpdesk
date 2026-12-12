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
 * file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_helpdesk\access;
use local_helpdesk\form\ticket_controller;

require_once(__DIR__ . "/../../config.php");
require_once(__DIR__ . "/lib.php");

global $DB, $OUTPUT, $PAGE, $USER;

$action = optional_param("action", "", PARAM_ALPHA);
$ticketid = optional_param("id", false, PARAM_INT);

$courseid = optional_param("courseid", false, PARAM_INT);

require_login();
$context = $courseid ? context_course::instance($courseid, IGNORE_MISSING) : context_system::instance();
if (!$context) {
    $context = context_system::instance();
}
$pagecontext = $context;
if ($courseid) {
    $course = $DB->get_record("course", ["id" => $courseid]);
    if (!$course || !can_access_course($course, $USER)) {
        $pagecontext = context_system::instance();
    }
}
$PAGE->set_context($pagecontext);
$PAGE->set_url(new moodle_url("/local/helpdesk/index.php"));

\local_helpdesk\mcp_banner::dismiss_if_requested($PAGE->url);
$PAGE->set_title(get_string("tickets", "local_helpdesk"));
$PAGE->set_heading(get_string("tickets", "local_helpdesk"));

$hasticketmanage = access::is_staff($context);
$hasviewall = access::can_view_all($context);
$canlistothers = $hasviewall || access::has_scoped_access($context);
$cancreate = access::can_create($context);
$hascategorymanage = has_capability("local/helpdesk:categorymanage", $context);
if (!$cancreate && !$canlistothers) {
    throw new required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
}

\local_helpdesk\output\page::start();

// Add HelpDesk secondary nav.
if ($hasticketmanage) {
    \local_helpdesk\navigation::set_secondarynav();
} else {
    $PAGE->set_secondary_navigation(false);
}

$PAGE->navbar->add(get_string("tickets", "local_helpdesk"),
    new moodle_url("/local/helpdesk/"));

if ($action == "add") {
    if (!$cancreate) {
        throw new required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
    }
    $controller = new ticket_controller();
    $controller->insert_ticket();
} else if ($action == "edit") {
    $controller = new ticket_controller();
    $controller->update_ticket($ticketid);
}

if ($hascategorymanage && !$DB->record_exists("local_helpdesk_category", [])) {
    redirect(new moodle_url("/local/helpdesk/categories.php?actionform=add"),
        get_string("createcategoryfirst", "local_helpdesk"), null, "warning");
}
$templatecontext = (new \local_helpdesk\local\ticket_list_page())->prepare($context, $hasticketmanage, $canlistothers, $cancreate);

\local_helpdesk\output\page::header();
if (\local_helpdesk\mcp_banner::should_show()) {
    echo \local_helpdesk\mcp_banner::render($OUTPUT, $PAGE->url);
}

if ($hasticketmanage) {
    $counts = \local_helpdesk\local\ticket_query::statistics($context, (int)$USER->id, (int)$templatecontext["courseid"]);
    $statuscounts = $counts["by_status"];
    $completed = ($statuscounts["closed"] ?? 0) + ($statuscounts["resolved"] ?? 0);
    $templatecontexttop = [
        "all_open_tickets" => $counts["total"] - $completed,
        "unanswered_tickets" => $statuscounts["open"] ?? 0,
        "completed_tickets" => $completed,
        "urgent_tickets" => $counts["urgent_open"],
    ];
    echo $OUTPUT->render_from_template("local_helpdesk/index-top", $templatecontexttop);
}
echo $OUTPUT->render_from_template("local_helpdesk/index", $templatecontext);
$PAGE->requires->js_call_amd("local_helpdesk/index", "init");

\local_helpdesk\output\page::finish();
