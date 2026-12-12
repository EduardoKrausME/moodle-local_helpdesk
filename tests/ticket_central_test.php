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
 * Ticket central regression tests.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use context_course;
use context_system;
use local_helpdesk\local\profile_fields;
use local_helpdesk\local\saved_views;
use local_helpdesk\local\ticket_filters;
use local_helpdesk\local\ticket_list_acl;
use local_helpdesk\local\ticket_query;
use local_helpdesk\model\ticket;

/**
 * Verify isolation, combined filters and deterministic server-side pagination.
 *
 * @covers \local_helpdesk\local\ticket_list_acl
 * @covers \local_helpdesk\local\ticket_list_query
 * @covers \local_helpdesk\local\ticket_filters
 * @covers \local_helpdesk\local\ticket_query
 * @covers \local_helpdesk\local\profile_fields
 * @covers \local_helpdesk\local\saved_views
 */
final class ticket_central_test extends advanced_testcase {
    /** @var int Public identifier sequence. */
    private int $sequence = 202612120000;

    /**
     * Create a department, category and team.
     *
     * @param string $name Name.
     * @return array
     */
    private function organisation(string $name): array {
        global $DB;
        $department = $DB->insert_record("local_helpdesk_department", (object)[
            "name" => $name, "active" => 1, "sortorder" => 0, "timecreated" => time(), "timemodified" => time(),
        ]);
        $category = $DB->insert_record("local_helpdesk_category", (object)[
            "name" => $name, "departmentid" => $department, "createdat" => time(),
        ]);
        $team = $DB->insert_record("local_helpdesk_team", (object)[
            "name" => $name, "departmentid" => $department, "active" => 1, "sortorder" => 0,
            "timecreated" => time(), "timemodified" => time(),
        ]);
        $DB->insert_record("local_helpdesk_team_cat", (object)[
            "teamid" => $team, "categoryid" => $category, "timecreated" => time(),
        ]);
        return [(int)$department, (int)$category, (int)$team];
    }

    /**
     * Insert a ticket with controlled timestamps and attributes.
     *
     * @param int $owner Owner.
     * @param int $category Category.
     * @param array $extra Additional fields.
     * @return int
     */
    private function fixture(int $owner, int $category, array $extra = []): int {
        global $DB;
        return (int)$DB->insert_record("local_helpdesk_ticket", (object)($extra + [
            "userid" => $owner, "categoryid" => $category, "idkey" => ++$this->sequence,
            "courseid" => null, "subject" => "Central example", "description" => "Test description",
            "status" => "open", "priority" => "medium", "createdat" => 1797000000, "updatedat" => 1797000000,
        ]));
    }

    /**
     * Verify ACL before tab counts, facets and pagination, including native course prohibitions.
     */
    public function test_scoped_counts_facets_and_pagination(): void {
        global $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        $agent = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        $hidden = $this->getDataGenerator()->create_user();
        $course = $this->getDataGenerator()->create_course();
        [$department, $category, $team] = $this->organisation("Support");
        [$otherdepartment, $othercategory] = $this->organisation("Finance");
        (new \local_helpdesk\local\team_service())->add_members($team, [$agent->id]);
        (new \local_helpdesk\local\staff_service())->change($agent->id, "enable");
        $role = $this->getDataGenerator()->create_role();
        $coursecontext = context_course::instance($course->id);
        assign_capability("local/helpdesk:ticketassist", CAP_PROHIBIT, $role, $coursecontext->id);
        role_assign($role, $agent->id, $coursecontext->id);
        $ids = [];
        for ($i = 0; $i < 31; $i++) {
            $extra = $i < 5 ? ["assigneduserid" => $agent->id, "teamid" => $team, "departmentid" => $department] : [];
            $ids[] = $this->fixture($owner->id, $category, $extra);
        }
        $this->fixture($hidden->id, $othercategory);
        $denied = $this->fixture($hidden->id, $category, ["courseid" => $course->id]);
        $this->setUser($agent);
        $query = ticket_query::central($agent->id, true, new profile_fields());
        $facets = $query->facets();
        $this->assertSame([$category], $facets["find_category"]);
        $this->assertSame([$department], $facets["departmentid"]);
        $this->assertNotContains($otherdepartment, $facets["departmentid"]);
        $this->assertNotContains((int)$hidden->id, $facets["find_user"]);
        $this->assertNotContains((int)$course->id, $facets["courseid"]);
        $filters = ticket_filters::normalise(["find_status" => "all", "sort" => "oldest"], true);
        $first = $query->page($filters, 0, []);
        $second = $query->page($filters, 1, []);
        $this->assertSame(["all" => 31, "mine" => 5, "unassigned" => 26, "departments" => 31], $first["counts"]);
        $this->assertEquals(array_slice($ids, 0, 25), array_keys($first["records"]));
        $this->assertEquals(array_slice($ids, 25), array_keys($second["records"]));
        $this->assertNotContains($denied, array_keys($first["records"]));
        $this->assertCount(25, $first["managed"]);
        $this->assertEquals(31, ticket_query::statistics(context_system::instance(), $agent->id)["total"]);
        $filters["tab"] = "mine";
        $filters["teamid"] = $team;
        $filters["departmentid"] = $department;
        $this->assertSame(5, $query->page($filters, 0, [])["total"]);
        // The compiled predicate must agree with the existing per-ticket policy for every fixture.
        $acl = new ticket_list_acl($agent->id);
        [$sql, $params] = $acl->condition("verify");
        $allowed = array_map("intval", $DB->get_fieldset_sql("SELECT t.id FROM {local_helpdesk_ticket} t WHERE {$sql}", $params));
        foreach ($DB->get_records("local_helpdesk_ticket") as $record) {
            $this->assertSame(access::can_view_ticket(new ticket($record), context_system::instance()),
                in_array((int)$record->id, $allowed, true));
        }
    }

    /**
     * Read-only grants do not turn visible rows into operational selections.
     */
    public function test_readonly_and_requester_rows(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $viewer = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();
        [, $category] = $this->organisation("Support");
        $mine = $this->fixture($viewer->id, $category);
        $this->fixture($other->id, $category);
        $this->setUser($viewer);
        $filters = ticket_filters::normalise(["find_status" => "all", "tab" => "mine"], false);
        $this->assertSame("all", $filters["tab"]);
        $result = ticket_query::central($viewer->id, false, new profile_fields())->page($filters, 0, []);
        $this->assertEquals([$mine], array_keys($result["records"]));
        $role = $this->getDataGenerator()->create_role();
        $context = context_system::instance();
        assign_capability("local/helpdesk:viewall", CAP_ALLOW, $role, $context->id);
        role_assign($role, $viewer->id, $context->id);
        $result = ticket_query::central($viewer->id, false, new profile_fields())->page($filters, 0, []);
        $this->assertSame(2, $result["total"]);
        $this->assertEmpty($result["managed"]);
    }

    /**
     * Native profile values in the batch are identical to the existing field API.
     */
    public function test_profile_filters_and_public_number(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/user/profile/lib.php");
        $generator = $this->getDataGenerator();
        $field = $generator->create_custom_profile_field([
            "datatype" => "menu", "shortname" => "centralgroup", "name" => "Central group", "param1" => "IT\nSales",
        ]);
        set_config("profilefields", (string)$field->id, "local_helpdesk");
        $first = $generator->create_user(["profile_field_centralgroup" => "IT"]);
        $second = $generator->create_user(["profile_field_centralgroup" => "Sales"]);
        [$department, $category] = $this->organisation("Support");
        $id = $this->fixture($first->id, $category, ["status" => "pending", "priority" => "high"]);
        $this->fixture($second->id, $category, ["status" => "pending", "priority" => "high"]);
        $this->fixture($first->id, $category, ["status" => "open", "priority" => "low"]);
        $profiles = new profile_fields();
        $expected = $profiles->for_user($first->id);
        $batch = new profile_fields();
        $query = ticket_query::central((int)get_admin()->id, true, $batch);
        $visible = $query->profile_facets();
        $this->assertSame($expected, $visible[$first->id]);
        $filters = ticket_filters::normalise(["find_status" => "pending", "find_priority" => "high",
            "departmentid" => $department, "profile_filter" => [$field->id => $expected[$field->id]["filterkey"]]], true);
        $result = $query->page($filters, 0, $visible);
        $this->assertEquals([$id], array_keys($result["records"]));
        $filters["search"] = "#" . $DB->get_field("local_helpdesk_ticket", "idkey", ["id" => $id]);
        $this->assertSame(1, $query->page($filters, 0, $visible)["total"]);
        $filters["search"] = "unrelated";
        $this->assertSame(0, $query->page($filters, 0, $visible)["total"]);
    }

    /**
     * A hidden native profile value must not contribute to facets or filter matches.
     */
    public function test_private_profile_not_in_facets(): void {
        global $CFG;
        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/user/profile/lib.php");
        $generator = $this->getDataGenerator();
        $field = $generator->create_custom_profile_field([
            "datatype" => "menu", "shortname" => "privatecentral", "name" => "Private",
            "param1" => "Secret\nOther", "visible" => PROFILE_VISIBLE_PRIVATE,
        ]);
        set_config("profilefields", (string)$field->id, "local_helpdesk");
        $owner = $generator->create_user(["profile_field_privatecentral" => "Secret"]);
        $agent = $generator->create_user();
        [, $category, $team] = $this->organisation("Support");
        $this->fixture($owner->id, $category);
        (new \local_helpdesk\local\team_service())->add_members($team, [$agent->id]);
        (new \local_helpdesk\local\staff_service())->change($agent->id, "enable");
        $this->setUser($agent);
        $profile = new profile_fields();
        $query = ticket_query::central($agent->id, true, $profile);
        $visible = $query->profile_facets();
        $this->assertEmpty($visible[$owner->id]);
        $filters = ticket_filters::normalise(["profile_filter" => [$field->id => hash("sha256", "Secret")]], true);
        $this->assertSame(0, $query->page($filters, 0, $visible)["total"]);
        $this->assertEmpty($profile->filters($visible, []));
    }

    /**
     * Mixed read-only and management scopes must not expose operational facets of read-only tickets.
     */
    public function test_mixed_scope_operational_facets(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $agent = $this->getDataGenerator()->create_user();
        $owner = $this->getDataGenerator()->create_user();
        [$department, $category, $team] = $this->organisation("Support");
        [$otherdepartment, $othercategory] = $this->organisation("Finance");
        $course = $this->getDataGenerator()->create_course();
        (new \local_helpdesk\local\team_service())->add_members($team, [$agent->id]);
        (new \local_helpdesk\local\staff_service())->change($agent->id, "enable");
        $context = context_course::instance($course->id);
        $role = $this->getDataGenerator()->create_role();
        assign_capability("local/helpdesk:viewall", CAP_ALLOW, $role, $context->id);
        role_assign($role, $agent->id, $context->id);
        $this->fixture($owner->id, $category);
        $this->fixture($owner->id, $othercategory, ["courseid" => $course->id]);
        $this->setUser($agent);
        $query = ticket_query::central($agent->id, true, new profile_fields());
        $result = $query->page(ticket_filters::normalise([], true), 0, []);
        $this->assertSame(2, $result["total"]);
        $this->assertSame(1, $result["counts"]["unassigned"]);
        $this->assertCount(1, $result["managed"]);
        $this->assertSame([$department], $query->facets()["departmentid"]);
        $filters = ticket_filters::normalise(["departmentid" => $otherdepartment], true);
        $this->assertSame(0, $query->page($filters, 0, [])["total"]);
    }

    /**
     * Creation and update date filters are inclusive of the selected local calendar day.
     */
    public function test_date_filters_and_order(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        $owner = $this->getDataGenerator()->create_user();
        [, $category] = $this->organisation("Support");
        $day = new \DateTimeImmutable("2026-12-12 00:00:00", \core_date::get_user_timezone_object());
        $start = $day->getTimestamp();
        $end = $day->modify("+1 day")->getTimestamp();
        $first = $this->fixture($owner->id, $category, ["createdat" => $start, "updatedat" => $end - 1]);
        $second = $this->fixture($owner->id, $category, ["createdat" => $end - 1, "updatedat" => $start]);
        $this->fixture($owner->id, $category, ["createdat" => $end, "updatedat" => $end]);
        $query = ticket_query::central((int)get_admin()->id, true, new profile_fields());
        $filters = ticket_filters::normalise(["createdfrom" => $start, "createdto" => $start, "updatedto" => $start,
            "sort" => "newest"], true);
        $result = $query->page($filters, 0, []);
        $this->assertSame(2, $result["total"]);
        $this->assertEquals([$second, $first], array_keys($result["records"]));
        $filters["sort"] = "updated";
        $this->assertEquals([$first, $second], array_keys($query->page($filters, 0, [])["records"]));
    }

    /**
     * Saved filters cannot be loaded or deleted by another authenticated user.
     */
    public function test_saved_view_ownership(): void {
        global $DB;
        $this->resetAfterTest();
        $first = $this->getDataGenerator()->create_user();
        $second = $this->getDataGenerator()->create_user();
        $this->setUser($first);
        $id = saved_views::save("My pending tickets", ["tab" => "mine", "find_status" => "pending", "pagesize" => 50]);
        $this->assertCount(1, saved_views::listing());
        $this->assertSame("pending", saved_views::load($id)["find_status"]);
        $this->setUser($second);
        $this->assertEmpty(saved_views::listing());
        saved_views::delete($id);
        $this->assertTrue($DB->record_exists("local_helpdesk_saved_view", ["id" => $id, "userid" => $first->id]));
        $this->expectException(\dml_missing_record_exception::class);
        saved_views::load($id);
    }
}
