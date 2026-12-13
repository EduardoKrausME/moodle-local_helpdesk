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
            "local_helpdesk_rel_audit" => [
                "userid" => "privacy:metadata:workflowuser", "relationid" => "privacy:metadata:relationshipid",
                "kind" => "privacy:metadata:state", "operation" => "privacy:metadata:state",
                "primaryislow" => "privacy:metadata:state", "timecreated" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_satisfaction" => [
                "userid" => "privacy:metadata:workflowuser", "ticketid" => "privacy:metadata:ticketid",
                "cycle" => "privacy:metadata:satisfactioncycle", "rating" => "privacy:metadata:satisfactionrating",
                "feedback" => "privacy:metadata:content", "categoryid" => "privacy:metadata:categoryid",
                "departmentid" => "privacy:metadata:departmentid", "teamid" => "privacy:metadata:team_user_teamid",
                "agentid" => "privacy:metadata:workflowuser", "offeredat" => "privacy:metadata:timestamps",
                "expiresat" => "privacy:metadata:timestamps", "endedat" => "privacy:metadata:timestamps",
                "invite" => "privacy:metadata:state", "timecreated" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_auto_rule" => [
                "userid" => "privacy:metadata:workflowuser", "name" => "privacy:metadata:content",
                "categoryid" => "privacy:metadata:categoryid", "actionvalue" => "privacy:metadata:workflowvalue",
                "eventtype" => "privacy:metadata:state", "actiontype" => "privacy:metadata:state",
                "matchstatus" => "privacy:metadata:state", "matchpriority" => "privacy:metadata:state",
                "previousstatus" => "privacy:metadata:state", "timecreated" => "privacy:metadata:timestamps",
                "timemodified" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_auto_job" => [
                "userid" => "privacy:metadata:workflowuser", "ticketid" => "privacy:metadata:ticketid",
                "ruleid" => "privacy:metadata:workflowvalue", "eventtype" => "privacy:metadata:state",
                "snapshot" => "privacy:metadata:workflowvalue", "outcome" => "privacy:metadata:state",
                "timecreated" => "privacy:metadata:timestamps", "timemodified" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_canned" => [
                "userid" => "privacy:metadata:workflowuser", "scope" => "privacy:metadata:state",
                "teamid" => "privacy:metadata:team_user_teamid", "name" => "privacy:metadata:content",
                "body" => "privacy:metadata:content", "timecreated" => "privacy:metadata:timestamps",
                "timemodified" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_bulk" => [
                "userid" => "privacy:metadata:workflowuser", "token" => "privacy:metadata:bulktoken",
                "payload" => "privacy:metadata:content", "results" => "privacy:metadata:state",
                "timecreated" => "privacy:metadata:timestamps", "expiresat" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_saved_view" => [
                "userid" => "privacy:metadata:workflowuser",
                "name" => "privacy:metadata:content",
                "filters" => "privacy:metadata:viewfilters",
                "timecreated" => "privacy:metadata:timestamps",
            ],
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
                "departmentid" => "privacy:metadata:departmentid",
                "teamid" => "privacy:metadata:team_user_teamid",
                "assigneduserid" => "privacy:metadata:workflowuser",
                "assignedat" => "privacy:metadata:timestamps",
            ],
            "local_helpdesk_ticket_history" => [
                "ticketid" => "privacy:metadata:ticketid",
                "userid" => "privacy:metadata:workflowuser",
                "action" => "privacy:metadata:state",
                "oldvalue" => "privacy:metadata:workflowvalue",
                "newvalue" => "privacy:metadata:workflowvalue",
                "olduserid" => "privacy:metadata:workflowuser",
                "newuserid" => "privacy:metadata:workflowuser",
                "reason" => "privacy:metadata:content",
                "timecreated" => "privacy:metadata:timestamps",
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
        return $DB->record_exists("local_helpdesk_satisfaction", ["agentid" => $userid])
            || $DB->record_exists("local_helpdesk_auto_rule", ["actiontype" => "agent", "actionvalue" => (string)$userid])
            || $DB->record_exists("local_helpdesk_ticket", ["assigneduserid" => $userid])
            || $DB->record_exists("local_helpdesk_ticket_history", ["olduserid" => $userid])
            || $DB->record_exists("local_helpdesk_ticket_history", ["newuserid" => $userid]);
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
        $audits = $DB->get_records("local_helpdesk_rel_audit", ["userid" => $userid], "id",
            "id, relationid, kind, operation, primaryislow, timecreated");
        if ($audits) {
            $writer->export_data(array_merge($root, [get_string("relationshipaudit", "local_helpdesk")]),
                (object)["operations" => array_values($audits)]);
        }
        $links = $DB->get_records_sql(
            "SELECT r.id, r.kind, r.active, r.timecreated, r.timemodified,
                    CASE WHEN a.userid = :firstowner THEN a.idkey ELSE NULL END AS primarykey,
                    CASE WHEN b.userid = :secondowner THEN b.idkey ELSE NULL END AS secondarykey
               FROM {local_helpdesk_ticket_rel} r
               JOIN {local_helpdesk_ticket} a ON a.id = r.primaryid
               JOIN {local_helpdesk_ticket} b ON b.id = r.secondaryid
              WHERE a.userid = :ownerone OR b.userid = :ownertwo ORDER BY r.id",
            ["firstowner" => $userid, "secondowner" => $userid, "ownerone" => $userid, "ownertwo" => $userid]
        );
        foreach ($links as $link) {
            $writer->export_data(array_merge($root, [get_string("relationships", "local_helpdesk"), (string)$link->id]), $link);
        }
        $surveys = $DB->get_records_select("local_helpdesk_satisfaction", "userid = :owner OR agentid = :agent",
            ["owner" => $userid, "agent" => $userid], "id");
        foreach ($surveys as $survey) {
            if ((int)$survey->userid !== $userid) {
                unset($survey->userid, $survey->ticketid, $survey->feedback);
            } else if ((int)$survey->agentid !== $userid) {
                unset($survey->agentid);
            }
            $writer->export_data(array_merge($root, [get_string("satisfaction", "local_helpdesk"), (string)$survey->id]), $survey);
        }
        $rules = $DB->get_records("local_helpdesk_auto_rule", ["userid" => $userid]);
        foreach ($rules as $record) {
            if ($record->actiontype === "agent" && (int)$record->actionvalue !== $userid) {
                unset($record->actionvalue);
            }
            $writer->export_data(array_merge($root, [get_string("automations", "local_helpdesk"), (string)$record->id]), $record);
        }
        $targets = $DB->get_records("local_helpdesk_auto_rule", ["actiontype" => "agent", "actionvalue" => (string)$userid],
            "id", "id, timecreated, timemodified");
        if ($targets) {
            $writer->export_data(array_merge($root, [get_string("automationtargets", "local_helpdesk")]),
                (object)["rules" => array_values($targets)]);
        }
        $jobs = $DB->get_records_sql(
            "SELECT j.id, CASE WHEN j.userid = :actor OR (j.userid IS NULL AND r.userid = :author)
                               THEN j.ruleid ELSE NULL END AS ruleid,
                    j.eventtype, j.outcome, j.attempts, j.timecreated, j.timemodified
               FROM {local_helpdesk_auto_job} j
          LEFT JOIN {local_helpdesk_auto_rule} r ON r.id = j.ruleid
          LEFT JOIN {local_helpdesk_ticket} t ON t.id = j.ticketid
              WHERE j.userid = :userid OR (j.userid IS NULL AND r.userid = :owner) OR t.userid = :requester
           ORDER BY j.id",
            ["actor" => $userid, "author" => $userid, "userid" => $userid, "owner" => $userid, "requester" => $userid]
        );
        if ($jobs) {
            $writer->export_data(array_merge($root, [get_string("automationaudit", "local_helpdesk")]),
                (object)["executions" => array_values($jobs)]);
        }
        $canned = $DB->get_records("local_helpdesk_canned", ["userid" => $userid]);
        foreach ($canned as $record) {
            $writer->export_data(array_merge($root, [get_string("cannedresponses", "local_helpdesk"), (string)$record->id]),
                $record);
        }
        $batches = $DB->get_records("local_helpdesk_bulk", ["userid" => $userid]);
        foreach ($batches as $batch) {
            // Do not export reusable confirmation tokens or other users' ticket identifiers.
            $payload = json_decode($batch->payload, true);
            $writer->export_data(array_merge($root, [get_string("bulkactions", "local_helpdesk"), (string)$batch->id]),
                (object)["operation" => $payload["plan"]["operation"], "timecreated" => $batch->timecreated,
                    "expiresat" => $batch->expiresat, "reason" => $payload["plan"]["reason"],
                    "outcomes" => array_values(json_decode($batch->results, true))]);
        }
        $views = $DB->get_records("local_helpdesk_saved_view", ["userid" => $userid]);
        if ($views) {
            $writer->export_data(array_merge($root, [get_string("savedviews", "local_helpdesk")]),
                (object)["views" => array_values($views)]);
        }
        $memberships = $DB->get_records("local_helpdesk_category_user", ["userid" => $userid]);
        if ($memberships) {
            $writer->export_data(array_merge($root, [get_string("categories", "local_helpdesk")]),
                (object)["memberships" => array_values($memberships)]);
        }
        $tickets = $DB->get_recordset("local_helpdesk_ticket", ["userid" => $userid]);
        foreach ($tickets as $record) {
            $path = array_merge($root, [get_string("tickets", "local_helpdesk"), (string)$record->id]);
            if ((int)$record->assigneduserid !== $userid) {
                unset($record->assigneduserid);
            }
            $writer->export_data($path, $record);
            self::export_files($context, $path, "ticket", (int)$record->id);
        }
        $tickets->close();
        $responses = $DB->get_recordset("local_helpdesk_response", ["userid" => $userid]);
        foreach ($responses as $record) {
            // Authored notes belong to the approved author, never to the ticket owner by association.
            $key = $record->type === \local_helpdesk\model\response::TYPE_INTERNAL ? "internalnotes" : "privacyresponses";
            $path = array_merge($root, [get_string($key, "local_helpdesk"), (string)$record->id]);
            $writer->export_data($path, $record);
            self::export_files($context, $path, "response", (int)$record->id);
        }
        $responses->close();
        $assignments = $DB->get_records("local_helpdesk_ticket", ["assigneduserid" => $userid],
            "id", "id, categoryid, departmentid, teamid, assigneduserid, assignedat");
        if ($assignments) {
            $writer->export_data(array_merge($root, [get_string("workflowassign", "local_helpdesk")]),
                (object)["assignments" => array_values($assignments)]);
        }
        $history = $DB->get_recordset_select("local_helpdesk_ticket_history",
            "userid = :actor OR olduserid = :previous OR newuserid = :current",
            ["actor" => $userid, "previous" => $userid, "current" => $userid]);
        foreach ($history as $entry) {
            if ((int)$entry->userid !== $userid) {
                unset($entry->userid, $entry->reason);
            }
            foreach (["olduserid", "newuserid"] as $field) {
                if ((int)$entry->$field !== $userid) {
                    unset($entry->$field);
                }
            }
            $writer->export_data(array_merge($root, [get_string("workflowhistory", "local_helpdesk"), (string)$entry->id]),
                $entry);
        }
        $history->close();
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
        \local_helpdesk\local\automation_rules::delete_user($userid);
        \local_helpdesk\local\bulk_preview::delete_user($userid);
        $tickets = $DB->get_records("local_helpdesk_ticket", ["userid" => $userid], "id", "id");
        foreach ($tickets as $record) {
            // Deleting an owned conversation also removes its child responses and files.
            \local_helpdesk\local\ticket_lock::run((int)$record->id, static function(ticket $item) use ($userid) {
                if ((int)$item->get_userid() === $userid) {
                    $item->delete();
                }
            });
        }
        $automationlock = \local_helpdesk\local\automation_rules::lock();
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $fs = get_file_storage();
                $systemid = context_system::instance()->id;
                $responses = $DB->get_records("local_helpdesk_response", ["userid" => $userid], "", "id, ticketid, type");
                foreach ($responses as $record) {
                    if ($record->type === \local_helpdesk\model\response::TYPE_MESSAGE) {
                        \local_helpdesk\local\automation_dispatcher::discard_source(
                            (int)$record->ticketid, "reply", (int)$record->id
                        );
                    }
                    $fs->delete_area_files($systemid, "local_helpdesk", "response", $record->id);
                }
                $transitions = $DB->get_records_select("local_helpdesk_ticket_history",
                    "userid = :userid AND action IN (:status, :reopen)",
                    ["userid" => $userid, "status" => "status", "reopen" => "reopen"], "", "id, ticketid");
                foreach ($transitions as $record) {
                    \local_helpdesk\local\automation_dispatcher::discard_source(
                        (int)$record->ticketid, "transition", (int)$record->id
                    );
                }
                $DB->delete_records("local_helpdesk_response", ["userid" => $userid]);
                $DB->set_field("local_helpdesk_rel_audit", "userid", null, ["userid" => $userid]);
                $DB->delete_records("local_helpdesk_satisfaction", ["userid" => $userid]);
                $DB->set_field("local_helpdesk_satisfaction", "agentid", null, ["agentid" => $userid]);
                $DB->delete_records("local_helpdesk_canned", ["userid" => $userid]);
                $DB->delete_records("local_helpdesk_saved_view", ["userid" => $userid]);
                $DB->delete_records("local_helpdesk_category_user", ["userid" => $userid]);
                $DB->execute("UPDATE {local_helpdesk_ticket} SET departmentid = NULL
                    WHERE assigneduserid = :userid AND teamid IS NULL", ["userid" => $userid]);
                $DB->execute("UPDATE {local_helpdesk_ticket} SET assigneduserid = NULL, assignedat = NULL
                    WHERE assigneduserid = :userid", ["userid" => $userid]);
                $DB->execute("UPDATE {local_helpdesk_ticket_history} SET userid = NULL, reason = NULL
                    WHERE userid = :userid", ["userid" => $userid]);
                $DB->set_field("local_helpdesk_ticket_history", "olduserid", null, ["olduserid" => $userid]);
                $DB->set_field("local_helpdesk_ticket_history", "newuserid", null, ["newuserid" => $userid]);
                $roleid = $DB->get_field("role", "id", ["shortname" => "helpdesk"]);
                if ($roleid) {
                    role_unassign($roleid, $userid, $systemid, "local_helpdesk", 0);
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $automationlock->release();
        }
    }
}
