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
use local_helpdesk\model\ticket;
use local_helpdesk\local\central_return;
use local_helpdesk\local\ticket_detail_page;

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
$returntoken = central_return::request();
$ticketurl = central_return::ticket_url((int)$ticket->get_idkey(), $returntoken);
$PAGE->set_url($ticketurl);
$PAGE->set_title($ticket->get_subject());
$PAGE->set_heading($ticket->get_subject());

$hasticketmanage = access::can_manage_ticket($ticket, $context);
$canreply = access::can_reply($ticket, $context);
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
        central_return::url($returntoken));
    $PAGE->navbar->add($ticket->get_subject(),
        $ticketurl);
    $PAGE->navbar->add(get_string("deleteticket", "local_helpdesk"));

    if (data_submitted() && hash_equals(md5($ticket->get_id() . sesskey()), optional_param("confirm", "", PARAM_TEXT))) {
        require_sesskey();

        \local_helpdesk\local\ticket_lock::run((int)$ticket->get_id(), static function(ticket $item) {
            access::require_manage_ticket($item);
            $item->delete();
        });

        redirect(central_return::url($returntoken),
            get_string("deletesuccessticket", "local_helpdesk"), null,
            \core\output\notification::NOTIFY_SUCCESS);
    }

    \local_helpdesk\output\page::header();

    $cancelurl = $ticketurl;
    $continueurl = central_return::ticket_url((int)$ticket->get_idkey(), $returntoken,
        [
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

if ($action === "satisfaction" && data_submitted()) {
    require_sesskey();
    \local_helpdesk\local\satisfaction::submit((int)$ticket->get_id(), required_param("cycle", PARAM_INT),
        required_param("rating", PARAM_INT), optional_param("feedback", "", PARAM_RAW_TRIMMED));
    redirect($ticketurl, get_string("satisfactionthanks", "local_helpdesk"));
}

if ($action === "claim" && data_submitted()) {
    require_sesskey();
    \local_helpdesk\local\ticket_distribution::claim((int)$ticket->get_id(),
        required_param("claimteam", PARAM_INT), required_param("expected", PARAM_ALPHANUM));
    redirect($ticketurl, get_string("distributionclaimed", "local_helpdesk"));
}

$newstatus = optional_param("newstatus", false, PARAM_TEXT);
if ($newstatus && data_submitted() && in_array($newstatus, [ticket::STATUS_CLOSED, ticket::STATUS_RESOLVED], true)) {
    if (!$canreply) {
        throw new required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
    }
    require_sesskey();
    \local_helpdesk\local\ticket_workflow::transition((int)$ticket->get_id(), $newstatus, "",
        (int)$USER->id, required_param("expected", PARAM_ALPHANUM));
    redirect($ticketurl);
}

$PAGE->navbar->add(get_string("tickets", "local_helpdesk"),
    central_return::url($returntoken));
$PAGE->navbar->add($ticket->get_subject(),
    $ticketurl);

$property = optional_param("property", "", PARAM_ALPHA);
if ($property !== "" && data_submitted()) {
    require_sesskey();
    ticket_detail_page::update($ticket, $property, required_param("value", PARAM_ALPHA),
        required_param("expected", PARAM_ALPHANUM));
    redirect($ticketurl, get_string("workflowsaved", "local_helpdesk"));
}

$noteform = null;
if ($action === "internalnote" || \local_helpdesk\local\response_visibility::can_add($ticket)) {
    if (!\local_helpdesk\local\response_visibility::can_add($ticket)) {
        throw new required_capability_exception($context, "local/helpdesk:addinternalnotes", "nopermissions", "");
    }
    require_once($CFG->libdir . "/formslib.php");
    $noteform = new \local_helpdesk\form\internal_note_form(new moodle_url("/local/helpdesk/ticket.php"));
    if ($noteform->is_cancelled()) {
        redirect($ticketurl);
    } else if ($notedata = $noteform->get_data()) {
        require_sesskey();
        \local_helpdesk\local\internal_notes::add((int)$ticket->get_id(), $notedata->notemessage["text"],
            (int)$notedata->noteattachment);
        redirect($ticketurl, get_string("internalnotesaved", "local_helpdesk"));
    }
    $noteform->set_data(["id" => $ticket->get_idkey(), "central" => $returntoken]);
}
$form = null;
if (!$ticket->has_closed() && $canreply && $action !== "internalnote") {
    $form = (new response_controller())->prepare($ticket, $hasticketmanage, $returntoken,
        optional_param("cannedid", 0, PARAM_INT));
}
$templatecontext = ticket_detail_page::prepare($ticket, $returntoken,
    optional_param("conversationpage", 0, PARAM_INT), optional_param("snapshot", 0, PARAM_INT),
    optional_param("attachmentpage", 0, PARAM_INT));

\local_helpdesk\output\page::header();
if ($form) {
    $templatecontext["responseform"] = $form->render();
    if ($hasticketmanage) {
        $templatecontext["cannedsearch"] = optional_param("cannedsearch", "", PARAM_TEXT);
        $templatecontext["cannedoptions"] = \local_helpdesk\local\canned_responses::options(
            $ticket, $templatecontext["cannedsearch"]
        );
        $templatecontext["cannedurl"] = (new moodle_url("/local/helpdesk/canned.php"))->out(true);
        $templatecontext["showcanned"] = true;
        $templatecontext["cannedopen"] = $templatecontext["cannedsearch"] !== ""
            || optional_param("cannedid", 0, PARAM_INT) > 0;
    }
}
if ($noteform) {
    $templatecontext["noteform"] = $noteform->render();
    $templatecontext["noteopen"] = $action === "internalnote";
}
echo $OUTPUT->render_from_template("local_helpdesk/ticket", $templatecontext);
$PAGE->requires->js_call_amd("local_helpdesk/ticket", "init");

\local_helpdesk\output\page::finish();
