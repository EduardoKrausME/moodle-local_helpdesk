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

namespace local_helpdesk\form;

use context_system;
use local_helpdesk\access;
use local_helpdesk\mail\ticket_mail;
use moodle_url;
use local_helpdesk\model\ticket;

/**
 * Class ticket_controller
 *
 * @package local_helpdesk\form
 */
class ticket_controller {

    /**
     * Exibe o formulário para adicionar um ticket.
     *
     * @throws \moodle_exception
     * @throws \core\exception\moodle_exception
     */
    public function insert_ticket() {
        global $PAGE, $OUTPUT, $USER, $DB;

        if (!access::can_create($PAGE->context)) {
            throw new \required_capability_exception($PAGE->context, "local/helpdesk:view", "nopermissions", "");
        }

        $hasticketmanage = access::can_manage_all(context_system::instance());
        $form = new ticket_form(null, ["has_ticketmanage" => $hasticketmanage]);

        if ($form->is_cancelled()) {
            redirect(new moodle_url("/local/helpdesk/index.php"));
        } else if ($data = $form->get_data()) {
            $actual = !empty($data->courseid) ? \context_course::instance((int)$data->courseid, MUST_EXIST)
                : context_system::instance();
            if (!access::can_create($actual)
                    || (!empty($data->courseid) && !access::can_manage_all($actual)
                        && !can_access_course(get_course((int)$data->courseid), $USER))
                    || !$DB->record_exists("local_helpdesk_category", ["id" => (int)$data->categoryid])
                    || (!empty($data->find_user) && $hasticketmanage && !access::can_manage_all($actual))) {
                throw new \required_capability_exception($actual, "local/helpdesk:view", "nopermissions", "");
            }
            $ticket = new ticket([
                "userid" => $hasticketmanage && !empty($data->find_user)
                    ? (int)$data->find_user : (int)$USER->id,
                "courseid" => $data->courseid,
                "categoryid" => $data->categoryid,
                "subject" => $data->subject,
                "description" => $data->description["text"],
                "status" => ticket::STATUS_OPEN,
                "priority" => $data->priority,
                "createdat" => time(),
                "updatedat" => time(),
            ]);
            \local_helpdesk\local\ticket_assignment::create($ticket, (int)$USER->id);

            $context = \context_system::instance();
            if ($data->attachment) {
                $options = [
                    "subdirs" => true,
                    "embed" => true,
                ];
                file_save_draft_area_files($data->attachment, $context->id,
                    "local_helpdesk", "ticket", $ticket->get_id(), $options);
            }

            $mail = new ticket_mail();
            $mail->send_ticket($ticket);

            redirect(new moodle_url("/local/helpdesk/index.php"));
        } else {
            $form->set_data([
                "action" => "add",
                "find_user" => $USER->id,
                "courseid" => optional_param("courseid", 0, PARAM_INT),
            ]);
        }

        $PAGE->set_title(get_string("addticket", "local_helpdesk"));
        $PAGE->set_heading(get_string("addticket", "local_helpdesk"));
        \local_helpdesk\output\page::header();
        $form->display();
        \local_helpdesk\output\page::finish();
        die;
    }

    /**
     * Exibe o formulário para editar um ticket existente.
     *
     * @param string $ticketid
     *
     * @throws \coding_exception
     * @throws \core\exception\moodle_exception
     * @throws \dml_exception
     * @throws \moodle_exception
     */
    public function update_ticket($ticketid) {
        global $PAGE, $OUTPUT, $USER;

        $ticket = ticket::get_by_id($ticketid);
        if (!$ticket) {
            throw new \moodle_exception("ticketnotfound", "local_helpdesk");
        }
        access::require_manage_ticket($ticket);
        $actual = access::ticket_context($ticket);
        $PAGE->set_context($actual);

        $form = new ticket_form(null, ["ticket" => $ticket]);

        if ($form->is_cancelled()) {
            redirect(new moodle_url("/local/helpdesk/index.php"));
        } else if ($data = $form->get_data()) {
            \local_helpdesk\local\ticket_lock::run((int)$ticket->get_id(),
                static function(ticket $item) use ($data, $USER) {
                    access::require_manage_ticket($item, (int)$data->categoryid);
                    if ((int)$item->get_categoryid() !== (int)$data->categoryid) {
                        \local_helpdesk\local\ticket_assignment::apply($item, (int)$data->categoryid, 0, 0, (int)$USER->id);
                    }
                    $item->set_subject($data->subject);
                    $item->set_description($data->description["text"]);
                    $item->change_priority($data->priority);
                    $item->set_updatedat(time());
                    $item->save();
                    if ($data->attachment) {
                        file_save_draft_area_files($data->attachment, context_system::instance()->id,
                            "local_helpdesk", "ticket", $item->get_id(), ["subdirs" => true, "embed" => true]);
                    }
                }, true);

            redirect(new moodle_url("/local/helpdesk/index.php"));
        } else {
            $context = context_system::instance();
            $draftitemid = file_get_submitted_draft_itemid("attachment");
            file_prepare_draft_area($draftitemid, $context->id,
                "local_helpdesk", "ticket", $ticket->get_id(), [
                    "subdirs" => true,
                    "embed" => true,
                ]);

            $form->set_data([
                "id" => $ticket->get_id(),
                "categoryid" => $ticket->get_categoryid(),
                "subject" => $ticket->get_subject(),
                "description" => [
                    "text" => $ticket->get_description(),
                ],
                "status" => $ticket->get_status(),
                "priority" => $ticket->get_priority(),
                "createdat" => $ticket->get_createdat(),
                "updatedat" => $ticket->get_updatedat(),
                "attachment" => $draftitemid,
                "action" => "edit",
            ]);
        }

        $PAGE->set_title(get_string("editticket", "local_helpdesk"));
        $PAGE->set_heading(get_string("editticket", "local_helpdesk"));
        \local_helpdesk\output\page::header();
        $form->display();
        \local_helpdesk\output\page::finish();
        die;
    }
}
