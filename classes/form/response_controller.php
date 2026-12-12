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
 * Helpdesk response controller.
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\form;

use local_helpdesk\access;
use local_helpdesk\mail\ticket_mail;
use local_helpdesk\model\ticket;

defined('MOODLE_INTERNAL') || die();

require_once("{$CFG->libdir}/formslib.php");

/**
 * Response controller.
 */
class response_controller {

    /**
     * Insert a ticket response.
     *
     * @param ticket $ticket
     * @param bool $hasticketmanage
     * @return void
     */
    public function insert_response($ticket, $hasticketmanage) {
        $this->prepare($ticket, $hasticketmanage)->display();
    }

    /**
     * Process the native form before any page output, returning it for rendering.
     *
     * @param ticket $ticket Ticket.
     * @param bool $hasticketmanage Management permission.
     * @param string $returntoken Central navigation state.
     * @param int $cannedid Selected response template, for a fresh draft only.
     * @return response_form
     */
    public function prepare(ticket $ticket, bool $hasticketmanage, string $returntoken = "", int $cannedid = 0): response_form {
        global $USER;

        $context = $ticket->get_courseid()
            ? \context_course::instance($ticket->get_courseid())
            : \context_system::instance();
        if (!access::can_reply($ticket, $context)) {
            throw new \required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
        }

        $returnurl = \local_helpdesk\local\central_return::ticket_url((int)$ticket->get_idkey(), $returntoken);
        $form = new response_form(new \moodle_url("/local/helpdesk/ticket.php"), [
            "ticket" => $ticket, "hasticketmanage" => $hasticketmanage,
        ]);

        if ($form->is_cancelled()) {
            redirect($returnurl);
        } else if ($data = $form->get_data()) {
            [$ticket, $response] = \local_helpdesk\local\ticket_lock::run((int)$ticket->get_id(),
                static function(ticket $item) use ($data, $USER): array {
                    $reply = \local_helpdesk\local\ticket_workflow::reply($item, (int)$USER->id,
                        clean_param($data->message["text"], PARAM_CLEANHTML));
                    if ($data->attachment) {
                        file_save_draft_area_files($data->attachment, \context_system::instance()->id,
                            "local_helpdesk", "response", $reply->get_id(), ["subdirs" => true, "embed" => true]);
                    }
                    if (isset($data->buttonar["resolvedbutton"])) {
                        \local_helpdesk\local\ticket_workflow::apply($item, ticket::STATUS_RESOLVED, (int)$USER->id);
                    }
                    if (isset($data->buttonar["closebutton"])) {
                        \local_helpdesk\local\ticket_workflow::apply($item, ticket::STATUS_CLOSED, (int)$USER->id);
                    }
                    return [$item, $reply];
                });
            (new ticket_mail())->send_response($ticket, $response);

            redirect($returnurl);
        } else {
            $defaults = [
                "id" => $ticket->get_idkey(),
                "idkey" => $ticket->get_idkey(),
                "central" => $returntoken,
            ];
            if ($cannedid && !data_submitted()) {
                $defaults["message"] = ["text" => \local_helpdesk\local\canned_responses::draft($ticket, $cannedid),
                    "format" => FORMAT_HTML];
            }
            $form->set_data($defaults);
        }

        return $form;
    }
}
