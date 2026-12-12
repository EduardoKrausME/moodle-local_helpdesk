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
 * Team management regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_system;
use local_helpdesk\local\department_service;
use local_helpdesk\local\team_service;
use local_helpdesk\model\category;

/**
 * Verify team lifecycle and integrity.
 *
 * @covers \local_helpdesk\local\team_service
 * @covers \local_helpdesk\local\department_service
 * @covers \local_helpdesk\model\category
 * @covers \local_helpdesk\form\team_candidate_selector
 * @covers \local_helpdesk\privacy\provider
 */
final class team_test extends advanced_testcase {
    /**
     * Create a department and a category linked to it.
     *
     * @param string $name Fixture name.
     * @return array
     */
    private function fixture(string $name): array {
        $departments = new department_service();
        $departmentid = $departments->save(0, $name, "", 0);
        $category = new category(["name" => $name, "description" => "", "createdat" => time()]);
        $category->save();
        $departments->associate($category->get_id(), $departmentid, 0, 0);
        return [$departmentid, $category->get_id()];
    }

    /**
     * Membership and category links persist through deactivation and do not change legacy grants.
     */
    public function test_team_lifecycle(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid, $categoryid] = $this->fixture("Support");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Level one", "", 2);
        $second = $service->save(0, $departmentid, "Level two", "", 1);
        $user = $this->getDataGenerator()->create_user();
        $grants = $DB->count_records("role_assignments");
        $legacy = $DB->count_records("local_helpdesk_category_user");
        $service->add_members($id, [$user->id]);
        $service->add_members($second, [$user->id]);
        $service->add_members($id, [$user->id]);
        $service->set_category($id, $categoryid, true);
        $service->set_category($second, $categoryid, true);
        $service->set_category($id, $categoryid, true);
        $this->assertEquals(2, $DB->count_records("local_helpdesk_team_user"));
        $this->assertEquals(2, $DB->count_records("local_helpdesk_team_cat"));
        $service->set_active($id, false, $service->fingerprint($service->get($id)));
        $this->assertEquals(0, $service->get($id)->active);
        $this->assertEquals(1, $DB->count_records("local_helpdesk_team_user", ["teamid" => $id]));
        $this->assertEquals(1, $DB->count_records("local_helpdesk_team_cat", ["teamid" => $id]));
        $service->set_active($id, true, $service->fingerprint($service->get($id)));
        $service->remove_member($id, $user->id);
        $service->add_members($id, [$user->id]);
        $this->assertEquals(2, $DB->count_records("local_helpdesk_team_user"));
        $this->assertEquals($grants, $DB->count_records("role_assignments"));
        $this->assertEquals($legacy, $DB->count_records("local_helpdesk_category_user"));
        $this->assertEquals([$second, $id], array_keys($service->listing("LEVEL", $departmentid, 0)["records"]));
    }

    /**
     * A category cannot belong to teams from another department.
     */
    public function test_cross_department_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid] = $this->fixture("Support");
        [, $categoryid] = $this->fixture("Finance");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("teamcategorydepartment", "local_helpdesk"));
        $service->set_category($id, $categoryid, true);
    }

    /**
     * Moving an associated category is rejected until explicit unlinking.
     */
    public function test_department_move_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid, $categoryid] = $this->fixture("Support");
        [$other] = $this->fixture("Finance");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $service->set_category($id, $categoryid, true);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("teamcategorylinked", "local_helpdesk"));
        (new department_service())->associate($categoryid, $other, $departmentid, 0);
    }

    /**
     * Linked categories cannot be deleted.
     */
    public function test_linked_category_delete_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid, $categoryid] = $this->fixture("Support");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $service->set_category($id, $categoryid, true);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("teamcategorylinked", "local_helpdesk"));
        category::get_by_id($categoryid)->delete();
    }

    /**
     * Suspended users cannot be added.
     */
    public function test_suspended_user_rejected(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid] = $this->fixture("Support");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $user = $this->getDataGenerator()->create_user(["suspended" => 1]);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("teaminvaliduser", "local_helpdesk"));
        $service->add_members($id, [$user->id]);
    }

    /**
     * Deactivation of the parent blocks new links without changing the team record.
     */
    public function test_inactive_department_blocks_membership(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid] = $this->fixture("Support");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $departments = new department_service();
        $departments->set_active($departmentid, false, $departments->fingerprint($departments->get($departmentid)));
        $user = $this->getDataGenerator()->create_user();
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string("teaminactiveerror", "local_helpdesk"));
        $service->add_members($id, [$user->id]);
    }

    /**
     * Team administrators do not receive global ticket management.
     */
    public function test_independent_capability(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid] = $this->fixture("Support");
        $context = context_system::instance();
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:teammanage", CAP_ALLOW, $role, $context->id);
        role_assign($role, $user->id, $context->id);
        $this->setUser($user);
        $this->assertGreaterThan(0, (new team_service())->save(0, $departmentid, "Team", "", 0));
        $this->assertFalse(access::can_view_all($context));
    }

    /**
     * Native candidate selector excludes active members and suspended users.
     */
    public function test_native_selector(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid] = $this->fixture("Support");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $eligible = $this->getDataGenerator()->create_user(["firstname" => "UniqueTeamCandidate"]);
        $member = $this->getDataGenerator()->create_user(["firstname" => "UniqueTeamCandidate"]);
        $this->getDataGenerator()->create_user(["firstname" => "UniqueTeamCandidate", "suspended" => 1]);
        $service->add_members($id, [$member->id]);
        $selector = new \local_helpdesk\form\team_candidate_selector("candidates", [
            "teamid" => $id, "accesscontext" => context_system::instance(), "multiselect" => true,
        ]);
        $groups = $selector->find_users("UniqueTeamCandidate");
        $this->assertNotEmpty($groups);
        $this->assertEquals([$eligible->id], array_keys(reset($groups)));
    }

    /**
     * Approved deletion of team membership data does not delete teams or other users' memberships.
     */
    public function test_membership_privacy_deletion(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        [$departmentid] = $this->fixture("Support");
        $service = new team_service();
        $id = $service->save(0, $departmentid, "Team", "", 0);
        $user = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        $service->add_members($id, [$user->id, $other->id]);
        $system = context_system::instance();
        $this->assertTrue($DB->record_exists("local_helpdesk_team_user", ["teamid" => $id, "userid" => $user->id]));
        $contexts = \local_helpdesk\privacy\provider::get_contexts_for_userid($user->id);
        // DML may return context identifiers as numeric strings on supported database drivers.
        $this->assertContains((int)$system->id, array_map("intval", $contexts->get_contextids()));
        $nonmember = $this->getDataGenerator()->create_user();
        $unrelated = \local_helpdesk\privacy\provider::get_contexts_for_userid($nonmember->id);
        $this->assertNotContains((int)$system->id, array_map("intval", $unrelated->get_contextids()));
        $approved = new \core_privacy\local\request\approved_contextlist($user, "local_helpdesk", [$system->id]);
        \local_helpdesk\privacy\provider::delete_data_for_user($approved);
        $this->assertFalse($DB->record_exists("local_helpdesk_team_user", ["userid" => $user->id]));
        $this->assertTrue($DB->record_exists("local_helpdesk_team_user", ["userid" => $other->id]));
        $this->assertEquals($id, $service->get($id)->id);
    }

    /**
     * Legacy ticket managers cannot administer teams by default.
     */
    public function test_agent_denied(): void {
        $this->resetAfterTest();
        $context = context_system::instance();
        $user = $this->getDataGenerator()->create_user();
        $role = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $role, $context->id);
        role_assign($role, $user->id, $context->id);
        $this->setUser($user);
        $this->expectException(\required_capability_exception::class);
        (new team_service())->listing("", 0, 0);
    }
}
