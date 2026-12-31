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
 * Tests for native Moodle profile fields in Helpdesk.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use advanced_testcase;
use local_helpdesk\local\profile_fields;
use local_helpdesk\model\ticket;

/**
 * Profile field visibility and filtering tests.
 *
 * @covers \local_helpdesk\local\profile_fields
 */
final class profile_fields_test extends advanced_testcase {
    /**
     * Load the plugin's settings in an isolated administrative tree.
     *
     * @return \admin_settingpage
     */
    private function get_settings_page(): \admin_settingpage {
        global $CFG;

        require_once($CFG->libdir . "/adminlib.php");
        $ADMIN = new \admin_root(true);
        $ADMIN->add("root", new \admin_category("localplugins", "Local plugins"));
        $hassiteconfig = true;
        require($CFG->dirroot . "/local/helpdesk/settings.php");

        return $ADMIN->locate("local_helpdesk");
    }

    /**
     * Missing profile fields must not leave an empty section pending after installation or upgrade.
     */
    public function test_settings_without_profile_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();

        $this->assertSame([], profile_fields::choices());
        set_config("menu", "course", "local_helpdesk");
        set_config("satisfactionenabled", 0, "local_helpdesk");
        set_config("satisfactiondays", 30, "local_helpdesk");
        set_config("satisfactioninvite", 0, "local_helpdesk");
        unset_config("profilefields", "local_helpdesk");

        $page = $this->get_settings_page();
        $this->assertArrayNotHasKey("local_helpdeskprofilefields", (array)$page->settings);
        $this->assertSame([], admin_output_new_settings_by_page($page));
        $this->assertFalse(get_config("local_helpdesk", "profilefields"));

        // Existing selections must not be overwritten when the underlying fields no longer exist.
        set_config("profilefields", "12345", "local_helpdesk");
        $page = $this->get_settings_page();
        $this->assertArrayNotHasKey("local_helpdeskprofilefields", (array)$page->settings);
        $this->assertSame([], admin_output_new_settings_by_page($page));
        $this->assertSame("12345", get_config("local_helpdesk", "profilefields"));
    }

    /**
     * The multiselect becomes available once custom fields exist and accepts empty or selected values.
     */
    public function test_settings_with_profile_fields(): void {
        $this->resetAfterTest();
        $this->setAdminUser();
        unset_config("profilefields", "local_helpdesk");

        $generator = $this->getDataGenerator();
        $first = $generator->create_custom_profile_field([
            "datatype" => "text", "shortname" => "firstfield", "name" => "First field",
        ]);
        $second = $generator->create_custom_profile_field([
            "datatype" => "text", "shortname" => "secondfield", "name" => "Second field",
        ]);

        $page = $this->get_settings_page();
        $this->assertArrayHasKey("local_helpdeskprofilefields", (array)$page->settings);
        $setting = $page->settings->local_helpdeskprofilefields;
        $this->assertInstanceOf(\admin_setting_configmultiselect::class, $setting);
        $this->assertNull($setting->get_setting());

        // Moodle submits the hidden xxxxx element even when nothing is selected.
        $this->assertSame("", $setting->write_setting(["xxxxx" => "1"]));
        $this->assertSame("", get_config("local_helpdesk", "profilefields"));
        $this->assertSame([], $setting->get_setting());

        $selected = [(string)$first->id, (string)$second->id];
        $this->assertSame("", $setting->write_setting(["xxxxx" => "1", ...$selected]));
        $this->assertSame(implode(",", $selected), get_config("local_helpdesk", "profilefields"));

        $page = $this->get_settings_page();
        $this->assertSame($selected, $page->settings->local_helpdeskprofilefields->get_setting());
    }

    /**
     * Configured profile fields are read live and menu fields can be filtered.
     */
    public function test_configured_fields_and_filters(): void {
        global $CFG;

        $this->resetAfterTest();
        $this->setAdminUser();
        require_once($CFG->dirroot . "/user/profile/lib.php");
        $generator = $this->getDataGenerator();
        $field = $generator->create_custom_profile_field([
            "datatype" => "menu", "shortname" => "department", "name" => "Department", "param1" => "IT\nSales",
        ]);
        $other = $generator->create_custom_profile_field([
            "datatype" => "text", "shortname" => "other", "name" => "Other",
        ]);
        $user = $generator->create_user(["profile_field_department" => "IT", "profile_field_other" => "Secret"]);
        set_config("profilefields", (string)$field->id, "local_helpdesk");
        $service = new profile_fields();
        $values = $service->for_ticket(new ticket(["userid" => $user->id, "courseid" => 0]));
        $this->assertSame("IT", $values[$field->id]["value"]);
        $this->assertArrayNotHasKey($other->id, $values);
        $key = $values[$field->id]["filterkey"];
        $this->assertTrue($service->matches($values, [$field->id => $key]));
        $this->assertFalse($service->matches([], [$field->id => $key]));
        $this->assertTrue($service->filters([$values], [$field->id => $key])[0]["options"][0]["selected"]);
        $this->assertSame([["value" => "IT"]], $service->columns($values));

        profile_save_data((object)["id" => $user->id, "profile_field_department" => "Sales"]);
        $this->assertSame("Sales", (new profile_fields())->for_user($user->id)[$field->id]["value"]);
    }

    /**
     * Ticket viewers cannot bypass native profile visibility.
     */
    public function test_private_field_is_not_exposed_to_support_agent(): void {
        global $CFG;

        $this->resetAfterTest();
        require_once($CFG->dirroot . "/user/profile/lib.php");
        $generator = $this->getDataGenerator();
        $field = $generator->create_custom_profile_field([
            "datatype" => "text", "shortname" => "privatefield", "name" => "Private",
            "visible" => PROFILE_VISIBLE_PRIVATE,
        ]);
        $owner = $generator->create_user(["profile_field_privatefield" => "Confidential"]);
        $agent = $generator->create_user();
        $context = \context_system::instance();
        $role = $generator->create_role();
        assign_capability("local/helpdesk:ticketmanage", CAP_ALLOW, $role, $context->id);
        role_assign($role, $agent->id, $context->id);
        set_config("profilefields", (string)$field->id, "local_helpdesk");
        $this->setUser($agent);
        $service = new profile_fields();
        $this->assertSame([], $service->for_ticket(new ticket(["userid" => $owner->id, "courseid" => 0])));
        $this->assertSame([], $service->filters([], []));
        $this->setUser($owner);
        $this->assertSame("Confidential", (new profile_fields())->for_user($owner->id)[$field->id]["value"]);
    }
}
