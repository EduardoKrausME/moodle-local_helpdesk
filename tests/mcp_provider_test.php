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
 * Tests for the optional Helpdesk MCP provider.
 *
 * @package local_helpdesk
 * @copyright 2026 Eduardo Kraus
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use local_helpdesk\mcp\provider;
use local_helpdesk\mcp\read_tool;
use local_helpdesk\mcp\write_tool;
use local_mcp\security\authenticated_identity;

/**
 * MCP auto discovery, schema and ownership security coverage.
 */
final class mcp_provider_test extends \advanced_testcase {
    /**
     * Skip the integration test when local_mcp is absent.
     *
     * @return void Result.
     */
    private function require_mcp(): void {
        if (!interface_exists('\local_mcp\extension\read_provider_interface')) {
            $this->markTestSkipped('Optional local_mcp plugin is not installed.');
        }
    }

    /**
     * Verify provider tools and JSON Schema contracts.
     *
     * @covers \local_helpdesk\mcp\provider
     * @return void Result.
     */
    public function test_discovery_and_schemas(): void {
        $this->require_mcp();
        $provider = new provider();
        $reads = $provider->get_read_tools();
        $writes = $provider->get_write_tools();
        $readnames = array_map(static function($tool): string {
            return $tool->get_name();
        }, $reads);
        $writenames = array_map(static function($tool): string {
            return $tool->get_name();
        }, $writes);
        $this->assertSame([
            'helpdesk_list_tickets', 'helpdesk_get_ticket', 'helpdesk_list_categories',
            'helpdesk_ticket_stats',
        ], $readnames);
        $this->assertSame([
            'helpdesk_create_ticket', 'helpdesk_reply_ticket',
            'helpdesk_update_ticket',
        ], $writenames);
        foreach (array_merge($reads, $writes) as $tool) {
            $schema = $tool->get_input_schema();
            $issues = [];
            \local_mcp\protocol\tool_schema::normalize($schema, $issues);
            $this->assertSame([], array_filter($issues, static function($issue): bool {
                return !$issue['repaired'];
            }), 'Invalid schema: ' . $tool->get_name());
            $this->assertSame('object', $schema['type']);
            $this->assertFalse($schema['additionalProperties']);
        }
        $this->assertSame("local/helpdesk:view", $reads[3]->get_required_capability());
    }

    /**
     * Verify that ticket ownership is enforced.
     *
     * @covers \local_helpdesk\mcp\read_tool
     * @covers \local_helpdesk\local\internal_notes
     * @return void Result.
     */
    public function test_ticket_reads_do_not_expose_other_users_tickets(): void {
        global $DB;
        $this->require_mcp();
        $this->resetAfterTest();
        $owner = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $categoryid = $DB->insert_record('local_helpdesk_category', (object)[
            'name' => 'MCP test', 'description' => '', 'createdat' => time(),
        ]);
        $ticketid = $DB->insert_record('local_helpdesk_ticket', (object)[
            'idkey' => 202610110001, 'categoryid' => $categoryid, 'userid' => $owner->id,
            'courseid' => 0, 'subject' => 'Private ticket', 'description' => 'Private text',
            'status' => 'open', 'priority' => 'medium', 'createdat' => time(),
            'updatedat' => time(), 'answeredat' => 0, 'resolvedat' => 0,
            'closedat' => 0, 'remindedat' => 0,
        ]);
        $this->setAdminUser();
        \local_helpdesk\local\internal_notes::add((int)$ticketid, "MCP must not expose this");
        $read = new read_tool("get_ticket");
        $identity = new authenticated_identity((int)$owner->id, "manual", ["read"]);
        $result = $read->execute(['ticketid' => $ticketid], $identity);
        $this->assertSame("Private ticket", $result["subject"]);
        $this->assertSame(0, $result["response_total"]);
        $this->assertEmpty($result["responses"]);
        $outsider = new authenticated_identity((int)$other->id, 'manual', ['read']);
        $list = (new read_tool('list_tickets'))->execute([], $outsider);
        $this->assertSame(0, $list['total']);
        $this->expectException(\local_mcp\exception\api_exception::class);
        $read->execute(['ticketid' => $ticketid], $outsider);
    }

    /**
     * Scoped identities receive only authorised rows and cannot preview or perform cross-scope updates.
     *
     * @covers \local_helpdesk\mcp\read_tool
     * @covers \local_helpdesk\mcp\write_tool
     */
    public function test_scoped_mcp_identity(): void {
        global $DB;
        $this->require_mcp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $agent = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        $categories = [];
        $tickets = [];
        for ($i = 0; $i < 2; $i++) {
            $categoryid = $DB->insert_record("local_helpdesk_category", (object)[
                "name" => "Category {$i}", "description" => "", "createdat" => time(),
            ]);
            $categories[] = $categoryid;
            $ticketid = $DB->insert_record("local_helpdesk_ticket", (object)[
                "idkey" => 202612110001 + $i, "categoryid" => $categoryid, "userid" => $owner->id,
                "courseid" => 0, "subject" => "Ticket {$i}", "description" => "Private text",
                "status" => "open", "priority" => "medium", "createdat" => time(),
                "updatedat" => time(), "answeredat" => 0, "resolvedat" => 0, "closedat" => 0, "remindedat" => 0,
            ]);
            $tickets[] = $ticketid;
        }
        \local_helpdesk\local\legacy_category_service::change($categories[0], [$agent->id], true);
        (new \local_helpdesk\local\staff_service())->change($agent->id, "enable");
        $identity = new authenticated_identity((int)$agent->id, "manual", ["read", "write"]);
        $list = (new read_tool("list_tickets"))->execute([], $identity);
        $this->assertEquals(1, $list["total"]);
        $this->assertEquals($tickets[0], $list["tickets"][0]["id"]);
        $stats = (new read_tool("ticket_stats"))->execute([], $identity);
        $this->assertEquals(1, $stats["total"]);
        $write = new write_tool("update_ticket");
        $preview = $write->preview(["ticketid" => $tickets[0], "priority" => "high"], $identity);
        $this->assertTrue($preview["requires_confirmation"]);
        try {
            $write->preview(["ticketid" => $tickets[0], "categoryid" => $categories[1]], $identity);
            $this->fail("Cross-scope destination accepted.");
        } catch (\local_mcp\exception\api_exception $exception) {
            $this->assertEquals($categories[0], $DB->get_field("local_helpdesk_ticket", "categoryid", ["id" => $tickets[0]]));
        }
        $this->expectException(\local_mcp\exception\api_exception::class);
        $write->execute(["ticketid" => $tickets[1], "priority" => "high"], $identity);
    }

    /**
     * Combined MCP updates transfer before closure and reopen before a subsequent transfer.
     *
     * @covers \local_helpdesk\mcp\write_tool
     * @covers \local_helpdesk\local\ticket_assignment
     * @covers \local_helpdesk\local\ticket_workflow
     */
    public function test_mcp_transfer_and_close(): void {
        global $DB, $USER;
        $this->require_mcp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $first = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "First", "description" => "", "createdat" => time(),
        ]);
        $second = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "Second", "description" => "", "createdat" => time(),
        ]);
        $id = $DB->insert_record("local_helpdesk_ticket", (object)[
            "idkey" => 202612120001, "userid" => $owner->id, "courseid" => 0, "categoryid" => $first,
            "subject" => "Transfer", "description" => "Test", "status" => "open", "priority" => "medium",
            "createdat" => time(), "updatedat" => time(), "answeredat" => 0, "resolvedat" => 0,
            "closedat" => 0, "remindedat" => 0,
        ]);
        $identity = new authenticated_identity((int)$USER->id, "manual", ["read", "write"]);
        $tool = new write_tool("update_ticket");
        $arguments = ["ticketid" => $id, "categoryid" => $second, "status" => "closed"];
        $this->assertTrue($tool->preview($arguments, $identity)["requires_confirmation"]);
        $result = $tool->execute($arguments, $identity);
        $this->assertEquals($second, $result["categoryid"]);
        $this->assertEquals("closed", $result["status"]);
        $arguments = ["ticketid" => $id, "categoryid" => $first, "status" => "progress", "reason" => "Issue returned"];
        $this->assertTrue($tool->preview($arguments, $identity)["requires_confirmation"]);
        $result = $tool->execute($arguments, $identity);
        $this->assertEquals($first, $result["categoryid"]);
        $this->assertEquals("progress", $result["status"]);
        $this->assertEquals(4, $DB->count_records("local_helpdesk_ticket_history", ["ticketid" => $id]));
    }

    /**
     * Course enrolment does not override an explicit Helpdesk creation prohibition.
     *
     * @covers \local_helpdesk\mcp\write_tool
     */
    public function test_mcp_course_creation_capability(): void {
        global $DB;
        $this->require_mcp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($user->id, $course->id);
        $context = \context_course::instance($course->id);
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:view", CAP_PROHIBIT, $roleid, $context->id);
        role_assign($roleid, $user->id, $context->id);
        $categoryid = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "Support", "description" => "", "createdat" => time(),
        ]);
        $identity = new authenticated_identity((int)$user->id, "manual", ["read", "write"]);
        $arguments = ["categoryid" => $categoryid, "courseid" => $course->id,
            "subject" => "Help", "description" => "Course request"];
        $tool = new write_tool("create_ticket");
        try {
            $tool->preview($arguments, $identity);
            $this->fail("Creation preview ignored a course-level prohibition.");
        } catch (\local_mcp\exception\api_exception $exception) {
            $this->assertFalse($DB->record_exists("local_helpdesk_ticket", ["userid" => $user->id]));
        }
        $this->expectException(\local_mcp\exception\api_exception::class);
        $tool->execute($arguments, $identity);
    }

    /**
     * MCP creation uses the same configured distribution policy as the Moodle form.
     *
     * @covers \local_helpdesk\mcp\write_tool
     * @covers \local_helpdesk\local\ticket_assignment
     * @covers \local_helpdesk\local\ticket_distribution
     */
    public function test_mcp_creation_distribution(): void {
        global $DB;
        $this->require_mcp();
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        $agent = $this->getDataGenerator()->create_user();
        $departments = new \local_helpdesk\local\department_service();
        $department = $departments->save(0, "MCP distribution", "", 0);
        $category = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => "MCP distribution", "description" => "", "createdat" => time(),
        ]);
        $departments->associate($category, $department, 0, 0);
        $teams = new \local_helpdesk\local\team_service();
        $team = $teams->save(0, $department, "MCP team", "", 0);
        $teams->set_category($team, $category, true);
        $teams->add_members($team, [$agent->id]);
        (new \local_helpdesk\local\staff_service())->change($agent->id, "enable");
        $policy = \local_helpdesk\local\distribution_policy::fingerprint($teams->get($team));
        \local_helpdesk\local\distribution_policy::save($team, "roundrobin", 1, $policy);
        $identity = new authenticated_identity((int)$owner->id, "manual", ["read", "write"]);
        $arguments = ["categoryid" => $category, "subject" => "MCP routing", "description" => "New request"];
        $tool = new write_tool("create_ticket");
        $tool->preview($arguments, $identity);
        $this->assertFalse($DB->record_exists("local_helpdesk_ticket", ["userid" => $owner->id]));
        $result = $tool->execute($arguments, $identity);
        $item = $DB->get_record("local_helpdesk_ticket", ["id" => $result["id"]], "*", MUST_EXIST);
        $this->assertEquals($agent->id, $item->assigneduserid);
        $this->assertEquals($team, $item->teamid);
        $this->assertEquals($owner->id, $item->userid);
    }

    /**
     * Viewall permits reading other people's tickets but not creating new tickets through MCP.
     *
     * @covers \local_helpdesk\mcp\read_tool
     * @covers \local_helpdesk\mcp\write_tool
     */
    public function test_viewall_read_only_mcp_access(): void {
        global $DB;
        $this->require_mcp();
        $this->resetAfterTest();

        $context = \context_system::instance();
        $viewer = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability('local/helpdesk:viewall', CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $viewer->id, $context->id);

        $owner = $this->getDataGenerator()->create_user();
        $categoryid = $DB->insert_record('local_helpdesk_category', (object)[
            'name' => 'Readonly MCP category', 'description' => '', 'createdat' => time(),
        ]);
        $ticketid = $DB->insert_record('local_helpdesk_ticket', (object)[
            'idkey' => 202610260001, 'categoryid' => $categoryid, 'userid' => $owner->id,
            'courseid' => 0, 'subject' => 'Readonly MCP ticket', 'description' => 'Private text',
            'status' => 'open', 'priority' => 'medium', 'createdat' => time(),
            'updatedat' => time(), 'answeredat' => 0, 'resolvedat' => 0,
            'closedat' => 0, 'remindedat' => 0,
        ]);
        $identity = new authenticated_identity((int)$viewer->id, 'manual', ['read', 'write']);
        $list = (new read_tool('list_tickets'))->execute([], $identity);
        $this->assertSame(1, $list['total']);
        $item = (new read_tool('get_ticket'))->execute(['ticketid' => $ticketid], $identity);
        $this->assertSame('Readonly MCP ticket', $item['subject']);

        $this->expectException(\local_mcp\exception\api_exception::class);
        (new write_tool('create_ticket'))->preview([
            'categoryid' => $categoryid,
            'subject' => 'Must not create',
            'description' => 'Read-only roles cannot create tickets',
        ], $identity);
    }
}
