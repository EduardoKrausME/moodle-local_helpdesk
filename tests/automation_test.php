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
 * Transactional automation tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\automation_simulator;
use local_helpdesk\local\department_service;
use local_helpdesk\local\distribution_policy;
use local_helpdesk\local\staff_service;
use local_helpdesk\local\team_service;
use local_helpdesk\local\ticket_history;
use local_helpdesk\local\automation_dispatcher;
use local_helpdesk\local\automation_engine;
use local_helpdesk\local\automation_rules;
use local_helpdesk\local\internal_notes;
use local_helpdesk\local\ticket_assignment;
use local_helpdesk\local\ticket_lock;
use local_helpdesk\local\ticket_workflow;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Verify rule execution, authorization and durable queue behavior.
 *
 * @covers \local_helpdesk\local\automation_rules
 * @covers \local_helpdesk\local\automation_conditions
 * @covers \local_helpdesk\local\automation_dispatcher
 * @covers \local_helpdesk\local\automation_actions
 * @covers \local_helpdesk\local\automation_simulator
 * @covers \local_helpdesk\local\automation_engine
 * @covers \local_helpdesk\local\ticket_assignment
 * @covers \local_helpdesk\local\ticket_workflow
 */
final class automation_test extends advanced_testcase {
    /**
     * Create the category and requester without enabling automation.
     *
     * @return array
     */
    private function fixture(): array {
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $category = new category(["name" => "Automation", "description" => "", "createdat" => time()]);
        $category->save();
        return [(int)$owner->id, (int)$category->get_id()];
    }

    /**
     * Build a rule with a specific condition and operation.
     *
     * @param int $category Category.
     * @param string $event Trigger.
     * @param string $operation Action.
     * @param string $value Value.
     * @param string $status Required status.
     * @param int $order Sort order.
     * @return array
     */
    private function definition(int $category, string $event, string $operation, string $value,
            string $status = "", int $order = 0): array {
        return ["name" => "Rule " . $value, "categoryid" => $category, "eventtype" => $event,
            "matchstatus" => $status, "matchpriority" => "", "previousstatus" => "", "unassigned" => 0,
            "sortorder" => $order, "actiontype" => $operation, "actionvalue" => $value];
    }

    /**
     * Create through the real Moodle and MCP shared creation service.
     *
     * @param int $owner Requester.
     * @param int $category Category.
     * @return ticket
     */
    private function create(int $owner, int $category): ticket {
        $this->setUser($owner);
        $item = new ticket([
            "userid" => $owner, "categoryid" => $category, "subject" => "Automation test",
            "description" => "Private request", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        ticket_assignment::create($item, $owner);
        return $item;
    }

    /**
     * No retroactive effects and simulation cannot mutate or enqueue.
     */
    public function test_disabled_and_simulation(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $id = automation_rules::save(0, $this->definition($category, "created", "priority", "high"), false);
        $old = $this->create($owner, $category);
        $this->setAdminUser();
        automation_rules::toggle(true);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        $rule = automation_rules::get($id);
        $this->assertSame("matched", automation_simulator::run($item, $rule));
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", []));
        automation_rules::save($id, (array)$rule, true, (int)$rule->revision);
        $new = $this->create($owner, $category);
        $this->assertSame(ticket::PRIORITY_MEDIUM, $new->get_priority());
        automation_engine::run();
        $new->refresh();
        $old->refresh();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_HIGH, $new->get_priority());
        $this->assertSame(ticket::PRIORITY_MEDIUM, $old->get_priority());
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
    }

    /**
     * Duplicate delivery and repeated cron runs never duplicate effects.
     */
    public function test_idempotency_and_order(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        $second = automation_rules::save(0, $this->definition($category, "created", "priority", "urgent", "", 20), true);
        $first = automation_rules::save(0, $this->definition($category, "created", "priority", "high", "", 10), true);
        $item = $this->create($owner, $category);
        automation_dispatcher::enqueue($item, "created", (int)$item->get_id());
        $jobs = $DB->get_records("local_helpdesk_auto_job", [], "id ASC");
        $this->assertEquals([$first, $second], array_column(array_values($jobs), "ruleid"));
        automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_HIGH, $item->get_priority());
        automation_engine::run();
        automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_URGENT, $item->get_priority());
        $this->assertEquals(2, $DB->count_records("local_helpdesk_auto_job", ["outcome" => "success"]));
        $this->assertEquals(2, $DB->count_records("local_helpdesk_response", ["ticketid" => $item->get_id()]));
    }

    /**
     * A status cycle is bounded by the root and rule uniqueness constraint.
     */
    public function test_cycle(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "created", "status", "pending"), true);
        automation_rules::save(0, $this->definition($category, "transition", "status", "progress", "pending"), true);
        automation_rules::save(0, $this->definition($category, "transition", "status", "pending", "progress"), true);
        $item = $this->create($owner, $category);
        for ($i = 0; $i < 8; $i++) {
            automation_engine::run();
        }
        $this->assertEquals(3, $DB->count_records("local_helpdesk_auto_job", ["outcome" => "success"]));
        $this->assertEquals(0, $DB->count_records("local_helpdesk_auto_job", ["outcome" => "pending"]));
        $item->refresh();
        $this->assertSame(ticket::STATUS_PENDING, $item->get_status());
    }

    /**
     * Only public replies trigger reply rules, never internal notes.
     */
    public function test_public_reply_only(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "reply", "priority", "urgent"), true);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        internal_notes::add((int)$item->get_id(), "Private note");
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", []));
        $this->setUser($owner);
        ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($owner) {
            ticket_workflow::reply($fresh, $owner, "Public response");
        });
        $job = $DB->get_record("local_helpdesk_auto_job", ["ticketid" => $item->get_id()], "*", MUST_EXIST);
        $this->assertStringNotContainsString("Public response", $job->snapshot);
        $this->assertStringNotContainsString("Private note", $job->snapshot);
        automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_URGENT, $item->get_priority());
    }

    /**
     * Disable and edit invalidate queued work even if subsequently enabled.
     */
    public function test_revocation_and_rule_revision(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        $id = automation_rules::save(0, $this->definition($category, "created", "priority", "high"), true);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        $rule = automation_rules::get($id);
        automation_rules::save($id, (array)$rule, false, (int)$rule->revision);
        automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
        $this->assertEquals(1, $DB->count_records("local_helpdesk_auto_job", ["outcome" => "cancelled"]));
        $rule = automation_rules::get($id);
        automation_rules::save($id, (array)$rule, true, (int)$rule->revision);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        automation_rules::toggle(false);
        automation_rules::toggle(true);
        automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
    }

    /**
     * A rule executor losing native permissions cannot act through cron.
     */
    public function test_executor_capability_revocation(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $agent = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = context_system::instance();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $role, $context->id);
        assign_capability("local/helpdesk:automationmanage", CAP_ALLOW, $role, $context->id);
        role_assign($role, $agent->id, $context->id);
        automation_rules::toggle(true);
        $this->setUser($agent);
        automation_rules::save(0, $this->definition($category, "created", "priority", "urgent"), true);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        role_unassign($role, $agent->id, $context->id);
        automation_engine::run();
        $this->assertTrue($DB->record_exists("local_helpdesk_auto_job", ["outcome" => "unavailable"]));
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
    }

    /**
     * A deleted ticket removes its pending executions.
     */
    public function test_ticket_erasure(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "created", "priority", "urgent"), true);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) {
            $fresh->delete();
        });
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", ["ticketid" => $item->get_id()]));
    }

    /**
     * A failure after dispatch rolls back the outbox and the state change together.
     */
    public function test_outbox_rollback(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        // These tests exercise actual commit/rollback, not the PHPUnit wrapper transaction.
        $this->preventResetByRollback();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "transition", "priority", "high"), true);
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        $actor = (int)$USER->id;
        try {
            ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($actor) {
                ticket_workflow::apply($fresh, ticket::STATUS_PENDING, $actor);
                throw new \moodle_exception("automationinvalid", "local_helpdesk");
            });
            $this->fail("The transaction was not rolled back");
        } catch (\moodle_exception $exception) {
            $this->assertSame("automationinvalid", $exception->errorcode);
        }
        $item->refresh();
        $this->assertSame(ticket::STATUS_OPEN, $item->get_status());
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", []));
    }

    /**
     * Depth limit is independent of the number of distinct rules.
     */
    public function test_depth_limit(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "transition", "priority", "urgent"), true);
        $item = $this->create($owner, $category);
        $parent = (object)["depth" => automation_dispatcher::MAX_DEPTH - 1, "rootkey" => str_repeat("a", 64),
            "ticketid" => $item->get_id()];
        automation_dispatcher::within($parent, static function() use ($item) {
            automation_dispatcher::enqueue($item, "transition", 1, "open");
        });
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", []));
        automation_dispatcher::enqueue($item, "transition", 2, "open");
        $this->assertEquals(1, $DB->count_records("local_helpdesk_auto_job"));
    }

    /**
     * Capacity failure schedules bounded retries; success uses the ordinary assignment service.
     *
     * @covers \local_helpdesk\local\distribution_policy
     * @covers \local_helpdesk\local\ticket_assignment
     */
    public function test_capacity_retry(): void {
        global $DB;
        $this->resetAfterTest();
        // These tests exercise actual commit/rollback, not the PHPUnit wrapper transaction.
        $this->preventResetByRollback();
        [$owner, $category] = $this->fixture();
        $agent = $this->getDataGenerator()->create_user();
        $departments = new department_service();
        $department = $departments->save(0, "Automation department", "", 0);
        $departments->associate($category, $department, 0, 0);
        $teams = new team_service();
        $team = $teams->save(0, $department, "Automation team", "", 0);
        $teams->set_category($team, $category, true);
        $teams->add_members($team, [$agent->id]);
        (new staff_service())->change($agent->id, "enable");
        distribution_policy::save($team, "manual", 1, distribution_policy::fingerprint($teams->get($team)));
        $occupied = $this->create($owner, $category);
        $waiting = $this->create($owner, $category);
        $this->setAdminUser();
        ticket_assignment::assign((int)$occupied->get_id(), $category, $team, (int)$agent->id,
            ticket_history::fingerprint($occupied));
        ticket_assignment::assign((int)$waiting->get_id(), $category, $team, 0, ticket_history::fingerprint($waiting));
        $waiting->refresh();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "reply", "agent", (string)$agent->id), true);
        ticket_lock::run((int)$waiting->get_id(), static function(ticket $fresh) use ($owner) {
            ticket_workflow::reply($fresh, $owner, "Waiting");
        });
        automation_engine::run();
        $job = $DB->get_record("local_helpdesk_auto_job", ["ticketid" => $waiting->get_id()], "*", MUST_EXIST);
        $this->assertSame("pending", $job->outcome);
        $this->assertEquals(1, $job->attempts);
        $this->assertGreaterThan(time(), $job->nextattempt);
        $occupied->change_status(ticket::STATUS_RESOLVED);
        $DB->set_field("local_helpdesk_auto_job", "nextattempt", time() - 1, ["id" => $job->id]);
        automation_engine::run();
        $waiting->refresh();
        $this->assertSame((int)$agent->id, $waiting->get_assigneduserid());
        $this->assertSame("success", $DB->get_field("local_helpdesk_auto_job", "outcome", ["id" => $job->id]));
        $this->assertEquals(2, $DB->get_field("local_helpdesk_auto_job", "attempts", ["id" => $job->id]));
    }

    /**
     * A job inserted by a request that overlapped a global stop cannot run after re-enabling.
     */
    public function test_global_generation(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        $ruleid = automation_rules::save(0, $this->definition($category, "created", "priority", "urgent"), true);
        $item = $this->create($owner, $category);
        $job = $DB->get_record("local_helpdesk_auto_job", ["ruleid" => $ruleid], "*", MUST_EXIST);
        $this->setAdminUser();
        automation_rules::toggle(false);
        $rule = automation_rules::get($ruleid);
        // Model the late commit of a dispatch that saw the old global generation and the new rule revision.
        $DB->update_record("local_helpdesk_auto_job", (object)[
            "id" => $job->id, "outcome" => "pending", "revision" => $rule->revision,
        ]);
        automation_rules::toggle(true);
        automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
        $this->assertSame("cancelled", $DB->get_field("local_helpdesk_auto_job", "outcome", ["id" => $job->id]));
    }

    /**
     * Distribution does not transfer a ticket away from its existing team.
     */
    public function test_distribution_preserves_existing_team(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $agent = $this->getDataGenerator()->create_user();
        $departments = new department_service();
        $department = $departments->save(0, "Automation routing", "", 0);
        $departments->associate($category, $department, 0, 0);
        $teams = new team_service();
        $manual = $teams->save(0, $department, "Manual team", "", 0);
        $automatic = $teams->save(0, $department, "Automatic team", "", 0);
        foreach ([$manual, $automatic] as $team) {
            $teams->set_category($team, $category, true);
            $teams->add_members($team, [$agent->id]);
        }
        (new staff_service())->change($agent->id, "enable");
        $item = $this->create($owner, $category);
        $this->setAdminUser();
        ticket_assignment::assign((int)$item->get_id(), $category, $manual, 0, ticket_history::fingerprint($item));
        distribution_policy::save($automatic, "roundrobin", 0, distribution_policy::fingerprint($teams->get($automatic)));
        automation_rules::toggle(true);
        $ruleid = automation_rules::save(0, $this->definition($category, "reply", "distribute", ""), true);
        ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($owner) {
            ticket_workflow::reply($fresh, $owner, "Keep my current team");
        });
        automation_engine::run();
        $item->refresh();
        $this->assertSame($manual, $item->get_teamid());
        $this->assertSame(0, $item->get_assigneduserid());
        $this->assertSame("unchanged", $DB->get_field("local_helpdesk_auto_job", "outcome", ["ruleid" => $ruleid]));
        $this->assertEquals(0, $teams->get($automatic)->distributioncursor);
    }

    /**
     * Expired completed chains can be removed, but pending chains are preserved.
     */
    public function test_retention(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        automation_rules::toggle(true);
        automation_rules::save(0, $this->definition($category, "created", "priority", "high"), true);
        $item = $this->create($owner, $category);
        automation_engine::run();
        $job = $DB->get_record("local_helpdesk_auto_job", ["ticketid" => $item->get_id()], "*", MUST_EXIST);
        $this->assertSame("success", $job->outcome);
        $DB->set_field("local_helpdesk_auto_job", "timemodified", time() - 31 * DAYSECS, ["id" => $job->id]);
        $pending = $this->create($owner, $category);
        automation_engine::purge();
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", ["id" => $job->id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_auto_job", [
            "ticketid" => $pending->get_id(), "outcome" => "pending",
        ]));
    }
}
