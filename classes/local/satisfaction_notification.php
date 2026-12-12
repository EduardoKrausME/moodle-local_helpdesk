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
 * Deduplicated satisfaction invitations.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Deliver at most one invitation per cycle through Moodle messaging.
 */
final class satisfaction_notification {
    /**
     * Process a bounded number of committed offers.
     *
     * @return void
     */
    public static function process(): void {
        global $DB;
        if (!get_config("local_helpdesk", "satisfactionenabled") || !get_config("local_helpdesk", "satisfactioninvite")) {
            return;
        }
        $records = $DB->get_records_select("local_helpdesk_satisfaction",
            "invite = 0 AND endedat = 0 AND rating IS NULL AND expiresat >= :now",
            ["now" => time()], "id", "id, ticketid", 0, 100);
        foreach ($records as $record) {
            try {
                // Commit the claim before dispatch to avoid a duplicate even after uncertain delivery.
                $claimed = ticket_lock::run((int)$record->ticketid, static function(ticket $item) use ($record, $DB) {
                    $cycle = satisfaction_cycle::current($item);
                    if (!$cycle || (int)$cycle->id !== (int)$record->id || $cycle->invite) {
                        return false;
                    }
                    $eligible = satisfaction_cycle::eligible($item, $cycle, (int)$cycle->userid);
                    $DB->set_field("local_helpdesk_satisfaction", "invite", $eligible ? 1 : 2, ["id" => $cycle->id]);
                    return $eligible;
                });
                if ($claimed) {
                    ticket_lock::run((int)$record->ticketid, static function(ticket $item) use ($record) {
                        $cycle = satisfaction_cycle::current($item);
                        if ($cycle && (int)$cycle->id === (int)$record->id
                                && get_config("local_helpdesk", "satisfactioninvite")
                                && satisfaction_cycle::eligible($item, $cycle, (int)$cycle->userid)) {
                            self::send($item, (int)$cycle->userid);
                        }
                    });
                }
            } catch (\dml_missing_record_exception $exception) {
                // The ticket was deleted after selection.
                continue;
            } catch (\Exception $exception) {
                // Do not retry an uncertain external delivery or log personal content.
                mtrace("Helpdesk satisfaction invitation could not be processed.");
            }
        }
    }

    /**
     * Use the existing Kopere Dashboard message provider, with no conversation content.
     *
     * @param ticket $item Ticket.
     * @param int $userid Recipient.
     * @return void
     */
    private static function send(ticket $item, int $userid): void {
        global $DB;
        $user = $DB->get_record("user", ["id" => $userid, "deleted" => 0], "*", MUST_EXIST);
        $url = new \moodle_url("/local/helpdesk/ticket.php", ["id" => $item->get_idkey()]);
        $manager = get_string_manager();
        $message = new \core\message\message();
        $message->component = "local_kopere_dashboard";
        $message->name = "local_kopere_dashboard_messages";
        $message->userfrom = \core_user::get_noreply_user();
        $message->userto = $user;
        $message->courseid = $item->get_courseid() ?: SITEID;
        $message->notification = 1;
        $message->subject = $manager->get_string("satisfactioninvitesubject", "local_helpdesk", null, $user->lang);
        $message->fullmessage = $manager->get_string("satisfactioninvitetext", "local_helpdesk", $url->out(false), $user->lang);
        $message->fullmessageformat = FORMAT_PLAIN;
        $message->fullmessagehtml = "";
        $message->smallmessage = $message->subject;
        $message->contexturl = $url->out(false);
        $message->contexturlname = $message->subject;
        message_send($message);
    }
}
