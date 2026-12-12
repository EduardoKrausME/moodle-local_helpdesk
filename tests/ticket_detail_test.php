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
 * Ticket detail regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\central_return;
use local_helpdesk\local\conversation_query;
use local_helpdesk\local\ticket_detail_page;
use local_helpdesk\local\ticket_history;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;

/**
 * Verify bounded conversations, file paths and central navigation.
 *
 * @covers \local_helpdesk\local\conversation_query
 * @covers \local_helpdesk\local\central_return
 * @covers \local_helpdesk\local\ticket_detail_page
 * @covers \local_helpdesk\util\files
 */
final class ticket_detail_test extends advanced_testcase {
    /**
     * Create a ticket belonging to the supplied requester.
     *
     * @param int $owner Requester.
     * @return ticket
     */
    private function fixture(int $owner): ticket {
        global $DB, $PAGE;
        $PAGE->set_context(context_system::instance());
        $categoryid = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "Support", "description" => "", "createdat" => time(),
        ]);
        $item = new ticket([
            "userid" => $owner, "categoryid" => $categoryid, "subject" => "Conversation",
            "description" => "Request", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $item->save();
        return $item;
    }

    /**
     * Insert a legacy response with deterministic timestamp ties.
     *
     * @param ticket $item Ticket.
     * @param int $author Author.
     * @param string $type Response type.
     * @param string $message Message.
     * @return int
     */
    private function reply(ticket $item, int $author, string $type, string $message): int {
        $response = new response([
            "ticketid" => $item->get_id(), "userid" => $author, "type" => $type,
            "message" => $message, "createdat" => 1797000000,
        ]);
        return (int)$response->save($item);
    }

    /**
     * Page boundaries remain stable when a new response arrives, even with equal timestamps.
     */
    public function test_conversation_snapshot(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $ids = [];
        for ($i = 0; $i < 31; $i++) {
            $ids[] = $this->reply($item, $owner->id, response::TYPE_MESSAGE, "Message {$i}");
        }
        $this->reply($item, 0, response::TYPE_INFO, "Legacy information");
        $first = conversation_query::page($item);
        $this->assertSame(31, $first["total"]);
        $this->assertSame(array_slice($ids, 6), array_column($first["responses"], "id"));
        $new = $this->reply($item, 0, response::TYPE_STATUS, "System event");
        $older = conversation_query::page($item, 1, $first["snapshot"]);
        $this->assertSame(array_slice($ids, 0, 6), array_column($older["responses"], "id"));
        $this->assertSame(31, $older["total"]);
        $latest = conversation_query::page($item);
        $this->assertSame(32, $latest["total"]);
        $last = end($latest["responses"]);
        $this->assertSame($new, $last["id"]);
        $this->assertTrue($last["has_status"]);
        $this->assertSame(get_string("coresystem"), $last["user_fullname"]);
    }

    /**
     * Direct calls must not disclose another requester's messages.
     */
    public function test_conversation_access_denied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $this->reply($item, $owner->id, response::TYPE_MESSAGE, "Private");
        $this->setUser($other);
        $this->expectException(\required_capability_exception::class);
        conversation_query::page($item);
    }

    /**
     * Nested attachment paths are preserved and the other ticket is not included.
     */
    public function test_nested_attachment_paths(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $id = $this->reply($item, $owner->id, response::TYPE_MESSAGE, "Attachment");
        get_file_storage()->create_file_from_string([
            "contextid" => context_system::instance()->id, "component" => "local_helpdesk",
            "filearea" => "response", "itemid" => $id, "filepath" => "/folder/",
            "filename" => "x.txt",
        ], "content");
        $page = conversation_query::page($item);
        $file = $page["responses"][0]["responsefiles"][0];
        $this->assertStringContainsString("/folder/x.txt", rawurldecode($file["fullurl"]));
        $this->assertSame("x.txt", $file["filename"]);
        $attachments = conversation_query::attachments($item);
        $this->assertSame(1, $attachments["total"]);
        $this->assertSame($file["fullurl"], $attachments["files"][0]["fullurl"]);
    }

    /**
     * Attachment pages are bounded independently of the conversation.
     */
    public function test_attachment_pagination(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $id = $this->reply($item, $owner->id, response::TYPE_MESSAGE, "Files");
        $storage = get_file_storage();
        for ($i = 0; $i < 27; $i++) {
            $storage->create_file_from_string([
                "contextid" => context_system::instance()->id, "component" => "local_helpdesk",
                "filearea" => "response", "itemid" => $id, "filepath" => "/",
                "filename" => "file{$i}.txt",
            ], "content");
        }
        $first = conversation_query::attachments($item, 0);
        $second = conversation_query::attachments($item, 1);
        $this->assertSame(27, $first["total"]);
        $this->assertCount(25, $first["files"]);
        $this->assertCount(2, $second["files"]);
        $this->assertEmpty(array_intersect(array_column($first["files"], "filename"), array_column($second["files"], "filename")));
    }

    /**
     * Untrusted legacy HTML is cleaned at the rendering boundary.
     */
    public function test_conversation_cleans_html(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $this->reply($item, $owner->id, response::TYPE_MESSAGE, "<p onclick=\"alert(1)\">Visible</p><script>alert(2)</script>");
        $page = conversation_query::page($item);
        $message = $page["responses"][0]["message"];
        $this->assertStringContainsString("Visible", $message);
        $this->assertStringNotContainsString("<script", $message);
        $this->assertStringNotContainsString("onclick", $message);
    }

    /**
     * Preserve only allowed central parameters and never an external destination or mutation.
     */
    public function test_central_return_roundtrip(): void {
        $this->resetAfterTest();
        $token = central_return::encode([
            "search" => "Course access", "tab" => "mine", "find_status" => "pending",
            "sort" => "updated", "pagesize" => 50, "action" => "delete", "url" => "https://example.invalid",
            "profile_filter" => [3 => str_repeat("a", 64)],
        ], 2);
        $state = central_return::decode($token);
        $this->assertSame(2, $state["page"]);
        $this->assertSame("mine", $state["filters"]["tab"]);
        $params = central_return::url($token)->params();
        $this->assertSame("Course access", $params["search"]);
        $this->assertEquals(2, $params["page"]);
        $this->assertArrayNotHasKey("action", $params);
        $this->assertArrayNotHasKey("url", $params);
        $this->assertSame([], central_return::decode("https://example.invalid"));
        $this->assertStringContainsString("/local/helpdesk/index.php", central_return::url("invalid")->out(false));
    }

    /**
     * Read-only viewers cannot see operational or requester profile details.
     */
    public function test_readonly_detail_permissions(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user(["phone1" => "123456789"]);
        $viewer = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $this->reply($item, $owner->id, response::TYPE_MESSAGE, "Visible conversation");
        $role = $this->getDataGenerator()->create_role();
        $context = context_system::instance();
        assign_capability("local/helpdesk:viewall", CAP_ALLOW, $role, $context->id);
        role_assign($role, $viewer->id, $context->id);
        $this->setUser($viewer);
        $data = ticket_detail_page::prepare($item, "");
        $this->assertFalse($data["staff"]);
        $this->assertFalse($data["canchange"]);
        $this->assertFalse($data["has_workflow"]);
        $this->assertFalse($data["can_reply"]);
        $this->assertFalse($data["has_requester_info"]);
        $this->assertFalse($data["has_requester_courses"]);
        $this->assertArrayNotHasKey("agentname", $data);
        $this->assertCount(1, $data["responses"]);
        $this->expectException(\required_capability_exception::class);
        ticket_detail_page::update($item, "priority", ticket::PRIORITY_HIGH, ticket_history::fingerprint($item));
    }

    /**
     * Priority and status operations share the fingerprint and lock.
     */
    public function test_stale_property_update(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $item = $this->fixture($owner->id);
        $expected = ticket_history::fingerprint($item);
        ticket_detail_page::update($item, "priority", ticket::PRIORITY_HIGH, $expected);
        $item->refresh();
        $this->assertSame(ticket::PRIORITY_HIGH, $item->get_priority());
        $this->expectException(\moodle_exception::class);
        ticket_detail_page::update($item, "status", ticket::STATUS_PENDING, $expected);
    }
}
