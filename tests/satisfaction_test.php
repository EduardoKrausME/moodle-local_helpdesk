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
 * Satisfaction survey regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\satisfaction;
use local_helpdesk\local\satisfaction_cycle;
use local_helpdesk\local\satisfaction_notification;
use local_helpdesk\local\ticket_assignment;
use local_helpdesk\local\ticket_workflow;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Verify survey cycles, authorization, expiry, notifications and reporting.
 *
 * @covers \local_helpdesk\local\satisfaction
 * @covers \local_helpdesk\local\satisfaction_cycle
 * @covers \local_helpdesk\local\satisfaction_notification
 * @covers \local_helpdesk\local\ticket_workflow
 * @covers \local_helpdesk\event\satisfaction_created
 */
final class satisfaction_test extends advanced_testcase {
    /**
     * Create an open conversation owned by a normal user.
     *
     * @return array
     */
    private function fixture(): array {
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $category = new category(["name" => "Survey category", "description" => "", "createdat" => time()]);
        $category->save();
        $item = new ticket([
            "userid" => $owner->id, "categoryid" => $category->get_id(), "subject" => "Survey example",
            "description" => "Private ticket", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        ticket_assignment::create($item, (int)$owner->id);
        return [$item, $owner];
    }

    /**
     * Resolve using the common workflow.
     *
     * @param ticket $item Ticket.
     * @param string $status Target.
     * @return void
     */
    private function resolve(ticket $item, string $status = ticket::STATUS_RESOLVED): void {
        $this->setAdminUser();
        ticket_workflow::transition((int)$item->get_id(), $status);
        $item->refresh();
    }

    /**
     * Disabled by default, with no retroactive offers after enabling.
     */
    public function test_default_disabled(): void {
        global $DB;
        $this->resetAfterTest();
        [$item, $owner] = $this->fixture();
        $this->resolve($item);
        set_config("satisfactionenabled", 1, "local_helpdesk");
        $this->resolve($item, ticket::STATUS_CLOSED);
        $this->setUser($owner);
        $this->assertSame([], satisfaction::presentation($item, ""));
        $this->assertFalse($DB->record_exists("local_helpdesk_satisfaction", []));
    }

    /**
     * One response per cycle; closing a resolved ticket does not create a second offer.
     */
    public function test_cycles_and_duplicate(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        [$item, $owner] = $this->fixture();
        $this->resolve($item);
        $first = satisfaction_cycle::current($item);
        $this->assertEquals(1, $first->cycle);
        $this->assertEquals(30 * DAYSECS, $first->expiresat - $first->offeredat);
        $this->setUser($owner);
        satisfaction::submit((int)$item->get_id(), 1, 4, "Good support");
        try {
            satisfaction::submit((int)$item->get_id(), 1, 5, "Duplicate");
            $this->fail("Duplicate rating accepted");
        } catch (\moodle_exception $error) {
            $this->assertSame("satisfactionunavailable", $error->errorcode);
        }
        $this->resolve($item, ticket::STATUS_CLOSED);
        $this->assertEquals(1, $DB->count_records("local_helpdesk_satisfaction"));
        ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_PROGRESS, "More help needed");
        $item->refresh();
        $this->assertNull(satisfaction_cycle::current($item));
        $this->resolve($item);
        $second = satisfaction_cycle::current($item);
        $this->assertEquals(2, $second->cycle);
        $this->setUser($owner);
        satisfaction::submit((int)$item->get_id(), 2, 5, "");
        $this->assertEquals(4, $DB->get_field("local_helpdesk_satisfaction", "rating", ["id" => $first->id]));
        $this->assertEquals(5, $DB->get_field("local_helpdesk_satisfaction", "rating", ["id" => $second->id]));
    }

    /**
     * Even a manager cannot submit another user's rating.
     */
    public function test_nonowner_cannot_submit(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        [$item] = $this->fixture();
        $this->resolve($item);
        $this->expectExceptionMessage(get_string("satisfactionunavailable", "local_helpdesk"));
        satisfaction::submit((int)$item->get_id(), 1, 5, "");
    }

    /**
     * Expiry is determined at offer time, not by future setting changes.
     */
    public function test_expiry(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        set_config("satisfactiondays", 7, "local_helpdesk");
        [$item, $owner] = $this->fixture();
        $this->resolve($item);
        $offer = satisfaction_cycle::current($item);
        $this->assertEquals(7 * DAYSECS, $offer->expiresat - $offer->offeredat);
        set_config("satisfactiondays", 90, "local_helpdesk");
        $DB->set_field("local_helpdesk_satisfaction", "expiresat", time() - 1, ["id" => $offer->id]);
        $this->setUser($owner);
        $this->assertSame([], satisfaction::presentation($item, ""));
        $this->expectExceptionMessage(get_string("satisfactionunavailable", "local_helpdesk"));
        satisfaction::submit((int)$item->get_id(), 1, 5, "");
    }

    /**
     * Reopening invalidates a previously displayed form.
     */
    public function test_stale_cycle(): void {
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        [$item, $owner] = $this->fixture();
        $this->resolve($item);
        ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_PROGRESS, "Reopened");
        $this->resolve($item);
        $this->setUser($owner);
        $this->expectExceptionMessage(get_string("satisfactionunavailable", "local_helpdesk"));
        satisfaction::submit((int)$item->get_id(), 1, 5, "");
    }

    /**
     * Historical category and department remain independent of current routing.
     */
    public function test_snapshot_and_scope(): void {
        global $DB;
        $this->resetAfterTest();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        [$item, $owner] = $this->fixture();
        $original = (int)$item->get_categoryid();
        $this->resolve($item);
        $offer = satisfaction_cycle::current($item);
        $this->setUser($owner);
        satisfaction::submit((int)$item->get_id(), 1, 3, "Optional comment");
        $this->setAdminUser();
        $other = new category(["name" => "Other survey category", "description" => "", "createdat" => time()]);
        $other->save();
        // Model a later administrative routing change; the snapshot must never be recalculated.
        $DB->set_field("local_helpdesk_ticket", "categoryid", $other->get_id(), ["id" => $item->get_id()]);
        $item->refresh();
        $this->assertEquals($original, satisfaction_cycle::current($item)->categoryid);
        $agent = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $system = context_system::instance();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $role, $system->id);
        role_assign($role, $agent->id, $system->id);
        $this->setUser($agent);
        $this->assertFalse(satisfaction::can_review($item, $offer, (int)$agent->id));
        $this->assertSame([], satisfaction::presentation($item, ""));
        assign_capability("local/helpdesk:viewsatisfaction", CAP_ALLOW, $role, $system->id);
        $this->assertTrue(satisfaction::can_review($item, $offer, (int)$agent->id));
    }

    /**
     * Moving an unassigned category does not grant its new department access to historical feedback.
     */
    public function test_historical_department_scope(): void {
        global $DB;
        $this->resetAfterTest();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        [$item, $owner] = $this->fixture();
        $categoryid = (int)$item->get_categoryid();
        $departments = new \local_helpdesk\local\department_service();
        $old = $departments->save(0, "Original survey department", "", 0);
        $new = $departments->save(0, "New survey department", "", 0);
        $departments->associate($categoryid, $old, 0, 1);
        $this->resolve($item);
        $this->setUser($owner);
        satisfaction::submit((int)$item->get_id(), 1, 5, "Historical feedback");
        $offer = satisfaction_cycle::current($item);
        $this->assertEquals($old, $offer->departmentid);
        $this->setAdminUser();
        $agent = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $system = context_system::instance();
        assign_capability("local/helpdesk:ticketassist", CAP_ALLOW, $role, $system->id);
        assign_capability("local/helpdesk:viewsatisfaction", CAP_ALLOW, $role, $system->id);
        role_assign($role, $agent->id, $system->id);
        $DB->insert_record("local_helpdesk_category_user", (object)[
            "categoryid" => $categoryid, "userid" => $agent->id, "createdat" => time(),
        ]);
        $this->setUser($agent);
        $this->assertTrue(satisfaction::can_review($item, $offer, (int)$agent->id));
        $this->setAdminUser();
        $departments->associate($categoryid, $new, $old, 1);
        $this->assertTrue(satisfaction::can_review($item, $offer, (int)get_admin()->id));
        $this->setUser($agent);
        $this->assertTrue(access::can_manage_ticket($item, $system, (int)$agent->id));
        $this->assertFalse(satisfaction::can_review($item, $offer, (int)$agent->id));
        $this->assertSame([], satisfaction::presentation($item, ""));
        $this->setUser($owner);
        $this->assertCount(1, satisfaction::presentation($item, "")["ratings"]);
    }

    /**
     * Invite processing is idempotent even when resolved tickets subsequently close.
     */
    public function test_invitation_once(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        set_config("satisfactioninvite", 1, "local_helpdesk");
        [$item, $owner] = $this->fixture();
        $this->resolve($item);
        $sink = $this->redirectMessages();
        try {
            satisfaction_notification::process();
            $this->resolve($item, ticket::STATUS_CLOSED);
            satisfaction_notification::process();
            $messages = $sink->get_messages();
            $this->assertCount(1, $messages);
            $this->assertEquals($owner->id, reset($messages)->useridto);
            $this->assertEquals(1, $DB->get_field("local_helpdesk_satisfaction", "invite", ["ticketid" => $item->get_id()]));
        } finally {
            $sink->close();
        }
    }

    /**
     * BI uses the offered cycles denominator, not just the submitted ratings.
     */
    public function test_report_denominators(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        foreach ([5, 2, null] as $rating) {
            [$item, $owner] = $this->fixture();
            $this->resolve($item);
            if ($rating !== null) {
                $this->setUser($owner);
                satisfaction::submit((int)$item->get_id(), 1, $rating, "");
            }
        }
        $report = json_decode(file_get_contents($CFG->dirroot . "/local/helpdesk/db/files/page-satisfaction_reports.json"));
        $sql = str_replace("mdl_local_helpdesk_satisfaction", "{local_helpdesk_satisfaction}",
            $report->blocks[0]->elements[0]->commandsql);
        $stats = $DB->get_record_sql($sql);
        $this->assertEquals(3, $stats->offered);
        $this->assertEquals(2, $stats->answered);
        $this->assertEquals(3.5, (float)$stats->average);
        $this->assertEquals(50, (float)$stats->csat);
        $this->assertEqualsWithDelta(66.6667, (float)$stats->participation, 0.001);
        $this->assertSame("local/helpdesk:reportall", $report->capability);
    }
}
