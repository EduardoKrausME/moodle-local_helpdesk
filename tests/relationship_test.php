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
 * Relationship and logical merge regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\department_service;
use local_helpdesk\local\relationship_page;
use local_helpdesk\local\relationship_policy;
use local_helpdesk\local\ticket_merge;
use local_helpdesk\local\ticket_relationship;
use local_helpdesk\local\ticket_lock;
use local_helpdesk\local\internal_notes;
use local_helpdesk\local\satisfaction;
use local_helpdesk\local\ticket_workflow;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Exercise original record preservation, ACL, graph policy and reversal.
 *
 * @covers \local_helpdesk\local\ticket_relationship
 * @covers \local_helpdesk\local\ticket_merge
 * @covers \local_helpdesk\local\relationship_policy
 * @covers \local_helpdesk\local\relationship_page
 * @covers \local_helpdesk\local\ticket_lock
 * @covers \local_helpdesk\local\conversation_query
 * @covers \local_helpdesk\event\relationship_changed
 */
final class relationship_test extends advanced_testcase {
    /**
     * Create a category and requester.
     *
     * @return array
     */
    private function fixture(): array {
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $category = new category(["name" => "Relationship category", "description" => "", "createdat" => time()]);
        $category->save();
        return [(int)$owner->id, (int)$category->get_id()];
    }

    /**
     * Insert an ordinary original ticket.
     *
     * @param int $owner Requester.
     * @param int $category Category.
     * @param string $subject Subject.
     * @param int|null $course Optional course context.
     * @return ticket
     */
    private function create(int $owner, int $category, string $subject, ?int $course = null): ticket {
        $item = new ticket([
            "userid" => $owner, "categoryid" => $category, "courseid" => $course, "subject" => $subject,
            "description" => "Original content", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $item->save();
        return $item;
    }

    /**
     * Confirm a relationship using the same fingerprint contract as the page.
     *
     * @param ticket $a Primary.
     * @param ticket $b Secondary.
     * @param string $kind Link type.
     * @param bool $remove Reverse the link.
     * @return int
     */
    private function change(ticket $a, ticket $b, string $kind, bool $remove = false): int {
        return ticket_relationship::change((int)$a->get_id(), (int)$b->get_id(), $kind, $remove,
            ticket_relationship::fingerprint($a, $b, $kind, $remove));
    }

    /**
     * Merge and reverse without altering tickets, messages, notes, files, history or satisfaction.
     */
    public function test_preservation_and_reversal(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "Primary");
        $b = $this->create($owner, $category, "Secondary");
        $actor = (int)$USER->id;
        ticket_lock::run((int)$b->get_id(), static function(ticket $item) use ($actor) {
            ticket_workflow::reply($item, $actor, "Original public reply");
        });
        internal_notes::add((int)$b->get_id(), "Original private note");
        $a->refresh();
        $b->refresh();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        ticket_workflow::transition((int)$a->get_id(), ticket::STATUS_RESOLVED);
        $a->refresh();
        $this->setUser($owner);
        satisfaction::submit((int)$a->get_id(), 1, 5, "Original rating");
        $this->setAdminUser();
        $fs = get_file_storage();
        $file = $fs->create_file_from_string([
            "contextid" => context_system::instance()->id, "component" => "local_helpdesk", "filearea" => "ticket",
            "itemid" => $b->get_id(), "filepath" => "/", "filename" => "original.txt",
        ], "Original attachment");
        $tickets = $DB->get_records("local_helpdesk_ticket");
        $responses = $DB->get_records("local_helpdesk_response");
        $history = $DB->get_records("local_helpdesk_ticket_history");
        $ratings = $DB->get_records("local_helpdesk_satisfaction");
        $id = $this->change($a, $b, "merged");
        $this->assertCount(2, ticket_merge::sources($a));
        $merged = ticket_merge::page($a, 0, 0);
        $this->assertStringContainsString("Original public reply", json_encode($merged["responses"]));
        $this->assertContains((string)$b->get_idkey(), array_map("strval", array_column($merged["responses"], "sourcekey")));
        $this->assertEquals($id, $this->change($a, $b, "merged", true));
        $this->assertSame([], ticket_merge::sources($a));
        $this->assertEquals($tickets, $DB->get_records("local_helpdesk_ticket"));
        $this->assertEquals($responses, $DB->get_records("local_helpdesk_response"));
        $this->assertEquals($history, $DB->get_records("local_helpdesk_ticket_history"));
        $this->assertEquals($ratings, $DB->get_records("local_helpdesk_satisfaction"));
        $this->assertSame("Original attachment", $fs->get_file_by_id($file->get_id())->get_content());
        $this->assertEquals(2, $DB->count_records("local_helpdesk_rel_audit", ["relationid" => $id]));
        $this->assertEquals(0, $DB->get_field("local_helpdesk_ticket_rel", "active", ["id" => $id]));
    }

    /**
     * Related tickets can have different requesters; merge cannot.
     */
    public function test_cross_user(): void {
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $other = $this->getDataGenerator()->create_user();
        $a = $this->create($owner, $category, "First");
        $b = $this->create((int)$other->id, $category, "Other owner");
        $this->assertFalse(relationship_policy::compatible($a, $b));
        $this->expectExceptionMessage(get_string("relationshipincompatible", "local_helpdesk"));
        ticket_relationship::validate($a, $b, "merged");
    }

    /**
     * Distinct native course contexts cannot be merged.
     */
    public function test_cross_context(): void {
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $course = $this->getDataGenerator()->create_course();
        $a = $this->create($owner, $category, "System");
        $b = $this->create($owner, $category, "Course", (int)$course->id);
        $this->expectExceptionMessage(get_string("relationshipincompatible", "local_helpdesk"));
        ticket_relationship::validate($a, $b, "merged");
    }

    /**
     * Department incompatibility blocks merging even for administrators.
     */
    public function test_cross_department(): void {
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $other = new category(["name" => "Other department category", "description" => "", "createdat" => time()]);
        $other->save();
        $departments = new department_service();
        $first = $departments->save(0, "First department", "", 0);
        $second = $departments->save(0, "Second department", "", 0);
        $departments->associate($category, $first, 0, 0);
        $departments->associate((int)$other->get_id(), $second, 0, 0);
        $a = $this->create($owner, $category, "First");
        $b = $this->create($owner, (int)$other->get_id(), "Second");
        $this->expectExceptionMessage(get_string("relationshipincompatible", "local_helpdesk"));
        ticket_relationship::validate($a, $b, "merged");
    }

    /**
     * No secondary can become a primary or have a second primary.
     */
    public function test_cycle_and_duplicate(): void {
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "A");
        $b = $this->create($owner, $category, "B");
        $c = $this->create($owner, $category, "C");
        $this->change($a, $b, "child");
        foreach ([[$b, $a, "relationshipduplicate"], [$b, $c, "relationshipcycle"],
                [$c, $b, "relationshipcycle"]] as [$first, $second, $expected]) {
            try {
                ticket_relationship::validate($first, $second, "duplicate");
                $this->fail("Invalid relationship accepted");
            } catch (\moodle_exception $exception) {
                $this->assertSame($expected, $exception->errorcode);
            }
        }
    }

    /**
     * A changed ticket invalidates an already generated confirmation.
     */
    public function test_stale_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "A");
        $b = $this->create($owner, $category, "B");
        $expected = ticket_relationship::fingerprint($a, $b, "related");
        $DB->set_field("local_helpdesk_ticket", "subject", "Changed", ["id" => $b->get_id()]);
        try {
            ticket_relationship::change((int)$a->get_id(), (int)$b->get_id(), "related", false, $expected);
            $this->fail("Stale preview accepted");
        } catch (\moodle_exception $exception) {
            $this->assertSame("workflowstale", $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket_rel", []));
        $this->assertFalse($DB->record_exists("local_helpdesk_rel_audit", []));
    }

    /**
     * The search and merge view require current specific permissions, not just general ticket management.
     */
    public function test_acl_and_revocation(): void {
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "Alpha request");
        $b = $this->create($owner, $category, "Beta request");
        $this->change($a, $b, "merged");
        $agent = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = context_system::instance();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $role, $context->id);
        assign_capability("local/helpdesk:ticketrelate", CAP_ALLOW, $role, $context->id);
        assign_capability("local/helpdesk:ticketmerge", CAP_ALLOW, $role, $context->id);
        role_assign($role, $agent->id, $context->id);
        $this->setUser($agent);
        $this->assertCount(1, relationship_page::search($a, "Beta")["rows"]);
        $this->assertCount(2, ticket_merge::sources($a));
        unassign_capability("local/helpdesk:ticketmerge", $role, $context->id);
        $this->assertSame([], ticket_merge::sources($a));
        $this->assertSame([], relationship_page::listing($a, ""));
        $this->setUser($owner);
        $this->assertSame([], relationship_page::listing($a, ""));
        $this->assertFalse(relationship_policy::allowed($a));
    }

    /**
     * Revoking the merge capability between preview and confirmation prevents mutation.
     */
    public function test_revoked_confirmation(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "A");
        $b = $this->create($owner, $category, "B");
        $agent = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = context_system::instance();
        foreach (["ticketmanage", "ticketrelate", "ticketmerge"] as $capability) {
            assign_capability("local/helpdesk:" . $capability, CAP_ALLOW, $role, $context->id);
        }
        role_assign($role, $agent->id, $context->id);
        $this->setUser($agent);
        ticket_relationship::validate($a, $b, "merged");
        $expected = ticket_relationship::fingerprint($a, $b, "merged");
        unassign_capability("local/helpdesk:ticketmerge", $role, $context->id);
        try {
            ticket_relationship::change((int)$a->get_id(), (int)$b->get_id(), "merged", false, $expected);
            $this->fail("Revoked capability was accepted");
        } catch (\moodle_exception $exception) {
            $this->assertSame("relationshipunavailable", $exception->errorcode);
        }
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket_rel", []));
        $this->assertFalse($DB->record_exists("local_helpdesk_rel_audit", []));
    }

    /**
     * Symmetric pairs cannot be duplicated and reversal preserves the pair audit.
     */
    public function test_reactivation(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "A");
        $b = $this->create($owner, $category, "B");
        $id = $this->change($a, $b, "related");
        $this->assertEquals($id, $this->change($a, $b, "related", true));
        $this->assertEquals($id, $this->change($b, $a, "duplicate"));
        $this->assertEquals(1, $DB->count_records("local_helpdesk_ticket_rel"));
        $this->assertEquals(3, $DB->count_records("local_helpdesk_rel_audit", ["relationid" => $id]));
        $this->assertEquals($b->get_id(), $DB->get_field("local_helpdesk_ticket_rel", "primaryid", ["id" => $id]));
    }

    /**
     * Current incompatibility suppresses the merged view without destroying the reversible link.
     */
    public function test_scope_change_and_unmerge(): void {
        global $DB;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "A");
        $b = $this->create($owner, $category, "B");
        $id = $this->change($a, $b, "merged");
        $course = $this->getDataGenerator()->create_course();
        $DB->set_field("local_helpdesk_ticket", "courseid", $course->id, ["id" => $b->get_id()]);
        $b->refresh();
        $this->assertSame([], ticket_merge::sources($a));
        $this->assertEquals($id, $this->change($a, $b, "merged", true));
    }

    /**
     * Internal notes remain hidden from a managing user without the dedicated capability.
     */
    public function test_merged_note_acl(): void {
        global $USER;
        $this->resetAfterTest();
        [$owner, $category] = $this->fixture();
        $a = $this->create($owner, $category, "A");
        $b = $this->create($owner, $category, "B");
        $actor = (int)$USER->id;
        ticket_lock::run((int)$b->get_id(), static function(ticket $item) use ($actor) {
            ticket_workflow::reply($item, $actor, "Public");
        });
        internal_notes::add((int)$b->get_id(), "Secret note");
        $b->refresh();
        $this->change($a, $b, "merged");
        $agent = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        $context = context_system::instance();
        foreach (["ticketmanage", "ticketrelate", "ticketmerge"] as $capability) {
            assign_capability("local/helpdesk:" . $capability, CAP_ALLOW, $role, $context->id);
        }
        role_assign($role, $agent->id, $context->id);
        $this->setUser($agent);
        $view = ticket_merge::page($a, 0, 0);
        $this->assertNotContains(true, array_column($view["responses"], "has_internal"));
        $this->assertStringNotContainsString("Secret note", json_encode($view["responses"]));
        $this->assertStringContainsString("Public", json_encode($view["responses"]));
    }
}
