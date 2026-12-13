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
 * Privacy subsystem implementation for Helpdesk.
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\privacy;

use context;
use context_system;
use context_user;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/**
 * Helpdesk privacy data in user contexts and organisational membership in the system context.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider {

    /**
     * Describe stored personal data, file storage and optional processors.
     *
     * @param collection $collection Metadata collection.
     * @return collection
     */
    public static function get_metadata(collection $collection): collection {
        foreach (data::user_tables() as $table => $fields) {
            $collection->add_database_table($table, $fields, "privacy:metadata:{$table}");
        }
        $collection->add_database_table("local_helpdesk_ticket_rel", [
            "lowid" => "privacy:metadata:ticketid", "highid" => "privacy:metadata:ticketid",
            "primaryid" => "privacy:metadata:ticketid", "secondaryid" => "privacy:metadata:ticketid",
            "kind" => "privacy:metadata:state", "active" => "privacy:metadata:state",
            "revision" => "privacy:metadata:relationshipid", "timecreated" => "privacy:metadata:timestamps",
            "timemodified" => "privacy:metadata:timestamps",
        ], "privacy:metadata:local_helpdesk_ticket_rel");
        $collection->add_database_table("local_helpdesk_team_user", [
            "userid" => "privacy:metadata:team_user_userid",
            "teamid" => "privacy:metadata:team_user_teamid",
            "active" => "privacy:metadata:team_user_active",
            "supervisor" => "privacy:metadata:supervisor",
            "timecreated" => "privacy:metadata:team_user_timecreated",
            "timemodified" => "privacy:metadata:team_user_timemodified",
        ], "privacy:metadata:local_helpdesk_team_user");
        $collection->add_database_table("local_helpdesk_dept_user", [
            "userid" => "privacy:metadata:team_user_userid",
            "departmentid" => "privacy:metadata:departmentid",
            "active" => "privacy:metadata:team_user_active",
            "timecreated" => "privacy:metadata:timestamps",
            "timemodified" => "privacy:metadata:timestamps",
        ], "privacy:metadata:local_helpdesk_dept_user");
        $collection->add_subsystem_link("core_files", [], "privacy:metadata:files");
        $collection->add_subsystem_link("core_message", [], "privacy:metadata:messages");
        $collection->add_external_location_link("ai_bridge", [
            "content" => "privacy:metadata:ai_content",
        ], "privacy:metadata:ai_bridge");
        return $collection;
    }

    /**
     * Locate only the contexts actually holding data for the requested user.
     *
     * @param int $userid User ID.
     * @return contextlist
     */
    public static function get_contexts_for_userid(int $userid): contextlist {
        global $DB;
        $list = new contextlist();
        if (data::has_user_data($userid)) {
            $list->add_user_context($userid);
        }
        if ($DB->record_exists("local_helpdesk_team_user", ["userid" => $userid])
                || $DB->record_exists("local_helpdesk_dept_user", ["userid" => $userid])
                || \local_helpdesk\local\staff_roles::owns_assignment($userid)) {
            $list->add_system_context();
        }
        return $list;
    }

    /**
     * Return actual user IDs rather than context IDs.
     *
     * @param userlist $userlist Context and user list.
     * @return void
     */
    public static function get_users_in_context(userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $userlist->add_from_sql("userid", "SELECT DISTINCT userid FROM {local_helpdesk_team_user}", []);
            $userlist->add_from_sql("userid", "SELECT DISTINCT userid FROM {local_helpdesk_dept_user}", []);
            $roleid = (int)get_config("local_helpdesk", "scopedroleid");
            if ($roleid) {
                $userlist->add_from_sql("userid", "SELECT DISTINCT userid FROM {role_assignments}
                    WHERE roleid = :roleid AND contextid = :contextid AND component = :component AND itemid = 0",
                    ["roleid" => $roleid, "contextid" => $context->id, "component" => "local_helpdesk"]);
            }
        } else if ($context->contextlevel == CONTEXT_USER && data::has_user_data((int)$context->instanceid)) {
            $userlist->add_user((int)$context->instanceid);
        }
    }

    /**
     * Export the user's Helpdesk data and files, only from approved contexts.
     *
     * @param approved_contextlist $contextlist Approved contexts.
     * @return void
     */
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        $contexts = array_map("intval", $contextlist->get_contextids());
        $system = context_system::instance();
        if (in_array((int)$system->id, $contexts, true)) {
            $memberships = $DB->get_records("local_helpdesk_team_user", ["userid" => $userid]);
            $departments = $DB->get_records("local_helpdesk_dept_user", ["userid" => $userid]);
            $owned = \local_helpdesk\local\staff_roles::owns_assignment($userid);
            if ($memberships || $departments || $owned) {
                writer::with_context($system)->export_data(
                    [get_string("agents", "local_helpdesk")],
                    (object)["memberships" => array_values($memberships),
                        "departments" => array_values($departments), "scopedrole" => $owned]
                );
            }
        }
        $usercontext = context_user::instance($userid, IGNORE_MISSING);
        if ($usercontext && in_array((int)$usercontext->id, $contexts, true)) {
            data::export_user($usercontext, $userid);
        }
    }

    /**
     * Delete data for all users in an approved context.
     *
     * @param context $context Context.
     * @return void
     */
    public static function delete_data_for_all_users_in_context(context $context): void {
        global $DB;
        if ($context->contextlevel == CONTEXT_SYSTEM) {
            $DB->delete_records("local_helpdesk_team_user");
            $DB->delete_records("local_helpdesk_dept_user");
            $roleid = (int)get_config("local_helpdesk", "scopedroleid");
            if ($roleid && $DB->record_exists("role", ["id" => $roleid])) {
                role_unassign_all([
                    "roleid" => $roleid, "contextid" => $context->id, "component" => "local_helpdesk", "itemid" => 0,
                ]);
            }
        } else if ($context->contextlevel == CONTEXT_USER) {
            data::delete_user((int)$context->instanceid);
        }
    }

    /**
     * Delete the user's data only from the supplied approved contexts.
     *
     * @param approved_contextlist $contextlist Approved contexts.
     * @return void
     */
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        global $DB;
        $userid = (int)$contextlist->get_user()->id;
        $contexts = array_map("intval", $contextlist->get_contextids());
        if (in_array((int)context_system::instance()->id, $contexts, true)) {
            self::delete_memberships([$userid]);
        }
        $usercontext = context_user::instance($userid, IGNORE_MISSING);
        if ($usercontext && in_array((int)$usercontext->id, $contexts, true)) {
            data::delete_user($userid);
        }
    }

    /**
     * Delete only the specified users in the approved context.
     *
     * @param approved_userlist $userlist Approved users.
     * @return void
     */
    public static function delete_data_for_users(approved_userlist $userlist): void {
        global $DB;
        $context = $userlist->get_context();
        $userids = array_map("intval", $userlist->get_userids());
        if ($context->contextlevel == CONTEXT_SYSTEM && $userids) {
            self::delete_memberships($userids);
        } else if ($context->contextlevel == CONTEXT_USER && in_array((int)$context->instanceid, $userids, true)) {
            data::delete_user((int)$context->instanceid);
        }
    }

    /**
     * Remove approved organisational data and plugin-owned native role assignments.
     *
     * @param array $userids User IDs.
     * @return void
     */
    private static function delete_memberships(array $userids): void {
        global $DB;
        if (!$userids) {
            return;
        }
        $DB->delete_records_list("local_helpdesk_team_user", "userid", $userids);
        $DB->delete_records_list("local_helpdesk_dept_user", "userid", $userids);
        $roleid = (int)get_config("local_helpdesk", "scopedroleid");
        if ($roleid && $DB->record_exists("role", ["id" => $roleid])) {
            foreach ($userids as $userid) {
                role_unassign($roleid, $userid, context_system::instance()->id, "local_helpdesk", 0);
            }
        }
    }

}
