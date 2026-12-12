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
 * Helpdesk workflow regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\department_service;
use local_helpdesk\local\staff_service;
use local_helpdesk\local\team_service;
use local_helpdesk\local\ticket_assignment;
use local_helpdesk\local\ticket_history;
use local_helpdesk\local\ticket_lock;
use local_helpdesk\local\ticket_workflow;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Exercise the actual state machine, routing and scheduled closure.
 *
 * @covers \local_helpdesk\local\ticket_workflow
 * @covers \local_helpdesk\local\ticket_assignment
 * @covers \local_helpdesk\local\ticket_lock
 * @covers \local_helpdesk\local\ticket_history
 * @covers \local_helpdesk\model\ticket
 * @covers \local_helpdesk\task\close_tickets
 */
final class workflow_test extends advanced_testcase {
    /**
     * Create an independent category, team and legacy-compatible unassigned ticket.
     *
     * @param string $name Name.
     * @param int $owner Requester ID.
     * @return array
     */
    private function fixture(string $name, int $owner): array {
        $departments = new department_service();
        $departmentid = $departments->save(0, $name, "", 0);
        $category = new category(["name" => $name, "description" => "", "createdat" => time()]);
        $category->save();
        $departments->associate($category->get_id(), $departmentid, 0, 0);
        $teams = new team_service();
        $teamid = $teams->save(0, $departmentid, "{$name} team", "", 0);
        $teams->set_category($teamid, $category->get_id(), true);
        $item = new ticket([
            "userid" => $owner, "categoryid" => $category->get_id(), "subject" => $name,
            "description" => "Test", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $item->save();
        return [$item, $departmentid, (int)$category->get_id(), $teamid];
    }

    /**
     * Reply by the requester returns pending to progress, but not on-hold.
     */
    public function test_pending_and_onhold_reply(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item] = $this->fixture("Support", $owner->id);
        $this->assertSame(0, $item->get_assigneduserid());
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]));
        $item->change_status(ticket::STATUS_PENDING);
        $this->setUser($owner);
        ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($owner) {
            ticket_workflow::reply($fresh, (int)$owner->id, "More information");
        });
        $item->refresh();
        $this->assertSame(ticket::STATUS_PROGRESS, $item->get_status());
        $this->assertSame(0, $item->get_answeredat());
        $this->setAdminUser();
        $item->change_status(ticket::STATUS_ONHOLD);
        $this->setUser($owner);
        ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($owner) {
            ticket_workflow::reply($fresh, (int)$owner->id, "Waiting");
        });
        $item->refresh();
        $this->assertSame(ticket::STATUS_ONHOLD, $item->get_status());
        $this->assertEquals(3, $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]));
    }

    /**
     * Closing and reopening preserve legacy timestamps in the structured history.
     */
    public function test_reopen_preserves_prior_timestamps(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item] = $this->fixture("Support", $owner->id);
        $item->change_status(ticket::STATUS_RESOLVED);
        $resolved = $item->get_resolvedat();
        $item->change_status(ticket::STATUS_CLOSED);
        $closed = $item->get_closedat();
        $this->setUser($owner);
        ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_PROGRESS, "Still failing");
        $item->refresh();
        $this->assertSame(ticket::STATUS_PROGRESS, $item->get_status());
        $this->assertSame(0, $item->get_resolvedat());
        $this->assertSame(0, $item->get_closedat());
        $history = $DB->get_record("local_helpdesk_ticket_history", ["ticketid" => $item->get_id(), "action" => "reopen"]);
        $this->assertEquals($owner->id, $history->userid);
        $this->assertEquals("Still failing", $history->reason);
        $previous = json_decode($history->oldvalue, true);
        $this->assertEquals($resolved, $previous["resolvedat"]);
        $this->assertEquals($closed, $previous["closedat"]);
    }

    /**
     * Closed tickets cannot be reopened without justification.
     */
    public function test_reopen_requires_reason(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item] = $this->fixture("Support", $owner->id);
        $item->change_status(ticket::STATUS_CLOSED);
        $this->expectException(\moodle_exception::class);
        ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_PROGRESS);
    }

    /**
     * A requester cannot impose an operational hold on a ticket.
     */
    public function test_requester_cannot_set_onhold(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item] = $this->fixture("Support", $owner->id);
        $this->setUser($owner);
        $this->expectException(\required_capability_exception::class);
        ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_ONHOLD);
    }

    /**
     * Assignment and transfer preserve the requester and never grant global authority.
     */
    public function test_assignment_and_transfer(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $agent = $this->getDataGenerator()->create_user();
        [$item, $department, $category, $team] = $this->fixture("Support", $owner->id);
        [, , $destination] = $this->fixture("Finance", $owner->id);
        (new team_service())->add_members($team, [$agent->id]);
        (new staff_service())->change($agent->id, "enable");
        ticket_assignment::assign((int)$item->get_id(), $category, $team, (int)$agent->id, ticket_history::fingerprint($item));
        $item->refresh();
        $this->assertEquals($department, $item->get_departmentid());
        $this->assertEquals($team, $item->get_teamid());
        $this->assertEquals($agent->id, $item->get_assigneduserid());
        $this->assertGreaterThan(0, $item->get_assignedat());
        $this->assertFalse(access::can_manage_all(context_system::instance(), $agent->id));
        ticket_assignment::assign((int)$item->get_id(), $destination, 0, 0, ticket_history::fingerprint($item), "Transfer");
        $item->refresh();
        $this->assertEquals($destination, $item->get_categoryid());
        $this->assertSame(0, $item->get_assigneduserid());
        $this->assertSame(0, $item->get_teamid());
        $this->assertEquals($owner->id, $item->get_userid());
        $this->assertFalse(access::can_view_ticket($item, context_system::instance(), $agent->id));
        $this->assertEquals(2, $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]));
    }

    /**
     * An agent cannot transfer a ticket to a category outside the authorised scope.
     */
    public function test_cross_department_transfer_denied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $agent = $this->getDataGenerator()->create_user();
        [$item, , , $team] = $this->fixture("Support", $owner->id);
        [, , $destination] = $this->fixture("Finance", $owner->id);
        (new team_service())->add_members($team, [$agent->id]);
        (new staff_service())->change($agent->id, "enable");
        $this->setUser($agent);
        $this->expectException(\required_capability_exception::class);
        ticket_assignment::assign((int)$item->get_id(), $destination, 0, 0, ticket_history::fingerprint($item));
    }

    /**
     * An unqualified user cannot become an assignee merely through a submitted ID.
     */
    public function test_invalid_agent_denied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item, , $category, $team] = $this->fixture("Support", $owner->id);
        $this->expectException(\moodle_exception::class);
        ticket_assignment::assign((int)$item->get_id(), $category, $team, (int)$owner->id, ticket_history::fingerprint($item));
    }

    /**
     * Database numeric strings and model integers describe the same workflow state.
     */
    public function test_fingerprint_is_independent_of_database_numeric_types(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item] = $this->fixture("Support", $owner->id);
        $record = $DB->get_record("local_helpdesk_ticket", ["id" => $item->get_id()], "*", MUST_EXIST);
        $numericfields = ["id", "categoryid", "departmentid", "teamid", "assigneduserid", "updatedat"];
        $integers = clone $record;
        $strings = clone $record;
        foreach ($numericfields as $field) {
            $integers->$field = (int)$record->$field;
            $strings->$field = (string)(int)$record->$field;
        }
        $expected = ticket_history::fingerprint($item);
        $this->assertSame($expected, ticket_history::fingerprint(new ticket($integers)));
        $this->assertSame($expected, ticket_history::fingerprint(new ticket($strings)));
        $item->change_status(ticket::STATUS_PROGRESS);
        $this->assertNotSame($expected, ticket_history::fingerprint($item));
    }

    /**
     * A stale confirmation is rejected even when two writes occur in the same second.
     */
    public function test_stale_assignment_denied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$item, , $category, $team] = $this->fixture("Support", $owner->id);
        $expected = ticket_history::fingerprint($item);
        $item->change_status(ticket::STATUS_PROGRESS);
        $this->expectException(\moodle_exception::class);
        ticket_assignment::assign((int)$item->get_id(), $category, $team, 0, $expected);
    }

    /**
     * Scheduled closure acts only on tickets still resolved beyond the original threshold.
     */
    public function test_cron_does_not_close_waiting_tickets(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [$resolved] = $this->fixture("Resolved", $owner->id);
        [$pending] = $this->fixture("Pending", $owner->id);
        [$onhold] = $this->fixture("On hold", $owner->id);
        $resolved->change_status(ticket::STATUS_RESOLVED);
        $pending->change_status(ticket::STATUS_PENDING);
        $onhold->change_status(ticket::STATUS_ONHOLD);
        foreach ([$resolved, $pending, $onhold] as $item) {
            $DB->set_field("local_helpdesk_ticket", "resolvedat", time() - 3 * DAYSECS, ["id" => $item->get_id()]);
        }
        (new \local_helpdesk\task\close_tickets())->execute();
        $resolved->refresh();
        $pending->refresh();
        $onhold->refresh();
        $this->assertSame(ticket::STATUS_CLOSED, $resolved->get_status());
        $this->assertSame(ticket::STATUS_PENDING, $pending->get_status());
        $this->assertSame(ticket::STATUS_ONHOLD, $onhold->get_status());
    }
}
