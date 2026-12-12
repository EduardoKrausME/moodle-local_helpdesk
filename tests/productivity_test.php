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
use local_helpdesk\local\bulk_operations;
use local_helpdesk\local\bulk_preview;
use local_helpdesk\local\canned_responses;
use local_helpdesk\local\department_service;
use local_helpdesk\local\staff_service;
use local_helpdesk\local\team_service;
use local_helpdesk\local\ticket_assignment;
use local_helpdesk\local\ticket_history;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Exercise scoped templates and confirmed batch execution.
 *
 * @covers \local_helpdesk\local\canned_responses
 * @covers \local_helpdesk\local\response_variables
 * @covers \local_helpdesk\local\bulk_operations
 * @covers \local_helpdesk\local\bulk_preview
 * @covers \local_helpdesk\local\ticket_assignment
 * @covers \local_helpdesk\local\distribution_policy
 */
final class productivity_test extends advanced_testcase {
    /**
     * Create a ticket for the given category.
     *
     * @param int $owner Requester.
     * @param int $categoryid Category.
     * @param string $subject Subject.
     * @return ticket
     */
    private function item(int $owner, int $categoryid, string $subject = "Productivity"): ticket {
        $item = new ticket([
            "userid" => $owner, "categoryid" => $categoryid, "subject" => $subject,
            "description" => "Request", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $item->save();
        return $item;
    }

    /**
     * Set up two teams and categories plus agents with distinct organisational scope.
     *
     * @return array
     */
    private function fixture(): array {
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $owner = $generator->create_user(["firstname" => "Requester"]);
        $agent = $generator->create_user();
        $other = $generator->create_user();
        $departments = new department_service();
        $teams = new team_service();
        $data = [];
        foreach ([$agent, $other] as $index => $member) {
            $department = $departments->save(0, "Productivity department {$index}", "", 0);
            $category = new category(["name" => "Productivity {$index}", "description" => "", "createdat" => time()]);
            $category->save();
            $categoryid = (int)$category->get_id();
            $departments->associate($categoryid, $department, 0, 0);
            $team = $teams->save(0, $department, "Productivity team {$index}", "", 0);
            $teams->set_category($team, $categoryid, true);
            $teams->add_members($team, [$member->id]);
            (new staff_service())->change($member->id, "enable");
            $item = $this->item((int)$owner->id, $categoryid, "Productivity {$index}");
            ticket_assignment::assign((int)$item->get_id(), $categoryid, $team, (int)$member->id,
                ticket_history::fingerprint($item));
            $item->refresh();
            $data[] = [$item, $team, $categoryid, $department];
        }
        return [(int)$owner->id, (int)$agent->id, (int)$other->id, $data[0], $data[1]];
    }

    /**
     * Shared and personal templates cannot cross team or user scope.
     */
    public function test_canned_scopes(): void {
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $agent = $fixture[1];
        $other = $fixture[2];
        [$item, $team] = $fixture[3];
        $foreign = $fixture[4][0];
        $shared = canned_responses::save(0, "team", $team, "Team text", "Shared");
        $global = canned_responses::save(0, "global", 0, "Global text", "Global");
        $this->setUser($agent);
        $personal = canned_responses::save(0, "personal", 0, "Personal text", "Personal");
        $this->assertEqualsCanonicalizing([$shared, $global, $personal], array_column(canned_responses::options($item), "id"));
        $this->assertSame("Shared", canned_responses::draft($item, $shared));
        $this->assertEmpty(canned_responses::options($foreign));
        $this->setUser($other);
        $this->assertEquals([$global], array_column(canned_responses::options($foreign), "id"));
        $this->expectException(\moodle_exception::class);
        canned_responses::draft($foreign, $personal);
    }

    /**
     * Variables are substituted once, escaped, and not sent automatically.
     */
    public function test_canned_draft_is_safe(): void {
        global $DB;
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $owner = $fixture[0];
        $category = $fixture[3][2];
        $item = $this->item($owner, $category, "<script>alert(1)</script>{{agent.firstname}}");
        $id = canned_responses::save(0, "personal", 0, "Reply", "Hello {{requester.firstname}}\n{{ticket.subject}}");
        $draft = canned_responses::draft($item, $id);
        $this->assertStringContainsString("Hello Requester", $draft);
        $this->assertStringContainsString("&lt;script&gt;", $draft);
        $this->assertStringContainsString("{{agent.firstname}}", $draft);
        $this->assertStringNotContainsString("<script>", $draft);
        $this->assertFalse($DB->record_exists("local_helpdesk_response", ["ticketid" => $item->get_id()]));
        $this->expectException(\moodle_exception::class);
        canned_responses::save(0, "personal", 0, "Invalid", "{{requester.email}}");
    }

    /**
     * Mixed authorised and forbidden selections cannot disclose or modify forbidden tickets.
     */
    public function test_bulk_scope_and_idempotence(): void {
        global $DB;
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $agent = $fixture[1];
        $other = $fixture[2];
        $item = $fixture[3][0];
        $foreign = $fixture[4][0];
        $this->setUser($agent);
        $plan = bulk_operations::normalise("status", ticket::STATUS_PENDING, 0, "");
        $token = bulk_preview::create([$item->get_id(), $foreign->get_id()], $plan);
        $record = bulk_preview::get($token);
        $this->assertSame(1, json_decode($record->payload, true)["unavailable"]);
        $this->assertSame(ticket::STATUS_OPEN, $item->get_status());
        $result = bulk_preview::execute($token);
        $this->assertSame("success", json_decode($result->results, true)[$item->get_id()]);
        $item->refresh();
        $foreign->refresh();
        $this->assertSame(ticket::STATUS_PENDING, $item->get_status());
        $this->assertSame(ticket::STATUS_OPEN, $foreign->get_status());
        $count = $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]);
        $this->assertSame($result->results, bulk_preview::execute($token)->results);
        $this->assertEquals($count, $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]));
        $this->setUser($other);
        $this->expectException(\moodle_exception::class);
        bulk_preview::execute($token);
    }

    /**
     * A changed ticket fails independently while another operation succeeds.
     */
    public function test_partial_and_stale(): void {
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $owner = $fixture[0];
        $item = $fixture[3][0];
        $category = $fixture[3][2];
        $second = $this->item($owner, $category);
        $token = bulk_preview::create([$item->get_id(), $second->get_id()],
            bulk_operations::normalise("priority", ticket::PRIORITY_HIGH, 0, ""));
        $item->change_priority(ticket::PRIORITY_URGENT);
        $result = json_decode(bulk_preview::execute($token)->results, true);
        $this->assertSame("stale", $result[$item->get_id()]);
        $this->assertSame("success", $result[$second->get_id()]);
        $second->refresh();
        $this->assertSame(ticket::PRIORITY_HIGH, $second->get_priority());
    }

    /**
     * Department moves require a matching authorised category and clear incompatible assignment.
     */
    public function test_department_transfer(): void {
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $item = $fixture[3][0];
        $category = $fixture[4][2];
        $department = $fixture[4][3];
        $token = bulk_preview::create([$item->get_id()],
            bulk_operations::normalise("department", (string)$department, $category, "Transfer"));
        $result = json_decode(bulk_preview::execute($token)->results, true);
        $this->assertSame("success", $result[$item->get_id()]);
        $item->refresh();
        $this->assertEquals($category, $item->get_categoryid());
        $this->assertSame(0, $item->get_teamid());
        $this->assertSame(0, $item->get_assigneduserid());
    }

    /**
     * Team and agent changes reuse assignment and enforce capacity on the second item.
     */
    public function test_bulk_team_and_agent_capacity(): void {
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $owner = $fixture[0];
        $agent = $fixture[1];
        [$item, $team, $category] = $fixture[3];
        $second = $this->item($owner, $category);
        $third = $this->item($owner, $category);
        $token = bulk_preview::create([$second->get_id(), $third->get_id()],
            bulk_operations::normalise("team", (string)$team, 0, ""));
        $result = json_decode(bulk_preview::execute($token)->results, true);
        $this->assertSame("success", $result[$second->get_id()]);
        $this->assertSame("success", $result[$third->get_id()]);
        $policy = \local_helpdesk\local\distribution_policy::fingerprint((new team_service())->get($team));
        \local_helpdesk\local\distribution_policy::save($team, "manual", 2, $policy);
        $token = bulk_preview::create([$second->get_id(), $third->get_id()],
            bulk_operations::normalise("agent", (string)$agent, 0, ""));
        $result = json_decode(bulk_preview::execute($token)->results, true);
        $this->assertSame("success", $result[$second->get_id()]);
        $this->assertSame("capacity", $result[$third->get_id()]);
        $second->refresh();
        $third->refresh();
        $this->assertSame($agent, $second->get_assigneduserid());
        $this->assertSame(0, $third->get_assigneduserid());
        $this->assertSame($team, $third->get_teamid());
    }

    /**
     * Scope loss between preview and confirmation cannot authorise a mutation.
     */
    public function test_bulk_scope_revoked(): void {
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $agent = $fixture[1];
        [$item, $team, $category] = $fixture[3];
        $foreigncategory = $fixture[4][2];
        $this->setUser($agent);
        $token = bulk_preview::create([$item->get_id()],
            bulk_operations::normalise("category", (string)$foreigncategory, 0, ""));
        $result = json_decode(bulk_preview::execute($token)->results, true);
        $this->assertSame("unavailable", $result[$item->get_id()]);
        $token = bulk_preview::create([$item->get_id()],
            bulk_operations::normalise("priority", ticket::PRIORITY_HIGH, 0, ""));
        $this->setAdminUser();
        (new team_service())->remove_member($team, $agent);
        $this->setUser($agent);
        $result = json_decode(bulk_preview::execute($token)->results, true);
        $this->assertSame("unavailable", $result[$item->get_id()]);
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
        $this->assertEquals($category, $item->get_categoryid());
    }

    /**
     * Expiry prevents replay and retention purges the temporary record.
     */
    public function test_batch_retention(): void {
        global $DB;
        $this->resetAfterTest();
        $fixture = $this->fixture();
        $item = $fixture[3][0];
        $token = bulk_preview::create([$item->get_id()], bulk_operations::normalise("status", ticket::STATUS_PENDING, 0, ""));
        $DB->set_field("local_helpdesk_bulk", "expiresat", time() - 1, ["token" => $token]);
        bulk_preview::purge();
        $this->assertFalse($DB->record_exists("local_helpdesk_bulk", ["token" => $token]));
        $this->expectException(\moodle_exception::class);
        bulk_preview::execute($token);
    }
}
