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
 * Helpdesk personal data export and deletion.
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\privacy;

use context_system;
use context_user;
use core_privacy\local\request\writer;
use local_helpdesk\model\ticket;

/**
 * Handle Helpdesk-owned personal records and attachments.
 */
final class data {
    /**
     * Metadata for legacy tables stored in user contexts.
     *
     * @return array
     */
    public static function user_tables(): array {
        return [
            "local_helpdesk_category_user" => [
                "userid" => "privacy:metadata:category_user_userid",
                "categoryid" => "privacy:metadata:categoryid",
                "createdat" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_ticket" => [
                "userid" => "privacy:metadata:ticket_userid",
                "idkey" => "privacy:metadata:ticketid",
                "courseid" => "privacy:metadata:courseid",
                "categoryid" => "privacy:metadata:categoryid",
                "subject" => "privacy:metadata:content",
                "description" => "privacy:metadata:content",
                "status" => "privacy:metadata:state",
                "priority" => "privacy:metadata:state",
                "createdat" => "privacy:metadata:timestamps",
                "updatedat" => "privacy:metadata:timestamps",
                "answeredat" => "privacy:metadata:timestamps",
                "resolvedat" => "privacy:metadata:timestamps",
                "closedat" => "privacy:metadata:timestamps",
                "remindedat" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_response" => [
                "userid" => "privacy:metadata:response_userid",
                "ticketid" => "privacy:metadata:ticketid",
                "type" => "privacy:metadata:state",
                "message" => "privacy:metadata:content",
                "createdat" => "privacy:metadata:timestamps",
            ],
        ];
    }

    /**
     * Check the existence of user-context records.
     *
     * @param int $userid User ID.
     * @return bool
     */
    public static function has_user_data(int $userid): bool {
        global $DB;
        foreach (array_keys(self::user_tables()) as $table) {
            if ($DB->record_exists($table, ["userid" => $userid])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Export owned tickets, authored responses, legacy assignments and files.
     *
     * @param context_user $context Approved user context.
     * @param int $userid User ID.
     * @return void
     */
    public static function export_user(context_user $context, int $userid): void {
        global $DB;
        $writer = writer::with_context($context);
        $root = [get_string("pluginname", "local_helpdesk")];
        $memberships = $DB->get_records("local_helpdesk_category_user", ["userid" => $userid]);
        if ($memberships) {
            $writer->export_data(array_merge($root, [get_string("categories", "local_helpdesk")]),
                (object)["memberships" => array_values($memberships)]);
        }
        $tickets = $DB->get_recordset("local_helpdesk_ticket", ["userid" => $userid]);
        foreach ($tickets as $record) {
            $path = array_merge($root, [get_string("tickets", "local_helpdesk"), (string)$record->id]);
            $writer->export_data($path, $record);
            self::export_files($context, $path, "ticket", (int)$record->id);
        }
        $tickets->close();
        $responses = $DB->get_recordset("local_helpdesk_response", ["userid" => $userid]);
        foreach ($responses as $record) {
            $path = array_merge($root, [get_string("privacyresponses", "local_helpdesk"), (string)$record->id]);
            $writer->export_data($path, $record);
            self::export_files($context, $path, "response", (int)$record->id);
        }
        $responses->close();
    }

    /**
     * Attach the stored system-context files to the approved user-context export.
     *
     * @param context_user $context Approved context.
     * @param array $path Export path.
     * @param string $area File area.
     * @param int $itemid Item ID.
     * @return void
     */
    private static function export_files(context_user $context, array $path, string $area, int $itemid): void {
        $files = get_file_storage()->get_area_files(context_system::instance()->id, "local_helpdesk", $area, $itemid);
        foreach ($files as $file) {
            writer::with_context($context)->export_file($path, $file);
        }
    }

    /**
     * Remove approved data using the existing ticket cascade and file API.
     *
     * @param int $userid User ID.
     * @return void
     */
    public static function delete_user(int $userid): void {
        global $DB;
        $transaction = $DB->start_delegated_transaction();
        $tickets = $DB->get_records("local_helpdesk_ticket", ["userid" => $userid]);
        foreach ($tickets as $record) {
            // Deleting an owned conversation also removes its child responses and files.
            (new ticket($record))->delete();
        }
        $fs = get_file_storage();
        $systemid = context_system::instance()->id;
        $responses = $DB->get_records("local_helpdesk_response", ["userid" => $userid], "", "id");
        foreach ($responses as $record) {
            $fs->delete_area_files($systemid, "local_helpdesk", "response", $record->id);
        }
        $DB->delete_records("local_helpdesk_response", ["userid" => $userid]);
        $DB->delete_records("local_helpdesk_category_user", ["userid" => $userid]);
        $roleid = $DB->get_field("role", "id", ["shortname" => "helpdesk"]);
        if ($roleid) {
            role_unassign($roleid, $userid, $systemid, "local_helpdesk", 0);
        }
        $transaction->allow_commit();
    }
}
