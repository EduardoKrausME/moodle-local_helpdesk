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
 * Tests for department administration.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\department_service;
use local_helpdesk\model\category;
use local_helpdesk\model\ticket;

/**
 * Department lifecycle and authorisation tests.
 *
 * @covers \local_helpdesk\local\department_service
 */
final class department_test extends advanced_testcase {
    /**
     * Departments can be created, edited, ordered and deactivated without losing associations.
     */
    public function test_lifecycle_and_association(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $service = new department_service();
        $id = $service->save(0, "Support", "Description", 2);
        $other = $service->save(0, "Academic", "", 1);
        $cat = new category(["name" => "Existing category", "description" => "", "createdat" => time()]);
        $cat->save();
        $user = $this->getDataGenerator()->create_user();
        $item = new ticket([
            "userid" => $user->id, "categoryid" => $cat->get_id(), "subject" => "Existing ticket",
            "description" => "Original text", "status" => ticket::STATUS_OPEN, "priority" => ticket::PRIORITY_MEDIUM,
            "createdat" => time(), "updatedat" => time(),
        ]);
        $item->save();
        $ticketbefore = $DB->get_record("local_helpdesk_ticket", ["id" => $item->get_id()], "*", MUST_EXIST);
        $this->assertNull($DB->get_field("local_helpdesk_category", "departmentid", ["id" => $cat->get_id()]));
        $sink = $this->redirectEvents();
        $service->associate($cat->get_id(), $id, 0, 1);
        $service->save($id, "Technical support", "Updated", 3, $service->fingerprint($service->get($id)));
        $service->set_active($id, false, $service->fingerprint($service->get($id)));
        $this->assertEquals(0, $service->get($id)->active);
        $this->assertEquals($id, $DB->get_field("local_helpdesk_category", "departmentid", ["id" => $cat->get_id()]));
        $this->assertEquals($ticketbefore, $DB->get_record("local_helpdesk_ticket", ["id" => $item->get_id()]));
        $this->assertEquals($id, $service->association($cat->get_id())["category"]->departmentid);
        $service->set_active($id, true, $service->fingerprint($service->get($id)));
        $service->associate($cat->get_id(), 0, $id, 1);
        $this->assertNull($DB->get_field("local_helpdesk_category", "departmentid", ["id" => $cat->get_id()]));
        $this->assertEquals([$other, $id], array_keys($service->listing("", 0)["records"]));
        $this->assertEquals([$id], array_keys($service->listing("TECHNICAL", 0)["records"]));
        $this->assertContains(\local_helpdesk\event\category_department_changed::class,
            array_map("get_class", $sink->get_events()));
        $sink->close();
    }

    /**
     * Names are unique regardless of case.
     */
    public function test_duplicate_name(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $service = new department_service();
        $service->save(0, "Finance", "", 0);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("departmentduplicate", "local_helpdesk"));
        $service->save(0, " finance ", "", 0);
    }

    /**
     * Inactive departments cannot receive new categories.
     */
    public function test_inactive_association_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $service = new department_service();
        $id = $service->save(0, "Support", "", 0);
        $service->set_active($id, false, $service->fingerprint($service->get($id)));
        $cat = new category(["name" => "Category", "description" => "", "createdat" => time()]);
        $cat->save();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("departmentinactiveerror", "local_helpdesk"));
        $service->associate($cat->get_id(), $id, 0, 0);
    }

    /**
     * Stale forms must not overwrite current department information.
     */
    public function test_stale_edit_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $service = new department_service();
        $id = $service->save(0, "Support", "", 0);
        $fingerprint = $service->fingerprint($service->get($id));
        $service->save($id, "Support two", "", 1, $fingerprint);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("departmentstale", "local_helpdesk"));
        $service->save($id, "Stale name", "", 2, $fingerprint);
    }

    /**
     * Changed association impact requires a new confirmation.
     */
    public function test_stale_association_is_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $service = new department_service();
        $id = $service->save(0, "Support", "", 0);
        $cat = new category(["name" => "Category", "description" => "", "createdat" => time()]);
        $cat->save();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("departmentstale", "local_helpdesk"));
        $service->associate($cat->get_id(), $id, 0, 1);
    }

    /**
     * Department capability is independent of access to other users' tickets.
     */
    public function test_department_permission_does_not_grant_ticket_access(): void {
        $this->resetAfterTest();
        $context = context_system::instance();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:departmentmanage", CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $user->id, $context->id);
        $this->setUser($user);
        $service = new department_service();
        $this->assertGreaterThan(0, $service->save(0, "Support", "", 0));
        $this->assertFalse(access::can_view_all($context));
        $this->assertFalse(has_capability("local/helpdesk:ticketmanage", $context));
    }

    /**
     * Existing support capability alone cannot manage departments.
     */
    public function test_agent_cannot_manage_departments(): void {
        $this->resetAfterTest();
        $context = context_system::instance();
        $user = $this->getDataGenerator()->create_user();
        $roleid = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $roleid, $context->id);
        role_assign($roleid, $user->id, $context->id);
        $this->setUser($user);
        $this->expectException(\required_capability_exception::class);
        (new department_service())->save(0, "Forbidden", "", 0);
    }

    /**
     * Ordinary users cannot access department administration.
     */
    public function test_student_cannot_list_departments(): void {
        $this->resetAfterTest();
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\required_capability_exception::class);
        (new department_service())->listing("", 0);
    }
}
