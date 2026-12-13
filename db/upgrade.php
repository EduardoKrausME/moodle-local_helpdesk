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
 * upgrade file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Function xmldb_local_helpdesk_upgrade
 *
 * @param int $oldversion
 *
 * @return bool
 *
 * @throws dml_exception
 * @throws downgrade_exception
 * @throws moodle_exception
 * @throws upgrade_exception
 */
function xmldb_local_helpdesk_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2025031301) {
        // Define table local_helpdesk_knowledgebase.
        $table = new xmldb_table("local_helpdesk_knowledgebase");

        // Adding fields to table local_helpdesk_knowledgebase.
        $table->add_field("id", XMLDB_TYPE_INTEGER, 10, null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field("title", XMLDB_TYPE_CHAR, 255, null, XMLDB_NOTNULL, null, null);
        $table->add_field("description", XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL, null, null);
        $table->add_field("categoryid", XMLDB_TYPE_INTEGER, 10, null, null, null, null);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, 10, null, XMLDB_NOTNULL, null, null);
        $table->add_field("createdat", XMLDB_TYPE_INTEGER, 20, null, XMLDB_NOTNULL, null, null);
        $table->add_field("updatedat", XMLDB_TYPE_INTEGER, 20, null, null, null, null);

        // Adding keys to table local_helpdesk_knowledgebase.
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);

        // Conditionally launch create table for local_helpdesk_knowledgebase.
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Save upgrade step.
        upgrade_plugin_savepoint(true, 2025031301, "local", "helpdesk");
    }

    if ($oldversion < 2025040800) {
        // Add 'answeredat' to 'local_helpdesk_ticket'.
        $table = new xmldb_table("local_helpdesk_ticket");
        $field = new xmldb_field("answeredat", XMLDB_TYPE_INTEGER, "20", null, null, null, null);
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Add 'closedat' to 'local_helpdesk_ticket'.
        $field = new xmldb_field("closedat", XMLDB_TYPE_INTEGER, "20", null, null, null, null);
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $tickets = $DB->get_records("local_helpdesk_ticket", null, "", "id");

        foreach ($tickets as $ticket) {
            // Get the first response from the local_helpdesk_response table.
            $response = $DB->get_record_sql("
                    SELECT *
                      FROM {local_helpdesk_response}
                     WHERE ticketid = {$ticket->id}
                       AND type     = 'message'
                  ORDER BY id ASC
                     LIMIT 1");

            if ($response) {
                // Updates the 'answeredat' field in the corresponding ticket.
                $DB->set_field("local_helpdesk_ticket", "answeredat", $response->createdat, ["id" => $ticket->id]);
            }

            // Pega o primeiro status na tabela local_helpdesk_response.
            $statusresolved = get_string("status_resolved", "local_helpdesk");
            $statusclosed = get_string("status_closed", "local_helpdesk");
            $response = $DB->get_record_sql("
                    SELECT *
                      FROM {local_helpdesk_response}
                     WHERE ticketid   = {$ticket->id}
                       AND type       = 'status'
                       AND (
                                message LIKE '%{$statusresolved}%'
                             OR message LIKE '%{$statusclosed}%'
                           )
                  ORDER BY id ASC
                     LIMIT 1");
            if ($response) {
                // Updates the 'answeredat' field in the corresponding ticket.
                $DB->set_field("local_helpdesk_ticket", "closedat", $response->createdat, ["id" => $ticket->id]);
            }

        }

        // Save upgrade step.
        upgrade_plugin_savepoint(true, 2025040800, "local", "helpdesk");
    }

    if ($oldversion < 2025040803) {

        // Delete olds reports 'local_helpdesk'.
        $pages = $DB->get_records("local_kopere_bi_page", ["refkey" => "local_helpdesk"]);
        foreach ($pages as $page) {
            $blocks = $DB->get_records("local_kopere_bi_block", ["page_id" => $page->id]);
            foreach ($blocks as $block) {
                $DB->delete_records("local_kopere_bi_block", ["id" => $block->id]);
                $DB->delete_records("local_kopere_bi_element", ["block_id" => $block->id]);
            }

            $DB->delete_records("local_kopere_bi_page", ["id" => $page->id]);
        }
        $DB->delete_records("local_kopere_bi_cat", ["refkey" => "local_helpdesk"]);

        \local_helpdesk\util\reports::install();

        upgrade_plugin_savepoint(true, 2025040803, "local", "helpdesk");
    }

    if ($oldversion < 2026091900) {
        $table = new xmldb_table("local_helpdesk_ticket");

        // Add 'resolvedat' to 'local_helpdesk_ticket'.
        $field = new xmldb_field(
            "resolvedat",
            XMLDB_TYPE_INTEGER,
            "20",
            null,
            null,
            null,
            null,
            "answeredat"
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Add 'remindedat' to 'local_helpdesk_ticket'.
        $field = new xmldb_field(
            "remindedat",
            XMLDB_TYPE_INTEGER,
            "20",
            null,
            null,
            null,
            null,
            "closedat"
        );
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        // Backfill tickets that were already resolved before the new field existed.
        $DB->execute(
            "UPDATE {local_helpdesk_ticket}
                SET resolvedat = updatedat
              WHERE status = :status
                AND (resolvedat IS NULL OR resolvedat = 0)",
            ["status" => "resolved"]
        );

        upgrade_plugin_savepoint(true, 2026091900, "local", "helpdesk");
    }

    if ($oldversion < 2026102602) {
        // The knowledge base is retired; dropping this table also deletes stored articles.
        $table = new xmldb_table("local_helpdesk_knowledgebase");
        if ($dbman->table_exists($table)) {
            $dbman->drop_table($table);
        }

        upgrade_plugin_savepoint(true, 2026102602, "local", "helpdesk");
    }

    if ($oldversion < 2026121100) {
        $table = new xmldb_table("local_helpdesk_department");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field("name", XMLDB_TYPE_CHAR, "255", null, XMLDB_NOTNULL);
        $table->add_field("description", XMLDB_TYPE_TEXT);
        $table->add_field("active", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("sortorder", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_index("active_sortorder", XMLDB_INDEX_NOTUNIQUE, ["active", "sortorder"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table("local_helpdesk_category");
        $field = new xmldb_field("departmentid", XMLDB_TYPE_INTEGER, "10", null, null, null, null, "createdat");
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        // Moodle represents foreign keys with an index; check the index for restartable upgrades.
        $index = new xmldb_index("department_fk", XMLDB_INDEX_NOTUNIQUE, ["departmentid"]);
        if (!$dbman->index_exists($table, $index)) {
            $key = new xmldb_key("department_fk", XMLDB_KEY_FOREIGN, ["departmentid"],
                "local_helpdesk_department", ["id"]);
            $dbman->add_key($table, $key);
        }
        upgrade_plugin_savepoint(true, 2026121100, "local", "helpdesk");
    }

    if ($oldversion < 2026121101) {
        $table = new xmldb_table("local_helpdesk_team");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field("departmentid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("name", XMLDB_TYPE_CHAR, "255", null, XMLDB_NOTNULL, null, null);
        $table->add_field("description", XMLDB_TYPE_TEXT);
        $table->add_field("active", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("sortorder", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("department_fk", XMLDB_KEY_FOREIGN, ["departmentid"], "local_helpdesk_department", ["id"]);
        $table->add_index("department_order", XMLDB_INDEX_NOTUNIQUE, ["departmentid", "active", "sortorder"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table("local_helpdesk_team_user");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field("teamid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("active", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("team_fk", XMLDB_KEY_FOREIGN, ["teamid"], "local_helpdesk_team", ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_index("team_user", XMLDB_INDEX_UNIQUE, ["teamid", "userid"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        $table = new xmldb_table("local_helpdesk_team_cat");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field("teamid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("categoryid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, null);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("team_fk", XMLDB_KEY_FOREIGN, ["teamid"], "local_helpdesk_team", ["id"]);
        $table->add_key("category_fk", XMLDB_KEY_FOREIGN, ["categoryid"], "local_helpdesk_category", ["id"]);
        $table->add_index("team_category", XMLDB_INDEX_UNIQUE, ["teamid", "categoryid"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        upgrade_plugin_savepoint(true, 2026121101, "local", "helpdesk");
    }

    if ($oldversion < 2026121102) {
        $table = new xmldb_table("local_helpdesk_team_user");
        $field = new xmldb_field("supervisor", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "0", "active");
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }

        $table = new xmldb_table("local_helpdesk_dept_user");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field("departmentid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("active", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("department_fk", XMLDB_KEY_FOREIGN, ["departmentid"], "local_helpdesk_department", ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_index("dept_user", XMLDB_INDEX_UNIQUE, ["departmentid", "userid"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        \local_helpdesk\util\reports::protect_existing();
        upgrade_plugin_savepoint(true, 2026121102, "local", "helpdesk");
    }

    if ($oldversion < 2026121103) {
        $table = new xmldb_table("local_helpdesk_ticket");
        $previous = "remindedat";
        foreach (["departmentid", "teamid", "assigneduserid", "assignedat"] as $name) {
            $field = new xmldb_field($name, XMLDB_TYPE_INTEGER, "10", null, null, null, null, $previous);
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
            $previous = $name;
        }
        $keys = [
            ["department_fk", "departmentid", "local_helpdesk_department"],
            ["team_fk", "teamid", "local_helpdesk_team"],
            ["assigneduser_fk", "assigneduserid", "user"],
        ];
        foreach ($keys as [$name, $field, $reference]) {
            $index = new xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, [$field]);
            if (!$dbman->index_exists($table, $index)) {
                $key = new xmldb_key($name, XMLDB_KEY_FOREIGN, [$field], $reference, ["id"]);
                $dbman->add_key($table, $key);
            }
        }
        $table = new xmldb_table("local_helpdesk_ticket_history");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("ticketid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10");
        $table->add_field("action", XMLDB_TYPE_CHAR, "30", null, XMLDB_NOTNULL);
        $table->add_field("oldvalue", XMLDB_TYPE_TEXT);
        $table->add_field("newvalue", XMLDB_TYPE_TEXT);
        $table->add_field("olduserid", XMLDB_TYPE_INTEGER, "10");
        $table->add_field("newuserid", XMLDB_TYPE_INTEGER, "10");
        $table->add_field("reason", XMLDB_TYPE_TEXT);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("ticket_fk", XMLDB_KEY_FOREIGN, ["ticketid"], "local_helpdesk_ticket", ["id"]);
        $table->add_key("actor_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_key("olduser_fk", XMLDB_KEY_FOREIGN, ["olduserid"], "user", ["id"]);
        $table->add_key("newuser_fk", XMLDB_KEY_FOREIGN, ["newuserid"], "user", ["id"]);
        $table->add_index("ticket_time", XMLDB_INDEX_NOTUNIQUE, ["ticketid", "timecreated", "id"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121103, "local", "helpdesk");
    }

    if ($oldversion < 2026121104) {
        $table = new xmldb_table("local_helpdesk_saved_view");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("name", XMLDB_TYPE_CHAR, "100", null, XMLDB_NOTNULL);
        $table->add_field("filters", XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        $table = new xmldb_table("local_helpdesk_ticket");
        foreach ([
            "course_status" => ["courseid", "status"],
            "status_created" => ["status", "createdat"],
            "assigned_status" => ["assigneduserid", "status"],
        ] as $name => $fields) {
            $index = new xmldb_index($name, XMLDB_INDEX_NOTUNIQUE, $fields);
            if (!$dbman->index_exists($table, $index)) {
                $dbman->add_index($table, $index);
            }
        }
        upgrade_plugin_savepoint(true, 2026121104, "local", "helpdesk");
    }

    if ($oldversion < 2026121105) {
        \local_helpdesk\util\reports::exclude_internal_notes();
        upgrade_plugin_savepoint(true, 2026121105, "local", "helpdesk");
    }

    if ($oldversion < 2026121106) {
        $table = new xmldb_table("local_helpdesk_team");
        $fields = [
            new xmldb_field("distributionmode", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL, null, "manual", "timemodified"),
            new xmldb_field("distributionlimit", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0", "distributionmode"),
            new xmldb_field("distributioncursor", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0", "distributionlimit"),
        ];
        foreach ($fields as $field) {
            if (!$dbman->field_exists($table, $field)) {
                $dbman->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026121106, "local", "helpdesk");
    }

    if ($oldversion < 2026121107) {
        $table = new xmldb_table("local_helpdesk_canned");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("scope", XMLDB_TYPE_CHAR, "10", null, XMLDB_NOTNULL, null, "personal");
        $table->add_field("teamid", XMLDB_TYPE_INTEGER, "10");
        $table->add_field("name", XMLDB_TYPE_CHAR, "100", null, XMLDB_NOTNULL);
        $table->add_field("body", XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_key("team_fk", XMLDB_KEY_FOREIGN, ["teamid"], "local_helpdesk_team", ["id"]);
        $table->add_index("scope_owner", XMLDB_INDEX_NOTUNIQUE, ["scope", "userid"]);
        $table->add_index("scope_team", XMLDB_INDEX_NOTUNIQUE, ["scope", "teamid"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        $table = new xmldb_table("local_helpdesk_bulk");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("token", XMLDB_TYPE_CHAR, "64", null, XMLDB_NOTNULL);
        $table->add_field("payload", XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field("results", XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("expiresat", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_index("token_unique", XMLDB_INDEX_UNIQUE, ["token"]);
        $table->add_index("expiry", XMLDB_INDEX_NOTUNIQUE, ["expiresat"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121107, "local", "helpdesk");
    }

    if ($oldversion < 2026121108) {
        $table = new xmldb_table("local_helpdesk_auto_rule");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("name", XMLDB_TYPE_CHAR, "100", null, XMLDB_NOTNULL);
        $table->add_field("categoryid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("eventtype", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("matchstatus", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("matchpriority", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("previousstatus", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("unassigned", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("sortorder", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("actiontype", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("actionvalue", XMLDB_TYPE_CHAR, "32", null, XMLDB_NOTNULL);
        $table->add_field("enabled", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("revision", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_key("category_fk", XMLDB_KEY_FOREIGN, ["categoryid"], "local_helpdesk_category", ["id"]);
        $table->add_index("event_category", XMLDB_INDEX_NOTUNIQUE, ["eventtype", "categoryid", "enabled"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        $table = new xmldb_table("local_helpdesk_auto_job");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("rootkey", XMLDB_TYPE_CHAR, "64", null, XMLDB_NOTNULL);
        $table->add_field("ruleid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("revision", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10");
        $table->add_field("ticketid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("depth", XMLDB_TYPE_INTEGER, "2", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("eventtype", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("snapshot", XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $table->add_field("outcome", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("attempts", XMLDB_TYPE_INTEGER, "2", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("nextattempt", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_key("ticket_fk", XMLDB_KEY_FOREIGN, ["ticketid"], "local_helpdesk_ticket", ["id"]);
        $table->add_index("root_rule", XMLDB_INDEX_UNIQUE, ["rootkey", "ruleid"]);
        $table->add_index("queue", XMLDB_INDEX_NOTUNIQUE, ["outcome", "nextattempt", "id"]);
        $table->add_index("ticket_queue", XMLDB_INDEX_NOTUNIQUE, ["ticketid", "outcome", "id"]);
        $table->add_index("rule_idx", XMLDB_INDEX_NOTUNIQUE, ["ruleid"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121108, "local", "helpdesk");
    }

    if ($oldversion < 2026121109) {
        $table = new xmldb_table("local_helpdesk_satisfaction");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("ticketid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("cycle", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("rating", XMLDB_TYPE_INTEGER, "1", null, null);
        $table->add_field("feedback", XMLDB_TYPE_TEXT, null, null, null);
        $table->add_field("categoryid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("departmentid", XMLDB_TYPE_INTEGER, "10", null, null);
        $table->add_field("teamid", XMLDB_TYPE_INTEGER, "10", null, null);
        $table->add_field("agentid", XMLDB_TYPE_INTEGER, "10", null, null);
        $table->add_field("offeredat", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("expiresat", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("endedat", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("invite", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "0");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "0");
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("ticket_fk", XMLDB_KEY_FOREIGN, ["ticketid"], "local_helpdesk_ticket", ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_key("agent_fk", XMLDB_KEY_FOREIGN, ["agentid"], "user", ["id"]);
        $table->add_index("ticket_cycle", XMLDB_INDEX_UNIQUE, ["ticketid", "cycle"]);
        $table->add_index("invite_expiry", XMLDB_INDEX_NOTUNIQUE, ["invite", "expiresat"]);
        $table->add_index("offered", XMLDB_INDEX_NOTUNIQUE, ["offeredat"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        \local_helpdesk\util\reports::install_satisfaction();
        upgrade_plugin_savepoint(true, 2026121109, "local", "helpdesk");
    }

    if ($oldversion < 2026121110) {
        $table = new xmldb_table("local_helpdesk_ticket_rel");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("lowid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("highid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("primaryid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("secondaryid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("kind", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("active", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("revision", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, null, "1");
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("timemodified", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("low_fk", XMLDB_KEY_FOREIGN, ["lowid"], "local_helpdesk_ticket", ["id"]);
        $table->add_key("high_fk", XMLDB_KEY_FOREIGN, ["highid"], "local_helpdesk_ticket", ["id"]);
        $table->add_index("pair", XMLDB_INDEX_UNIQUE, ["lowid", "highid"]);
        $table->add_index("primary_active", XMLDB_INDEX_NOTUNIQUE, ["primaryid", "active"]);
        $table->add_index("secondary_active", XMLDB_INDEX_NOTUNIQUE, ["secondaryid", "active"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        $table = new xmldb_table("local_helpdesk_rel_audit");
        $table->add_field("id", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field("relationid", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_field("userid", XMLDB_TYPE_INTEGER, "10", null, null);
        $table->add_field("kind", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("operation", XMLDB_TYPE_CHAR, "16", null, XMLDB_NOTNULL);
        $table->add_field("primaryislow", XMLDB_TYPE_INTEGER, "1", null, XMLDB_NOTNULL);
        $table->add_field("timecreated", XMLDB_TYPE_INTEGER, "10", null, XMLDB_NOTNULL);
        $table->add_key("primary", XMLDB_KEY_PRIMARY, ["id"]);
        $table->add_key("relation_fk", XMLDB_KEY_FOREIGN, ["relationid"], "local_helpdesk_ticket_rel", ["id"]);
        $table->add_key("user_fk", XMLDB_KEY_FOREIGN, ["userid"], "user", ["id"]);
        $table->add_index("relation_time", XMLDB_INDEX_NOTUNIQUE, ["relationid", "id"]);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121110, "local", "helpdesk");
    }

    return true;
}
