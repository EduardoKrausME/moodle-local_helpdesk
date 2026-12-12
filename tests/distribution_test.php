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
use context_course;
use local_helpdesk\local\department_service;
use local_helpdesk\local\distribution_policy;
use local_helpdesk\local\staff_service;
use local_helpdesk\local\team_service;
use local_helpdesk\local\ticket_assignment;
use local_helpdesk\local\ticket_distribution;
use local_helpdesk\local\ticket_history;
use local_helpdesk\local\distribution_candidates;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Verify distribution admission, isolation and history.
 *
 * @covers \local_helpdesk\local\distribution_policy
 * @covers \local_helpdesk\local\distribution_candidates
 * @covers \local_helpdesk\local\ticket_distribution
 * @covers \local_helpdesk\local\ticket_assignment
 * @covers \local_helpdesk\local\ticket_lock
 */
final class distribution_test extends advanced_testcase {
    /**
     * Set up a team with two authorised members and a requester.
     *
     * @return array
     */
    private function fixture(): array {
        $this->setAdminUser();
        $generator = $this->getDataGenerator();
        $owner = $generator->create_user();
        $first = $generator->create_user();
        $second = $generator->create_user();
        $department = (new department_service())->save(0, "Distribution department", "", 0);
        $category = new category(["name" => "Distribution category", "description" => "", "createdat" => time()]);
        $category->save();
        $categoryid = (int)$category->get_id();
        (new department_service())->associate($categoryid, $department, 0, 0);
        $service = new team_service();
        $team = $service->save(0, $department, "Distribution team", "", 0);
        $service->set_category($team, $categoryid, true);
        $service->add_members($team, [$first->id, $second->id]);
        foreach ([$first, $second] as $agent) {
            (new staff_service())->change($agent->id, "enable");
        }
        return [(int)$owner->id, (int)$first->id, (int)$second->id, $department, $categoryid, $team];
    }

    /**
     * Configure a strategy as the authorised administrator.
     *
     * @param int $team Team.
     * @param string $mode Strategy.
     * @param int $limit Capacity.
     * @return void
     */
    private function configure(int $team, string $mode, int $limit = 0): void {
        $this->setAdminUser();
        distribution_policy::save($team, $mode, $limit, distribution_policy::fingerprint((new team_service())->get($team)));
    }

    /**
     * Create through the same entry point as Moodle and MCP.
     *
     * @param int $owner Requester.
     * @param int $category Category.
     * @param int|null $course Course.
     * @return ticket
     */
    private function create(int $owner, int $category, ?int $course = null): ticket {
        $item = new ticket([
            "userid" => $owner, "categoryid" => $category, "courseid" => $course,
            "subject" => "Distribution test", "description" => "Test request",
            "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $this->setUser($owner);
        ticket_assignment::create($item, $owner);
        return $item;
    }

    /**
     * Manual is the default and changing the policy never routes an existing ticket.
     */
    public function test_manual_default_and_no_retroactive_assignment(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $first, , , $category, $team] = $this->fixture();
        $old = $this->create($owner, $category);
        $this->assertSame(0, $old->get_assigneduserid());
        $this->configure($team, distribution_policy::ROUNDROBIN);
        $new = $this->create($owner, $category);
        $this->assertSame($first, $new->get_assigneduserid());
        $this->assertSame($team, $new->get_teamid());
        $old->refresh();
        $this->assertSame(0, $old->get_assigneduserid());
        $history = $DB->get_record("local_helpdesk_ticket_history", ["ticketid" => $new->get_id()], "*", MUST_EXIST);
        $this->assertEquals($owner, $history->userid);
        $this->assertEquals($first, $history->newuserid);
        $this->assertSame("automatic:roundrobin", $history->reason);
        $this->assertSame(ticket::STATUS_OPEN, $new->get_status());
        $this->assertSame(0, $new->get_answeredat());
    }

    /**
     * Round-robin advances only on successful assignment and skips suspended members.
     */
    public function test_round_robin(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $first, $second, , $category, $team] = $this->fixture();
        $this->configure($team, distribution_policy::ROUNDROBIN);
        $this->assertSame($first, $this->create($owner, $category)->get_assigneduserid());
        $this->assertSame($second, $this->create($owner, $category)->get_assigneduserid());
        $this->assertSame($first, $this->create($owner, $category)->get_assigneduserid());
        $DB->set_field("user", "suspended", 1, ["id" => $second]);
        $this->assertSame($first, $this->create($owner, $category)->get_assigneduserid());
    }

    /**
     * Lowest workload uses all active statuses, capacity and stable historical ties.
     */
    public function test_workload_limit_and_tie(): void {
        $this->resetAfterTest();
        [$owner, $first, $second, , $category, $team] = $this->fixture();
        $this->configure($team, distribution_policy::WORKLOAD, 1);
        $a = $this->create($owner, $category);
        $this->assertSame($first, $a->get_assigneduserid());
        $b = $this->create($owner, $category);
        $this->assertSame($second, $b->get_assigneduserid());
        $this->assertSame(0, $this->create($owner, $category)->get_assigneduserid());
        $this->setAdminUser();
        $a->change_status(ticket::STATUS_PENDING);
        $b->change_status(ticket::STATUS_ONHOLD);
        $this->assertSame(0, $this->create($owner, $category)->get_assigneduserid());
        $this->setAdminUser();
        $a->change_status(ticket::STATUS_RESOLVED);
        $b->change_status(ticket::STATUS_RESOLVED);
        $this->assertSame($first, $this->create($owner, $category)->get_assigneduserid());
        $this->assertSame(1, distribution_candidates::workload($first, 0));
    }

    /**
     * Claiming is explicit and cannot overwrite a concurrent assignment.
     */
    public function test_claim_rejects_stale_or_taken_ticket(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $first, $second, , $category, $team] = $this->fixture();
        $item = $this->create($owner, $category);
        $expected = ticket_history::fingerprint($item);
        $this->setUser($first);
        $this->assertCount(1, ticket_distribution::claim_options($item, $first));
        ticket_distribution::claim((int)$item->get_id(), $team, $expected);
        $item->refresh();
        $this->assertSame($first, $item->get_assigneduserid());
        $this->setUser($second);
        $this->assertEmpty(ticket_distribution::claim_options($item, $second));
        try {
            ticket_distribution::claim((int)$item->get_id(), $team, $expected);
            $this->fail("Stale claim was accepted");
        } catch (\moodle_exception $exception) {
            $this->assertSame("workflowstale", $exception->errorcode);
        }
        $this->assertEquals($first, $DB->get_field("local_helpdesk_ticket", "assigneduserid", ["id" => $item->get_id()]));
        $this->assertEquals(1, $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]));
    }

    /**
     * Native course prohibitions override membership and automatic policy.
     */
    public function test_course_prohibition_and_inactive_team(): void {
        $this->resetAfterTest();
        [$owner, $first, $second, , $category, $team] = $this->fixture();
        $this->configure($team, distribution_policy::ROUNDROBIN);
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($owner, $course->id);
        $role = $this->getDataGenerator()->create_role();
        $context = context_course::instance($course->id);
        assign_capability("local/helpdesk:ticketassist", CAP_PROHIBIT, $role, $context->id);
        role_assign($role, $first, $context->id);
        $this->assertSame($second, $this->create($owner, $category, (int)$course->id)->get_assigneduserid());
        $this->setAdminUser();
        $service = new team_service();
        $service->set_active($team, false, $service->fingerprint($service->get($team)));
        $this->assertSame(0, $this->create($owner, $category)->get_assigneduserid());
    }

    /**
     * Ambiguous automatic teams must not silently choose an arbitrary department route.
     */
    public function test_ambiguous_policy(): void {
        $this->resetAfterTest();
        [$owner, $first, , $department, $category, $team] = $this->fixture();
        $service = new team_service();
        $other = $service->save(0, $department, "Second team", "", 0);
        $service->set_category($other, $category, true);
        $service->add_members($other, [$first]);
        $this->configure($team, distribution_policy::ROUNDROBIN);
        $this->configure($other, distribution_policy::WORKLOAD);
        $item = $this->create($owner, $category);
        $this->assertSame(0, $item->get_assigneduserid());
        $this->assertSame(0, $item->get_teamid());
    }

    /**
     * Manual assignment shares the limit without affecting the existing assignee.
     */
    public function test_manual_capacity_and_rollback(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $first, , , $category, $team] = $this->fixture();
        $this->configure($team, distribution_policy::MANUAL, 1);
        $a = $this->create($owner, $category);
        $b = $this->create($owner, $category);
        $this->setAdminUser();
        ticket_assignment::assign((int)$a->get_id(), $category, $team, $first, ticket_history::fingerprint($a));
        try {
            ticket_assignment::assign((int)$b->get_id(), $category, $team, $first, ticket_history::fingerprint($b));
            $this->fail("Capacity was ignored");
        } catch (\moodle_exception $exception) {
            $this->assertSame("distributioncapacity", $exception->errorcode);
        }
        $b->refresh();
        $this->assertSame(0, $b->get_assigneduserid());
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket_history", ["ticketid" => $b->get_id()]));
    }

    /**
     * A transfer revalidates the destination membership and releases the previous workload.
     */
    public function test_transfer_and_revocation(): void {
        $this->resetAfterTest();
        [$owner, $first, $second, $department, $category, $team] = $this->fixture();
        $this->configure($team, distribution_policy::ROUNDROBIN);
        $item = $this->create($owner, $category);
        $this->assertSame($first, $item->get_assigneduserid());
        $this->setAdminUser();
        $teams = new team_service();
        $destination = $teams->save(0, $department, "Transfer team", "", 0);
        $teams->set_category($destination, $category, true);
        $teams->add_members($destination, [$second]);
        ticket_assignment::assign((int)$item->get_id(), $category, $destination, $second, ticket_history::fingerprint($item));
        $item->refresh();
        $this->assertSame($second, $item->get_assigneduserid());
        $this->assertSame($destination, $item->get_teamid());
        $this->assertSame(0, distribution_candidates::workload($first, 0));
        $this->assertSame(1, distribution_candidates::workload($second, 0));
        (new staff_service())->change($second, "disable");
        $this->assertSame($first, $this->create($owner, $category)->get_assigneduserid());
    }

    /**
     * Team membership never grants claim authority by itself.
     */
    public function test_unauthorised_member(): void {
        $this->resetAfterTest();
        [$owner, , , , $category, $team] = $this->fixture();
        $member = $this->getDataGenerator()->create_user();
        (new team_service())->add_members($team, [$member->id]);
        $item = $this->create($owner, $category);
        $this->setUser($member);
        $this->assertEmpty(ticket_distribution::claim_options($item, (int)$member->id));
        $this->expectException(\required_capability_exception::class);
        ticket_distribution::claim((int)$item->get_id(), $team, ticket_history::fingerprint($item));
    }
}
