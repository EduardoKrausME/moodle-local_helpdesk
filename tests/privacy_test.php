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
 * Privacy data regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use core_privacy\tests\provider_testcase;
use context_system;
use context_user;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\writer;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;
use local_helpdesk\privacy\provider;

/**
 * Verify personal data export, context discovery and deletion.
 *
 * @covers \local_helpdesk\privacy\provider
 * @covers \local_helpdesk\privacy\data
 */
final class privacy_test extends provider_testcase {
    /**
     * Create an owned conversation.
     *
     * @param int $userid User ID.
     * @return ticket
     */
    private function conversation(int $userid): ticket {
        $category = new category(["name" => "Privacy", "description" => "", "createdat" => time()]);
        $category->save();
        $ticket = new ticket([
            "userid" => $userid, "categoryid" => $category->get_id(), "subject" => "Private subject",
            "description" => "Private content", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $ticket->save();
        return $ticket;
    }

    /**
     * Cross-requester links export only the subject's own ticket and disappear on erasure.
     *
     * @covers \local_helpdesk\local\ticket_relationship
     */
    public function test_relationship_privacy(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $a = $this->conversation($owner->id);
        $b = $this->conversation($other->id);
        $expected = \local_helpdesk\local\ticket_relationship::fingerprint($a, $b, "related");
        $id = \local_helpdesk\local\ticket_relationship::change((int)$a->get_id(), (int)$b->get_id(), "related", false, $expected);
        $context = context_user::instance($owner->id);
        $approved = new approved_contextlist($owner, "local_helpdesk", [$context->id]);
        provider::export_user_data($approved);
        $path = [get_string("pluginname", "local_helpdesk"), get_string("relationships", "local_helpdesk"), (string)$id];
        $export = writer::with_context($context)->get_data($path);
        $this->assertEquals($a->get_idkey(), $export->primarykey);
        $this->assertNull($export->secondarykey);
        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket_rel", ["id" => $id]));
        $this->assertFalse($DB->record_exists("local_helpdesk_rel_audit", ["relationid" => $id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket", ["id" => $b->get_id()]));
    }

    /**
     * The survey is exported for its requester and erased with the ticket.
     *
     * @covers \local_helpdesk\local\satisfaction
     * @covers \local_helpdesk\local\satisfaction_cycle
     */
    public function test_satisfaction_privacy(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        set_config("satisfactionenabled", 1, "local_helpdesk");
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->conversation($owner->id);
        \local_helpdesk\local\ticket_workflow::transition((int)$item->get_id(), ticket::STATUS_RESOLVED);
        $this->setUser($owner);
        \local_helpdesk\local\satisfaction::submit((int)$item->get_id(), 1, 5, "My feedback");
        $offer = $DB->get_record("local_helpdesk_satisfaction", ["ticketid" => $item->get_id()], "*", MUST_EXIST);
        $context = context_user::instance($owner->id);
        $approved = new approved_contextlist($owner, "local_helpdesk", [$context->id]);
        provider::export_user_data($approved);
        $path = [get_string("pluginname", "local_helpdesk"), get_string("satisfaction", "local_helpdesk"), (string)$offer->id];
        $export = writer::with_context($context)->get_data($path);
        $this->assertSame("My feedback", $export->feedback);
        $this->assertEquals(5, $export->rating);
        $this->setAdminUser();
        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists("local_helpdesk_satisfaction", ["id" => $offer->id]));
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket", ["id" => $item->get_id()]));
    }

    /**
     * Erasing a reply author cancels the whole reply-triggered root without removing another user's ticket or rule.
     *
     * @covers \local_helpdesk\local\automation_dispatcher
     * @covers \local_helpdesk\local\automation_engine
     * @covers \local_helpdesk\local\automation_rules
     */
    public function test_automation_reply_source_erasure(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $author = $this->getDataGenerator()->create_user();
        $item = $this->conversation($owner->id);
        $role = $this->getDataGenerator()->create_role();
        $system = context_system::instance();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $role, $system->id);
        role_assign($role, $author->id, $system->id);
        $ruleid = \local_helpdesk\local\automation_rules::save(0, [
            "name" => "Reply priority", "categoryid" => $item->get_categoryid(), "eventtype" => "reply",
            "matchstatus" => "", "matchpriority" => "", "previousstatus" => "", "unassigned" => 0,
            "sortorder" => 0, "actiontype" => "priority", "actionvalue" => "high",
        ], true);
        \local_helpdesk\local\automation_rules::toggle(true);
        $this->setUser($author);
        \local_helpdesk\local\ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($author) {
            \local_helpdesk\local\ticket_workflow::reply($fresh, (int)$author->id, "Erased public reply");
        });
        $this->assertTrue($DB->record_exists("local_helpdesk_auto_job", ["ruleid" => $ruleid]));
        $this->setAdminUser();
        $ownercontext = context_user::instance($owner->id);
        provider::export_user_data(new approved_contextlist($owner, "local_helpdesk", [$ownercontext->id]));
        $path = [get_string("pluginname", "local_helpdesk"), get_string("automationaudit", "local_helpdesk")];
        $export = writer::with_context($ownercontext)->get_data($path);
        $this->assertCount(1, $export->executions);
        $this->assertNull($export->executions[0]->ruleid);
        $context = context_user::instance($author->id);
        provider::delete_data_for_user(new approved_contextlist($author, "local_helpdesk", [$context->id]));
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", ["ruleid" => $ruleid]));
        $this->assertTrue($DB->record_exists("local_helpdesk_auto_rule", ["id" => $ruleid]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket", ["id" => $item->get_id()]));
        \local_helpdesk\local\automation_engine::run();
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_MEDIUM, $item->get_priority());
    }

    /**
     * Rule authors and explicit assignment targets are covered by privacy discovery and erasure.
     *
     * @covers \local_helpdesk\local\automation_rules
     * @covers \local_helpdesk\local\automation_dispatcher
     */
    public function test_automation_privacy(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $admin = clone $USER;
        $target = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->conversation($owner->id);
        $rule = \local_helpdesk\local\automation_rules::save(0, [
            "name" => "Private rule", "categoryid" => $item->get_categoryid(), "eventtype" => "created",
            "matchstatus" => "", "matchpriority" => "", "previousstatus" => "", "unassigned" => 0,
            "sortorder" => 0, "actiontype" => "agent", "actionvalue" => (string)$target->id,
        ], true);
        \local_helpdesk\local\automation_rules::toggle(true);
        \local_helpdesk\local\automation_dispatcher::enqueue($item, "created", (int)$item->get_id());
        $admincontext = context_user::instance($admin->id);
        $targetcontext = context_user::instance($target->id);
        $this->assertContains((int)$targetcontext->id,
            array_map("intval", provider::get_contexts_for_userid($target->id)->get_contextids()));
        provider::export_user_data(new approved_contextlist($admin, "local_helpdesk", [$admincontext->id]));
        $path = [get_string("pluginname", "local_helpdesk"), get_string("automations", "local_helpdesk"), (string)$rule];
        $export = writer::with_context($admincontext)->get_data($path);
        $this->assertSame("Private rule", $export->name);
        $this->assertFalse(property_exists($export, "actionvalue"));
        provider::delete_data_for_user(new approved_contextlist($target, "local_helpdesk", [$targetcontext->id]));
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_rule", ["id" => $rule]));
        $this->assertFalse($DB->record_exists("local_helpdesk_auto_job", ["ruleid" => $rule]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket", ["id" => $item->get_id()]));
    }

    /**
     * Private saved views are discovered, exported and deleted in their owner's context.
     *
     * @covers \local_helpdesk\local\saved_views
     */
    public function test_saved_view_privacy(): void {
        global $DB;
        $this->resetAfterTest();
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        $this->setUser($first);
        $id = \local_helpdesk\local\saved_views::save("Private view", ["search" => "Personal search"]);
        $this->setUser($second);
        $other = \local_helpdesk\local\saved_views::save("Other view", []);
        $context = context_user::instance($first->id);
        $contexts = provider::get_contexts_for_userid($first->id);
        $this->assertContains((int)$context->id, array_map("intval", $contexts->get_contextids()));
        $approved = new approved_contextlist($first, "local_helpdesk", [$context->id]);
        provider::export_user_data($approved);
        $path = [get_string("pluginname", "local_helpdesk"), get_string("savedviews", "local_helpdesk")];
        $export = writer::with_context($context)->get_data($path);
        $this->assertCount(1, $export->views);
        $this->assertSame("Private view", $export->views[0]->name);
        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists("local_helpdesk_saved_view", ["id" => $id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_saved_view", ["id" => $other]));
    }

    /**
     * Authored templates and temporary batch records are exported and erased for their owner.
     *
     * @covers \local_helpdesk\local\canned_responses
     * @covers \local_helpdesk\local\bulk_preview
     */
    public function test_productivity_privacy(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $author = clone $USER;
        $owner = $this->getDataGenerator()->create_user();
        $ticket = $this->conversation($owner->id);
        $id = \local_helpdesk\local\canned_responses::save(0, "personal", 0, "Private reply", "Personal text");
        $token = \local_helpdesk\local\bulk_preview::create([$ticket->get_id()],
            \local_helpdesk\local\bulk_operations::normalise("priority", ticket::PRIORITY_HIGH, 0, ""));
        $batch = \local_helpdesk\local\bulk_preview::get($token);
        $context = context_user::instance($author->id);
        $approved = new approved_contextlist($author, "local_helpdesk", [$context->id]);
        provider::export_user_data($approved);
        $root = [get_string("pluginname", "local_helpdesk")];
        $export = writer::with_context($context)->get_data(array_merge($root,
            [get_string("cannedresponses", "local_helpdesk"), (string)$id]));
        $this->assertSame("Personal text", $export->body);
        $export = writer::with_context($context)->get_data(array_merge($root,
            [get_string("bulkactions", "local_helpdesk"), (string)$batch->id]));
        $this->assertSame("priority", $export->operation);
        $this->assertFalse(property_exists($export, "token"));
        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists("local_helpdesk_canned", ["id" => $id]));
        $this->assertFalse($DB->record_exists("local_helpdesk_bulk", ["id" => $batch->id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket", ["id" => $ticket->get_id()]));
    }

    /**
     * Author export includes a private note; requester export does not include another user's note.
     *
     * @covers \local_helpdesk\local\internal_notes
     */
    public function test_internal_note_privacy(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $author = clone $USER;
        $owner = $this->getDataGenerator()->create_user();
        $ticket = $this->conversation($owner->id);
        $id = \local_helpdesk\local\internal_notes::add((int)$ticket->get_id(), "Private audit note");
        $fs = get_file_storage();
        $fs->create_file_from_string([
            "contextid" => context_system::instance()->id, "component" => "local_helpdesk",
            "filearea" => "response", "itemid" => $id, "filepath" => "/", "filename" => "note.txt",
        ], "secret");
        $path = [get_string("pluginname", "local_helpdesk"), get_string("internalnotes", "local_helpdesk"), (string)$id];
        $ownercontext = context_user::instance($owner->id);
        provider::export_user_data(new approved_contextlist($owner, "local_helpdesk", [$ownercontext->id]));
        $this->assertEmpty(writer::with_context($ownercontext)->get_data($path));
        $authorcontext = context_user::instance($author->id);
        $approved = new approved_contextlist($author, "local_helpdesk", [$authorcontext->id]);
        provider::export_user_data($approved);
        $export = writer::with_context($authorcontext)->get_data($path);
        $this->assertSame("Private audit note", $export->message);
        provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists("local_helpdesk_response", ["id" => $id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket", ["id" => $ticket->get_id()]));
        $this->assertEmpty($fs->get_area_files(context_system::instance()->id, "local_helpdesk", "response", $id));
    }

    /**
     * User context discovery is not confused with course or system context IDs.
     */
    public function test_context_discovery_and_export(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $ticket = $this->conversation($owner->id);
        $context = context_user::instance($owner->id);
        $contexts = provider::get_contexts_for_userid($owner->id);
        $this->assertEquals([(int)$context->id], array_values(array_map("intval", $contexts->get_contextids())));
        $this->assertEmpty(provider::get_contexts_for_userid($other->id)->get_contextids());
        $approved = new approved_contextlist($owner, "local_helpdesk", [$context->id]);
        provider::export_user_data($approved);
        $path = [get_string("pluginname", "local_helpdesk"), get_string("tickets", "local_helpdesk"),
            (string)$ticket->get_id()];
        $export = writer::with_context($context)->get_data($path);
        $this->assertEquals("Private subject", $export->subject);
        $this->assertEquals("Private content", $export->description);
    }

    /**
     * Assigned-agent privacy removes personal identifiers without deleting another user's ticket.
     *
     * @covers \local_helpdesk\local\ticket_assignment
     */
    public function test_assignee_privacy(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $agent = $this->getDataGenerator()->create_user();
        $item = $this->conversation($owner->id);
        $categoryid = (int)$item->get_categoryid();
        \local_helpdesk\local\legacy_category_service::change($categoryid, [$agent->id], true);
        (new \local_helpdesk\local\staff_service())->change($agent->id, "enable");
        \local_helpdesk\local\ticket_assignment::assign((int)$item->get_id(), $categoryid, 0, (int)$agent->id,
            \local_helpdesk\local\ticket_history::fingerprint($item));
        $context = context_user::instance($agent->id);
        $approved = new approved_contextlist($agent, "local_helpdesk", [$context->id]);
        provider::export_user_data($approved);
        $path = [get_string("pluginname", "local_helpdesk"), get_string("workflowassign", "local_helpdesk")];
        $export = writer::with_context($context)->get_data($path);
        $this->assertCount(1, $export->assignments);
        provider::delete_data_for_user($approved);
        $item->refresh();
        $this->assertSame(0, $item->get_assigneduserid());
        $this->assertEquals($owner->id, $item->get_userid());
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket_history", ["newuserid" => $agent->id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket_history", ["ticketid" => $item->get_id()]));
    }

    /**
     * Approved deletion removes owned tickets and attachments, not another conversation.
     */
    public function test_delete_owned_conversation_and_files(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $mine = $this->conversation($owner->id);
        $theirs = $this->conversation($other->id);
        $fs = get_file_storage();
        $fs->create_file_from_string([
            "contextid" => context_system::instance()->id, "component" => "local_helpdesk",
            "filearea" => "ticket", "itemid" => $mine->get_id(), "filepath" => "/", "filename" => "private.txt",
        ], "private data");
        $context = context_user::instance($owner->id);
        provider::delete_data_for_user(new approved_contextlist($owner, "local_helpdesk", [$context->id]));
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket", ["id" => $mine->get_id()]));
        $this->assertTrue($DB->record_exists("local_helpdesk_ticket", ["id" => $theirs->get_id()]));
        $this->assertEmpty($fs->get_area_files(context_system::instance()->id, "local_helpdesk", "ticket", $mine->get_id()));
    }
}
