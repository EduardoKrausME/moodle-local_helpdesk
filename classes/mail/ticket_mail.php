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
 * Ticket email notifications.
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\mail;

use local_helpdesk\local\ticket_lock;
use local_helpdesk\model\category_users;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;
use local_helpdesk\util\files;
use local_kopere_dashboard\output\events\event_info;

/**
 * Ticket mail service.
 */
class ticket_mail {

    /**
     * Build the common event variables used by helpdesk email templates.
     *
     * @param ticket $ticket
     * @param string $text
     * @param array $attachments
     * @return object
     */
    private function build_event(ticket $ticket, $text, array $attachments) {
        global $OUTPUT, $CFG;

        return (object)[
            "categoryname" => $ticket->get_category()->get_name(),
            "categorylink" => $OUTPUT->render_from_template("local_helpdesk/mail-link", [
                "link" => "{$CFG->wwwroot}/local/helpdesk/?find_category={$ticket->get_categoryid()}",
                "text" => $ticket->get_category()->get_name(),
            ]),
            "subjectname" => $ticket->get_subject(),
            "subjectlink" => $OUTPUT->render_from_template("local_helpdesk/mail-link", [
                "link" => "{$CFG->wwwroot}/local/helpdesk/ticket.php?id={$ticket->get_idkey()}",
                "text" => $ticket->get_subject(),
            ]),
            "helpdesk" => $OUTPUT->render_from_template("local_helpdesk/mail-link", [
                "link" => "{$CFG->wwwroot}/local/helpdesk/",
                "text" => get_string("pluginname", "local_helpdesk"),
            ]),
            "tiketidname" => $ticket->get_idkey(),
            "tiketidlink" => $OUTPUT->render_from_template("local_helpdesk/mail-link", [
                "link" => "{$CFG->wwwroot}/local/helpdesk/ticket.php?id={$ticket->get_idkey()}",
                "text" => $ticket->get_idkey(),
            ]),
            "text" => $text,
            "attachment" => $OUTPUT->render_from_template("local_helpdesk/mail-attachment", [
                "responsefiles_count" => count($attachments),
                "responsefiles" => $attachments,
            ]),
        ];
    }

    /**
     * Send new ticket notification.
     *
     * @param ticket $ticket
     */
    public function send_ticket(ticket $ticket) {
        ticket_lock::run((int)$ticket->get_id(), function(ticket $fresh) {
            $this->deliver_ticket($fresh);
        });
    }

    /**
     * Deliver using the current category under the same lock as transfers.
     *
     * @param ticket $ticket Fresh locked ticket.
     * @return void
     */
    private function deliver_ticket(ticket $ticket): void {
        $sendevents = new send_message();
        $files = files::all("ticket", $ticket->get_id());
        $sendevents->set_event($this->build_event($ticket, $ticket->get_description(), $files));

        $kopereevent = new event_info();
        $kopereevent->userfrom = "admin";
        $kopereevent->subject = get_string("mailticket_subject", "local_helpdesk");

        $kopereevent->message = get_string("mailticket_create_message", "local_helpdesk");
        $sendevents->set_event_info($kopereevent);
        $categoryusers = $this->authorised_recipients($ticket);
        $sendevents->send_mail($ticket, $categoryusers);

        $kopereevent->message = get_string("mailticket_user_message", "local_helpdesk");
        $sendevents->set_event_info($kopereevent);
        $context = \local_helpdesk\access::ticket_context($ticket);
        if ($context && \local_helpdesk\access::can_view_ticket($ticket, $context, (int)$ticket->get_userid())) {
            $sendevents->send_mail($ticket, [new category_users(["userid" => $ticket->get_userid()])]);
        }
    }

    /**
     * Send response notification.
     *
     * @param ticket $ticket
     * @param response $response
     */
    public function send_response(ticket $ticket, response $response) {
        ticket_lock::run((int)$ticket->get_id(), function(ticket $fresh) use ($response) {
            $reply = \local_helpdesk\model\response::get_by_id($response->get_id());
            if ($reply && (int)$reply->get_ticketid() === (int)$fresh->get_id()
                    && \local_helpdesk\local\response_visibility::is_public($reply)) {
                $this->deliver_response($fresh, $reply);
            }
        });
    }

    /**
     * Deliver a persisted reply to the current authorised recipients.
     *
     * @param ticket $ticket Fresh locked ticket.
     * @param response $response Fresh reply.
     * @return void
     */
    private function deliver_response(ticket $ticket, response $response): void {
        $sendevents = new send_message();
        $files = files::all("response", $response->get_id());
        $sendevents->set_event($this->build_event($ticket, $response->get_message(), $files));

        $kopereevent = new event_info();
        $kopereevent->userfrom = "admin";
        $kopereevent->subject = "Re: " . get_string("mailticket_subject", "local_helpdesk");

        $kopereevent->message = get_string("mailticket_update_message", "local_helpdesk");
        $sendevents->set_event_info($kopereevent);
        $categoryusers = $this->authorised_recipients($ticket);
        $sendevents->send_mail($ticket, $categoryusers);

        $kopereevent->message = get_string("mailticket_user_message", "local_helpdesk");
        $sendevents->set_event_info($kopereevent);
        $context = \local_helpdesk\access::ticket_context($ticket);
        if ($context && \local_helpdesk\access::can_view_ticket($ticket, $context, (int)$ticket->get_userid())) {
            $sendevents->send_mail($ticket, [new category_users(["userid" => $ticket->get_userid()])]);
        }
    }

    /**
     * Remind the support users assigned to the ticket category when no support answer
     * has been registered after three days. The ticket owner is not emailed by this task.
     *
     * @param ticket $ticket
     */
    public function send_unanswered_reminder(ticket $ticket) {
        $sendevents = new send_message();
        $files = files::all("ticket", $ticket->get_id());
        $sendevents->set_event($this->build_event($ticket, $ticket->get_description(), $files));

        $kopereevent = new event_info();
        $kopereevent->userfrom = "admin";
        $kopereevent->subject = get_string("mailticket_reminder_subject", "local_helpdesk");
        $kopereevent->message = get_string("mailticket_reminder_message", "local_helpdesk");
        $sendevents->set_event_info($kopereevent);

        $categoryusers = $this->authorised_recipients($ticket);
        $sendevents->send_mail($ticket, $categoryusers);
    }

    /**
     * Preserve category recipient configuration while enforcing actual ticket access.
     *
     * @param ticket $ticket Ticket.
     * @return array
     */
    private function authorised_recipients(ticket $ticket): array {
        $context = \local_helpdesk\access::ticket_context($ticket);
        if (!$context) {
            return [];
        }
        $recipients = category_users::get_all(null, ["categoryid" => $ticket->get_categoryid()]);
        return array_filter($recipients, static function(category_users $recipient) use ($ticket, $context): bool {
            return \local_helpdesk\access::can_view_ticket($ticket, $context, $recipient->get_userid());
        });
    }

}
