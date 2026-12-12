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
 * Internal note isolation tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_course;
use context_system;
use local_helpdesk\local\conversation_query;
use local_helpdesk\local\internal_notes;
use local_helpdesk\local\response_visibility;
use local_helpdesk\local\staff_service;
use local_helpdesk\local\legacy_category_service;
use local_helpdesk\mail\ticket_mail;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;

/**
 * Exercise private notes without changing public conversation behaviour.
 *
 * @covers \local_helpdesk\local\internal_notes
 * @covers \local_helpdesk\local\response_visibility
 * @covers \local_helpdesk\local\conversation_query
 * @covers \local_helpdesk\model\response
 * @covers \local_helpdesk\mail\ticket_mail
 */
final class internal_notes_test extends advanced_testcase {
    /**
     * Create a ticket in a separate category.
     *
     * @param int $owner Requester ID.
     * @param int $courseid Course ID.
     * @return ticket
     */
    private function fixture(int $owner, int $courseid = 0): ticket {
        global $DB, $PAGE;
        $PAGE->set_context(context_system::instance());
        $category = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "Notes " . $DB->count_records("local_helpdesk_category"), "description" => "", "createdat" => time(),
        ]);
        $item = new ticket([
            "userid" => $owner, "courseid" => $courseid, "categoryid" => $category,
            "subject" => "Private notes", "description" => "Original request",
            "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time() - 100, "updatedat" => time() - 100,
        ]);
        $item->save();
        return $item;
    }

    /**
     * Add native note permissions to a separate role without modifying the managed staff role.
     *
     * @param int $userid User.
     * @param bool $add Add permission.
     * @return int
     */
    private function grant(int $userid, bool $add = true): int {
        $context = context_system::instance();
        $role = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:viewinternalnotes", CAP_ALLOW, $role, $context->id);
        if ($add) {
            assign_capability("local/helpdesk:addinternalnotes", CAP_ALLOW, $role, $context->id);
        }
        role_assign($role, $userid, $context->id);
        return $role;
    }

    /**
     * Creation preserves operational fields and cannot invoke public notifications.
     */
    public function test_note_does_not_change_workflow_or_notify(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $before = $DB->get_record("local_helpdesk_ticket", ["id" => $item->get_id()]);
        $messages = $this->redirectMessages();
        $events = $this->redirectEvents();
        $id = internal_notes::add((int)$item->get_id(), "<p>Private content</p>");
        $entry = response::get_by_id($id);
        $this->assertSame(response::TYPE_INTERNAL, $entry->get_type());
        $this->assertEquals($before, $DB->get_record("local_helpdesk_ticket", ["id" => $item->get_id()]));
        (new ticket_mail())->send_response($item, $entry);
        $this->assertEmpty($messages->get_messages());
        $notes = array_values(array_filter($events->get_events(), static function($event) {
            return $event instanceof \local_helpdesk\event\internal_note_created;
        }));
        $this->assertCount(1, $notes);
        $this->assertStringNotContainsString("Private content", json_encode($notes[0]->get_data()));
        $events->close();
        $messages->close();
    }

    /**
     * Owners and auditors cannot count notes, retrieve private attachments, or create notes.
     */
    public function test_owner_and_auditor_visibility(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $auditor = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $id = internal_notes::add((int)$item->get_id(), "Secret note");
        $entry = response::get_by_id($id);
        get_file_storage()->create_file_from_string([
            "contextid" => context_system::instance()->id, "component" => "local_helpdesk",
            "filearea" => "response", "itemid" => $id, "filepath" => "/", "filename" => "secret.txt",
        ], "secret");
        $this->assertSame(1, conversation_query::page($item)["total"]);
        $this->assertSame(1, conversation_query::attachments($item)["total"]);
        $role = $this->grant($auditor->id);
        assign_capability("local/helpdesk:viewall", CAP_ALLOW, $role, context_system::instance()->id);
        require_once($CFG->dirroot . "/local/helpdesk/lib.php");
        foreach ([$owner, $auditor] as $user) {
            $this->setUser($user);
            $this->assertFalse(response_visibility::can_view($item, $entry));
            $this->assertFalse(response_visibility::can_add($item));
            $this->assertSame(0, conversation_query::page($item)["total"]);
            $this->assertSame(0, conversation_query::attachments($item)["total"]);
            $this->assertFalse(local_helpdesk_pluginfile(null, null, context_system::instance(), "response",
                [$id, "secret.txt"], true));
        }
        $this->expectException(\required_capability_exception::class);
        internal_notes::add((int)$item->get_id(), "Unauthorized");
    }

    /**
     * Scoped staff need both capabilities and the active category relationship.
     */
    public function test_scope_and_revocation(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $agent = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $other = $this->fixture($owner->id);
        legacy_category_service::change((int)$item->get_categoryid(), [$agent->id], true);
        (new staff_service())->change($agent->id, "enable");
        $role = $this->grant($agent->id, false);
        $this->setUser($agent);
        $this->assertTrue(response_visibility::can_view_internal($item));
        $this->assertFalse(response_visibility::can_add($item));
        $this->assertFalse(response_visibility::can_view_internal($other));
        assign_capability("local/helpdesk:addinternalnotes", CAP_ALLOW, $role, context_system::instance()->id);
        $id = internal_notes::add((int)$item->get_id(), "Scoped note");
        $this->assertTrue(response_visibility::can_view($item, response::get_by_id($id)));
        $this->setAdminUser();
        role_unassign($role, $agent->id, context_system::instance()->id);
        $this->setUser($agent);
        $this->assertSame(0, conversation_query::page($item)["total"]);
        $this->assertFalse(response_visibility::can_add($item));
    }

    /**
     * A native course prohibition overrides system-level note permissions.
     */
    public function test_course_prohibition(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $agent = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $item = $this->fixture($owner->id, $course->id);
        legacy_category_service::change((int)$item->get_categoryid(), [$agent->id], true);
        (new staff_service())->change($agent->id, "enable");
        $role = $this->grant($agent->id);
        $context = context_course::instance($course->id);
        assign_capability("local/helpdesk:viewinternalnotes", CAP_PROHIBIT, $role, $context->id);
        role_assign($role, $agent->id, $context->id);
        $this->setUser($agent);
        $this->assertFalse(response_visibility::can_view_internal($item));
        $this->assertFalse(response_visibility::can_add($item));
    }

    /**
     * Public integration SQL excludes notes before pagination.
     */
    public function test_public_predicate(): void {
        global $DB, $USER;
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $id = internal_notes::add((int)$item->get_id(), "Excluded note");
        $reply = new response([
            "ticketid" => $item->get_id(), "userid" => $USER->id, "type" => response::TYPE_MESSAGE,
            "message" => "Public reply", "createdat" => time(),
        ]);
        $reply->save($item);
        [$types, $params] = response_visibility::condition("type", "testtype");
        $records = $DB->get_records_select("local_helpdesk_response", "ticketid = :ticketid AND {$types}",
            ["ticketid" => $item->get_id()] + $params);
        $this->assertCount(1, $records);
        $this->assertArrayNotHasKey($id, $records);
        $this->assertArrayHasKey($reply->get_id(), $records);
    }

    /**
     * The bundled report excludes notes; unsafe customised reports block creation without rewriting SQL.
     *
     * @covers \local_helpdesk\util\reports
     */
    public function test_bi_report_guard(): void {
        global $DB, $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        $definition = json_decode(file_get_contents($CFG->dirroot . "/local/helpdesk/db/files/page-assignment_reports.json"));
        $sql = $definition->blocks[0]->elements[0]->commandsql;
        $this->assertStringContainsString("WHERE r.type IN ('message', 'status', 'info')", $sql);
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $custom = "SELECT id, message FROM {local_helpdesk_response}";
        $elementid = $DB->insert_record("local_kopere_bi_element", (object)[
            "refkey" => "private_test", "commandsql" => $custom,
        ]);
        try {
            internal_notes::add((int)$item->get_id(), "Blocked");
            $this->fail("Unsafe report did not block the note");
        } catch (\moodle_exception $e) {
            $this->assertSame("internalnotebireview", $e->errorcode);
        }
        $this->assertSame($custom, $DB->get_field("local_kopere_bi_element", "commandsql", ["id" => $elementid]));
        $this->assertFalse($DB->record_exists("local_helpdesk_response", ["ticketid" => $item->get_id()]));
    }

    /**
     * Notes cannot be edited through the legacy response model.
     */
    public function test_immutable_note(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $id = internal_notes::add((int)$item->get_id(), "Original");
        $entry = response::get_by_id($id);
        $entry->set_type(response::TYPE_MESSAGE);
        $this->expectException(\moodle_exception::class);
        $entry->save($item);
    }
}
