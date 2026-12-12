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
 * Scoped staff and ticket authorisation regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\department_service;
use local_helpdesk\local\legacy_category_service;
use local_helpdesk\local\staff_roles;
use local_helpdesk\local\staff_service;
use local_helpdesk\local\team_service;
use local_helpdesk\local\ticket_query;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Verify scoped access, explicit migration and isolated staff operations.
 *
 * @covers \local_helpdesk\access
 * @covers \local_helpdesk\local\staff_scope
 * @covers \local_helpdesk\local\staff_service
 * @covers \local_helpdesk\local\staff_roles
 * @covers \local_helpdesk\local\legacy_category_service
 * @covers \local_helpdesk\local\ticket_query
 * @covers \local_helpdesk\external\ticket
 * @covers \local_helpdesk\external\ai
 * @covers \local_helpdesk\util\reports
 * @covers \local_helpdesk\local\requester_profile
 */
final class staff_access_test extends advanced_testcase {
    /**
     * Create a department, category, team and ticket.
     *
     * @param string $name Fixture name.
     * @param int $owner Requester.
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
        $ticket = new ticket([
            "userid" => $owner, "categoryid" => $category->get_id(), "subject" => "{$name} ticket",
            "description" => "Private text", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $ticket->save();
        return [$departmentid, $category->get_id(), $teamid, $ticket];
    }

    /**
     * Ticket authority alone cannot expose unrelated courses or hidden profile details.
     */
    public function test_requester_academic_and_profile_visibility(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user(["phone1" => "123456789", "maildisplay" => 0]);
        $agent = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        $this->getDataGenerator()->enrol_user($owner->id, $course->id);
        [, , $team, $ticket] = $this->fixture("Support", $owner->id);
        (new team_service())->add_members($team, [$agent->id]);
        (new staff_service())->change($agent->id, "enable");
        $this->setUser($agent);
        $this->assertTrue(access::can_manage_ticket($ticket, context_system::instance()));
        $this->assertEmpty(\local_helpdesk\local\requester_profile::courses($ticket));
        $this->assertArrayNotHasKey("phone1", \local_helpdesk\local\requester_profile::details($ticket));
        $this->setUser($owner);
        $this->assertNotEmpty(\local_helpdesk\local\requester_profile::courses($ticket));
        $this->assertEquals("123456789", \local_helpdesk\local\requester_profile::details($ticket)["phone1"]);
        $this->setAdminUser();
        $this->assertNotEmpty(\local_helpdesk\local\requester_profile::courses($ticket));
    }

    /**
     * Team membership alone does not grant access; explicit activation is scoped and revocable.
     */
    public function test_team_scope_and_revocation(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [$department, , $team, $mine] = $this->fixture("Technical", $owner->id);
        [, , , $other] = $this->fixture("Finance", $owner->id);
        $teams = new team_service();
        $teams->add_members($team, [$user->id]);
        $context = context_system::instance();
        $this->assertFalse(access::can_view_ticket($mine, $context, $user->id));
        $staff = new staff_service();
        $staff->change($user->id, "enable");
        $staff->change($user->id, "supervise", $team);
        $this->assertTrue(access::can_manage_ticket($mine, $context, $user->id));
        $this->assertFalse(access::can_view_ticket($other, $context, $user->id));
        $this->assertFalse(access::can_manage_all($context, $user->id));
        $this->assertFalse(access::can_view_all($context, $user->id));
        $this->assertEquals(1, ticket_query::statistics($context, $user->id)["total"]);
        $departments = new department_service();
        $departments->set_active($department, false, $departments->fingerprint($departments->get($department)));
        $this->assertFalse(access::can_manage_ticket($mine, $context, $user->id));
        $departments->set_active($department, true, $departments->fingerprint($departments->get($department)));
        $this->assertTrue(access::can_manage_ticket($mine, $context, $user->id));
        $staff->change($user->id, "disable");
        $this->assertFalse(access::can_view_ticket($mine, $context, $user->id));
    }

    /**
     * Department manager scope is limited to that active department.
     */
    public function test_department_manager_scope(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $manager = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [$department, , , $mine] = $this->fixture("Academic", $owner->id);
        [, , , $other] = $this->fixture("Finance", $owner->id);
        $staff = new staff_service();
        $staff->change($manager->id, "manage", $department);
        $staff->change($manager->id, "enable");
        $context = context_system::instance();
        $this->assertTrue(access::can_manage_ticket($mine, $context, $manager->id));
        $this->assertFalse(access::can_manage_ticket($other, $context, $manager->id));
        $staff->change($manager->id, "unmanage", $department);
        $this->assertFalse(access::can_manage_ticket($mine, $context, $manager->id));
    }

    /**
     * New category membership never grants global management.
     */
    public function test_category_membership_is_not_global_role(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [, $category, , $mine] = $this->fixture("Support", $owner->id);
        $context = context_system::instance();
        legacy_category_service::change($category, [$user->id], true);
        $this->assertFalse(access::can_manage_all($context, $user->id));
        $this->assertFalse(access::can_view_ticket($mine, $context, $user->id));
        (new staff_service())->change($user->id, "enable");
        $this->assertTrue(access::can_manage_ticket($mine, $context, $user->id));
        legacy_category_service::change($category, [$user->id], false);
        $this->assertFalse(access::can_manage_ticket($mine, $context, $user->id));
    }

    /**
     * Explicit migration preserves independently granted roles and legacy category records.
     */
    public function test_explicit_legacy_migration_preserves_other_roles(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [, $category, , $mine] = $this->fixture("Support", $owner->id);
        [, , , $other] = $this->fixture("Finance", $owner->id);
        $context = context_system::instance();
        $legacy = create_role("Legacy Helpdesk", "helpdesk", "");
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $legacy, $context->id);
        role_assign($legacy, $user->id, $context->id);
        $independent = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:view", CAP_ALLOW, $independent, $context->id);
        role_assign($independent, $user->id, $context->id);
        legacy_category_service::change($category, [$user->id], true);
        $preview = staff_roles::preview($user->id);
        $this->assertTrue($preview["safe"]);
        $this->assertTrue(access::can_manage_ticket($other, $context, $user->id));
        (new staff_service())->change($user->id, "migrate", 0, $preview["fingerprint"]);
        $this->assertTrue(access::can_manage_ticket($mine, $context, $user->id));
        $this->assertFalse(access::can_view_ticket($other, $context, $user->id));
        $this->assertTrue($DB->record_exists("role_assignments", ["roleid" => $independent, "userid" => $user->id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_category_user", ["categoryid" => $category, "userid" => $user->id]));
    }

    /**
     * AJAX cannot write an unrelated ticket or move an authorised ticket outside its scope.
     */
    public function test_ajax_cross_scope_is_denied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [, , $team, $mine] = $this->fixture("Technical", $owner->id);
        [, $othercategory, , $other] = $this->fixture("Finance", $owner->id);
        (new team_service())->add_members($team, [$user->id]);
        (new staff_service())->change($user->id, "enable");
        $this->setUser($user);
        \local_helpdesk\external\ticket::column($mine->get_id(), "priority", ticket::PRIORITY_HIGH);
        $this->assertEquals(ticket::PRIORITY_HIGH, ticket::get_by_id($mine->get_id())->get_priority());
        try {
            \local_helpdesk\external\ticket::column($other->get_id(), "priority", ticket::PRIORITY_HIGH);
            $this->fail("Cross-scope ticket update was accepted.");
        } catch (\required_capability_exception $exception) {
            $this->assertEquals(ticket::PRIORITY_MEDIUM, ticket::get_by_id($other->get_id())->get_priority());
        }
        $this->expectException(\required_capability_exception::class);
        \local_helpdesk\external\ticket::column($mine->get_id(), "category", (string)$othercategory);
    }

    /**
     * A suspended user loses effective scoped access without destructive relationship changes.
     */
    public function test_suspended_staff_denied(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [, , $team, $mine] = $this->fixture("Technical", $owner->id);
        (new team_service())->add_members($team, [$user->id]);
        (new staff_service())->change($user->id, "enable");
        $DB->set_field("user", "suspended", 1, ["id" => $user->id]);
        $this->assertFalse(access::can_view_ticket($mine, context_system::instance(), $user->id));
        $this->assertTrue($DB->record_exists("local_helpdesk_team_user", ["teamid" => $team, "userid" => $user->id]));
    }

    /**
     * A scoped user cannot send an unrelated conversation to AI Bridge.
     */
    public function test_ai_cross_scope_denied(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [, , $team] = $this->fixture("Technical", $owner->id);
        [, , , $other] = $this->fixture("Finance", $owner->id);
        (new team_service())->add_members($team, [$user->id]);
        (new staff_service())->change($user->id, "enable");
        $this->setUser($user);
        $this->expectException(\required_capability_exception::class);
        \local_helpdesk\external\ai::tickets($other->get_id(), "Draft a reply");
    }

    /**
     * Deny file access for an unrelated ticket and its response.
     */
    public function test_cross_scope_file_denied(): void {
        global $CFG, $DB;
        require_once("{$CFG->dirroot}/local/helpdesk/lib.php");
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [, , $team] = $this->fixture("Technical", $owner->id);
        [, , , $other] = $this->fixture("Finance", $owner->id);
        (new team_service())->add_members($team, [$user->id]);
        (new staff_service())->change($user->id, "enable");
        $responseid = $DB->insert_record("local_helpdesk_response", (object)[
            "ticketid" => $other->get_id(), "userid" => $owner->id,
            "type" => "message", "message" => "Private reply", "createdat" => time(),
        ]);
        $context = context_system::instance();
        $fs = get_file_storage();
        foreach (["ticket" => $other->get_id(), "response" => $responseid] as $area => $itemid) {
            $fs->create_file_from_string([
                "contextid" => $context->id, "component" => "local_helpdesk",
                "filearea" => $area, "itemid" => $itemid, "filepath" => "/", "filename" => "private.txt",
            ], "private");
        }
        $this->setUser($user);
        $this->assertFalse(local_helpdesk_pluginfile(null, null, $context, "ticket", [$other->get_id(), "private.txt"], true));
        $this->assertFalse(local_helpdesk_pluginfile(null, null, $context, "response", [$responseid, "private.txt"], true));
    }

    /**
     * Scoped staff cannot access the institution-wide BI reporting capability by default.
     */
    public function test_scoped_staff_does_not_gain_global_reports(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $user = $this->getDataGenerator()->create_user();
        (new staff_service())->change($user->id, "enable");
        $context = context_system::instance();
        $this->assertFalse(has_capability("local/helpdesk:reportall", $context, $user->id));
        $this->assertTrue(access::has_scoped_access($context, $user->id));
    }

    /**
     * Validate actual BI page protection when the optional integration supports it.
     */
    public function test_bi_page_permission(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        if (!\local_helpdesk\util\reports::has_page_access()) {
            $this->markTestSkipped("Optional BI page permission API is unavailable.");
        }
        \local_helpdesk\util\reports::install();
        $category = $DB->get_record("local_kopere_bi_cat", ["refkey" => "local_helpdesk"]);
        if (!$category) {
            $this->markTestSkipped("No compatible bundled report for this database.");
        }
        $pages = $DB->get_records("local_kopere_bi_page", ["cat_id" => $category->id]);
        if (!$pages) {
            $this->markTestSkipped("No compatible bundled report page.");
        }
        $user = $this->getDataGenerator()->create_user();
        $context = context_system::instance();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability("local/kopere_bi:view", CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $user->id, $context->id);
        (new staff_service())->change($user->id, "enable");
        $this->setUser($user);
        foreach ($pages as $page) {
            $this->assertEquals("local/helpdesk:reportall", $page->capability);
            $this->assertFalse(\local_kopere_bi\page_access::can_view($page, $context));
        }
    }

    /**
     * Ordinary users cannot administer staff.
     */
    public function test_requester_cannot_grant_staff_role(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);
        $this->expectException(\required_capability_exception::class);
        (new staff_service())->change($user->id, "enable");
    }
}
