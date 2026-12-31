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
 * setting file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die;

if ($hassiteconfig) {
    $settings = new admin_settingpage("local_helpdesk", get_string("pluginname", "local_helpdesk"));
    $ADMIN->add("localplugins", $settings);

    $options = [
        "none" => get_string("setting_none", "local_helpdesk"),
        "course" => get_string("setting_course", "local_helpdesk"),
        "system" => get_string("setting_system", "local_helpdesk"),
    ];
    $name = "local_helpdesk/menu";
    $title = get_string("setting_menu_title", "local_helpdesk");
    $description = get_string("setting_menu_description", "local_helpdesk");
    $setting = new admin_setting_configselect($name, $title, $description, "course", $options);
    $settings->add($setting);
    $settings->add(new admin_setting_configcheckbox(
        "local_helpdesk/satisfactionenabled", get_string("satisfactionenabled", "local_helpdesk"),
        get_string("satisfactionenabled_desc", "local_helpdesk"), 0
    ));
    $settings->add(new admin_setting_configtext(
        "local_helpdesk/satisfactiondays", get_string("satisfactiondays", "local_helpdesk"),
        get_string("satisfactiondays_desc", "local_helpdesk"), 30, PARAM_INT
    ));
    $settings->add(new admin_setting_configcheckbox(
        "local_helpdesk/satisfactioninvite", get_string("satisfactioninvite", "local_helpdesk"),
        get_string("satisfactioninvite_desc", "local_helpdesk"), 0
    ));

    if ($ADMIN->fulltree) {
        $profilefields = \local_helpdesk\local\profile_fields::choices();
        // An empty multiselect cannot be submitted on the upgrade settings page.
        if (!empty($profilefields)) {
            $settings->add(new admin_setting_configmultiselect(
                "local_helpdesk/profilefields",
                get_string("profilefields", "local_helpdesk"),
                get_string("profilefields_desc", "local_helpdesk"),
                [],
                $profilefields
            ));
        }
    }
}
