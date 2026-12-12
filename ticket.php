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

use core\output\notification;
use local_helpdesk\access;
use local_helpdesk\form\response_controller;
use local_helpdesk\model\category;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;
use local_helpdesk\util\files;
use local_helpdesk\local\requester_profile;

require_once(__DIR__ . "/../../config.php");
require_once(__DIR__ . "/lib.php");

global $DB, $OUTPUT, $PAGE, $USER;

$ticketid = optional_param("id", false, PARAM_INT);
$action = optional_param("action", "", PARAM_ALPHA);

require_login();
$ticket = ticket::get_by_id($ticketid);

if (!$ticket) {
    echo $OUTPUT->header();
    $message = get_string("ticketnotfound", "local_helpdesk");
    echo $PAGE->get_renderer("core")->render(new notification($message, "danger"));
    echo $OUTPUT->footer();
    die;
}

$context = access::ticket_context($ticket);
if (!$context || !access::can_view_ticket($ticket, $context)) {
    throw new required_capability_exception($context ?? context_system::instance(), "local/helpdesk:viewall", "nopermissions", "");
}
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url("/local/helpdesk/ticket.php?id={$ticketid}"));
$PAGE->set_title($ticket->get_subject());
$PAGE->set_heading($ticket->get_subject());

$PAGE->requires->jquery();
$PAGE->requires->jquery_plugin("ui");
$PAGE->requires->jquery_plugin("ui-css");

$hasticketmanage = access::can_manage_ticket($ticket, $context);
$canreply = access::can_reply($ticket, $context);
$hasuserdetails = $hasticketmanage || (int)$USER->id === (int)$ticket->get_userid();
$hasticketdelete = is_siteadmin();

\local_helpdesk\output\page::start();

// Add HelpDesk secondary nav.
if ($hasticketmanage) {
    \local_helpdesk\navigation::set_secondarynav();
} else {
    $PAGE->set_secondary_navigation(false);
}


if ($action == "delete") {
    if (!$hasticketdelete) {
        throw new required_capability_exception($context, "moodle/site:config", "nopermissions", "");
    }

    $PAGE->set_title(get_string("deleteticket", "local_helpdesk"));
    $PAGE->set_heading(get_string("deleteticket", "local_helpdesk"));

    $PAGE->navbar->add(get_string("tickets", "local_helpdesk"),
        new moodle_url("/local/helpdesk/"));
    $PAGE->navbar->add($ticket->get_subject(),
        new moodle_url("/local/helpdesk/ticket.php?id={$ticketid}"));
    $PAGE->navbar->add(get_string("deleteticket", "local_helpdesk"));

    if (optional_param("confirm", "", PARAM_TEXT) == md5($ticket->get_id() . sesskey())) {
        require_sesskey();

        \local_helpdesk\local\ticket_lock::run((int)$ticket->get_id(), static function(ticket $item) {
            access::require_manage_ticket($item);
            $item->delete();
        });

        redirect(new moodle_url("/local/helpdesk/index.php"),
            get_string("deletesuccessticket", "local_helpdesk"), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }

    \local_helpdesk\output\page::header();

    $cancelurl = new moodle_url("/local/helpdesk/ticket.php", ["id" => $ticket->get_idkey()]);
    $continueurl = new moodle_url("/local/helpdesk/ticket.php",
        [
            "id" => $ticket->get_idkey(),
            "action" => "delete",
            "confirm" => md5($ticket->get_id() . sesskey()),
            "sesskey" => sesskey(),
        ]);
    $continuebutton = new \single_button($continueurl, get_string("delete"), "post", "danger");
    echo $OUTPUT->confirm(
        get_string("confirmdeleteticket", "local_helpdesk", $ticket->get_subject()),
        $continuebutton,
        $cancelurl);

    \local_helpdesk\output\page::finish();
    die;
}

$newstatus = optional_param("newstatus", false, PARAM_TEXT);
if ($newstatus && in_array($newstatus, [ticket::STATUS_CLOSED, ticket::STATUS_RESOLVED])) {
    if (!$canreply) {
        throw new required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
    }
    require_sesskey();
    $ticket->change_status($newstatus);
    redirect(new moodle_url("/local/helpdesk/ticket.php?id={$ticketid}"));
}

$PAGE->navbar->add(get_string("tickets", "local_helpdesk"),
    new moodle_url("/local/helpdesk/"));
$PAGE->navbar->add($ticket->get_subject(),
    new moodle_url("/local/helpdesk/ticket.php?id={$ticketid}"));

// Categorys.
$categorys = category::get_all(null, null, "name ASC");
$categoryoptions = [];
/** @var category $category */
foreach ($categorys as $category) {
    if ((int)$category->get_id() !== (int)$ticket->get_categoryid()
            && (!$hasticketmanage || !access::can_manage_category((int)$category->get_id(), $context))) {
        continue;
    }
    $categoryoptions[] = [
        "key" => $category->get_id(),
        "label" => $category->get_name(),
        "selected" => $ticket->get_categoryid() == $category->get_id() ? "selected" : "",
    ];
}

$requesterdetails = $hasuserdetails ? requester_profile::details($ticket) : [];
$requestercourses = $hasuserdetails ? requester_profile::courses($ticket) : [];

$templatecontext = [
    "status_options" => \local_helpdesk\local\ticket_workflow::options($ticket),
    "priority_options" => ticket::get_priority_options($ticket->get_priority()),
    "category_options" => $categoryoptions,
    "user" => $requesterdetails,
    "user_fullname" => fullname($ticket->get_user()),
    "user_picture" => (new user_picture($ticket->get_user()))->get_url($PAGE),

    "profile_fields" => $hasuserdetails
        ? array_values((new \local_helpdesk\local\profile_fields())->for_ticket($ticket)) : [],
    "has_userdetails" => $hasuserdetails,
    "has_requester_info" => !empty($requesterdetails),
    "has_requester_courses" => !empty($requestercourses),
    "requester_courses" => $requestercourses,
    "detail" => ["user" => $requesterdetails],

    "id" => $ticket->get_id(),
    "idkey" => $ticket->get_idkey(),
    "subject" => $ticket->get_subject(),
    "status" => $ticket->get_status(),
    "status_translated" => $ticket->get_status_translated(),
    "priority" => $ticket->get_priority(),
    "priority_translated" => $ticket->get_priority_translated(),
    "category" => $ticket->get_categoryid(),
    "category_translate" => $ticket->get_category()->get_name(),
    "createdat" => userdate($ticket->get_createdat()),
    "description" => $ticket->get_description(),

    "hasticketmanage" => $hasticketmanage,
    "has_workflow" => $hasticketmanage || ($canreply
        && in_array($ticket->get_status(), [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true)),
    "workflowurl" => (new moodle_url("/local/helpdesk/workflow.php", ["id" => $ticket->get_idkey()]))->out(true),
    "can_reply" => $canreply,
    "has_ticketdelete" => $hasticketdelete,
    "delete_url" => new moodle_url("/local/helpdesk/ticket.php", [
        "id" => $ticket->get_idkey(),
        "action" => "delete",
    ]),

    "responses" => [],
    "allfiles" => [],
];

$files = files::all("ticket", $ticket->get_id());
$templatecontext["ticketfiles_count"] = count($files);
$templatecontext["ticketfiles"] = array_values($files);
$templatecontext["allfiles"] = array_values($files);

$responses = response::get_all(null, ["ticketid" => $ticket->get_id()], "createdat ASC");
/** @var response $response */
foreach ($responses as $response) {

    $responsefiles = files::all("response", $response->get_id());
    $templatecontext["allfiles"] = array_merge($templatecontext["allfiles"], $responsefiles);

    $templatecontext["responses"][] = [
        "user" => $response->get_user(),
        "user_fullname" => fullname($response->get_user()),
        "user_picture" => (new user_picture($response->get_user()))->get_url($PAGE),

        "message" => $response->get_message(),
        "createdat" => userdate($response->get_createdat()),

        "responsefiles_count" => count($responsefiles),
        "responsefiles" => $responsefiles,

        "has_message" => $response->get_type() == response::TYPE_MESSAGE,
        "has_status" => $response->get_type() == response::TYPE_STATUS,
        "has_info" => $response->get_type() == response::TYPE_INFO,
    ];
}

$templatecontext["allfiles_count"] = count($templatecontext["allfiles"]);
$templatecontext["has_closed"] = $ticket->has_closed();

\local_helpdesk\output\page::header();

echo \html_writer::start_tag("div", ["class" => "ticket-details row"]);
echo \html_writer::start_tag("div", ["class" => "col-md-7 col-lg-8 col-xxl-9"]);

echo $OUTPUT->render_from_template("local_helpdesk/ticket", $templatecontext);

// Closed ticket not answered.
if ($ticket->get_status() != ticket::STATUS_CLOSED && $canreply) {
    echo \html_writer::start_tag("div", ["class" => "response-message card"]);
    $responsecontroller = new response_controller();
    $responsecontroller->insert_response($ticket, $hasticketmanage);
    echo \html_writer::end_tag("div");
} else if ($ticket->get_status() == ticket::STATUS_CLOSED) {
    $message = get_string("ticketclosed", "local_helpdesk");
    echo $PAGE->get_renderer("core")->render(new notification($message, "success"));
}

echo \html_writer::end_tag("div");
echo $OUTPUT->render_from_template("local_helpdesk/ticket-user", $templatecontext);
echo \html_writer::end_tag("div");

$PAGE->requires->js_call_amd("local_helpdesk/ticket", "init", [$ticket->get_idkey()]);

\local_helpdesk\output\page::finish();
