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
 * Tests for Helpdesk notification template initialization.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use local_helpdesk\mail\send_message;
use local_helpdesk\model\ticket;
use local_kopere_dashboard\output\events\event_info;

/**
 * Test that Helpdesk initializes event templates before substituting tokens.
 *
 * @covers \local_helpdesk\mail\send_message
 */
final class send_message_test extends advanced_testcase {
    /**
     * A direct notification call must not bypass ticket authorisation.
     */
    public function test_send_mail_denies_unrelated_recipient(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $sender = new send_message();
        $sender->set_event((object)["id" => 42, "name" => "Private", "other" => []]);
        $eventinfo = new event_info();
        $eventinfo->subject = "Ticket {[event.id]}";
        $eventinfo->message = "Private message";
        $sender->set_event_info($eventinfo);
        $ticket = new ticket(["userid" => $owner->id, "courseid" => 0]);
        $sink = $this->redirectMessages();
        $sender->send_mail($ticket, [new \local_helpdesk\model\category_users(["userid" => $other->id])]);
        $this->assertCount(0, $sink->get_messages());
        $sink->close();
    }

    /**
     * A transferred ticket must not notify the previous category using a stale model.
     *
     * @covers \local_helpdesk\mail\ticket_mail
     * @covers \local_helpdesk\local\ticket_assignment
     */
    public function test_notification_reloads_transferred_ticket(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $oldagent = $this->getDataGenerator()->create_user();
        $newagent = $this->getDataGenerator()->create_user();
        $first = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "Previous category", "description" => "", "createdat" => time(),
        ]);
        $second = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "Current category", "description" => "", "createdat" => time(),
        ]);
        \local_helpdesk\local\legacy_category_service::change($first, [$oldagent->id], true);
        \local_helpdesk\local\legacy_category_service::change($second, [$newagent->id], true);
        $staff = new \local_helpdesk\local\staff_service();
        $staff->change($oldagent->id, "enable");
        $staff->change($newagent->id, "enable");
        $item = new ticket([
            "userid" => $owner->id, "categoryid" => $first, "subject" => "Transferred ticket",
            "description" => "Private content", "status" => ticket::STATUS_OPEN,
            "priority" => ticket::PRIORITY_MEDIUM, "createdat" => time(), "updatedat" => time(),
        ]);
        $item->save();
        \local_helpdesk\local\ticket_assignment::assign((int)$item->get_id(), (int)$second, 0, 0,
            \local_helpdesk\local\ticket_history::fingerprint($item));
        $this->assertEquals($first, $item->get_categoryid());
        $sink = $this->redirectMessages();
        try {
            (new \local_helpdesk\mail\ticket_mail())->send_ticket($item);
            $recipients = array_map("intval", array_column($sink->get_messages(), "useridto"));
            $this->assertNotContains((int)$oldagent->id, $recipients);
            $this->assertContains((int)$newagent->id, $recipients);
        } finally {
            $sink->close();
        }
    }

    /**
     * Both initial delivery and a reused sender should use the active templates.
     */
    public function test_send_mail_initializes_and_refreshes_templates(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $sender = new class extends send_message {
            /**
             * Expose the processed notification contents for assertions.
             *
             * @return array
             */
            public function processed_templates(): array {
                return [$this->subject, $this->message];
            }
        };

        $sender->set_event((object)[
            "id" => 42,
            "name" => "Printer",
            "other" => [],
        ]);

        $eventinfo = new event_info();
        $eventinfo->subject = "Ticket {[event.id]}";
        $eventinfo->message = "Created {[event.name]}";
        $sender->set_event_info($eventinfo);

        // An empty recipient list lets us exercise the templates without sending notifications.
        $ticket = new ticket(["courseid" => 0]);
        $sender->send_mail($ticket, []);
        $this->assertSame(["Ticket 42", "Created Printer"], $sender->processed_templates());

        $eventinfo->message = "Updated {[event.name]}";
        $sender->send_mail($ticket, []);
        $this->assertSame(["Ticket 42", "Updated Printer"], $sender->processed_templates());
    }
}
