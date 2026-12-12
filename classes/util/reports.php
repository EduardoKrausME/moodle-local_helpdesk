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
 * reports files
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\util;

use dml_exception;

/**
 * Class reports
 *
 * @package local_helpdesk\util
 */
class reports {
    /**
     * Function check_instaled
     *
     * @throws dml_exception
     */
    public static function check_instaled() {
        global $DB;

        if (!$DB->record_exists("local_kopere_bi_cat", ["refkey" => "local_helpdesk"])) {
            self::install();
        }
    }

    /**
     * Function install
     * @throws \Exception
     */
    public static function install() {
        global $CFG;

        if (!self::has_page_access()) {
            // Old BI versions cannot enforce a page-specific permission.
            return;
        }

        // Install reports pages.
        $pagefiles = glob("{$CFG->dirroot}/local/helpdesk/db/files/page-*.json");
        foreach ($pagefiles as $pagefile) {
            // phpcs:disable Generic.CodeAnalysis.EmptyStatement.DetectedCatch
            try {
                \local_kopere_bi\install\reports::from_file($pagefile, true);
            } catch (dml_exception $e) {
                // Missing report dependencies must not prevent Helpdesk installation.
            }
            // phpcs:enable Generic.CodeAnalysis.EmptyStatement.DetectedCatch
        }
        self::protect_existing();
    }

    /**
     * Install only the new satisfaction report without replacing existing pages.
     *
     * @return void
     */
    public static function install_satisfaction(): void {
        global $CFG, $DB;
        if (self::has_page_access() && !$DB->record_exists_sql(
                "SELECT p.id FROM {local_kopere_bi_page} p JOIN {local_kopere_bi_cat} c ON c.id = p.cat_id
                  WHERE c.refkey = :category AND p.refkey = :page",
                ["category" => "local_helpdesk", "page" => "satisfaction_reports"])) {
            \local_kopere_bi\install\reports::from_file(
                $CFG->dirroot . "/local/helpdesk/db/files/page-satisfaction_reports.json", true
            );
            self::protect_existing();
        }
    }

    /**
     * Verify native BI page authorisation support.
     *
     * @return bool
     */
    public static function has_page_access(): bool {
        global $DB;
        $manager = $DB->get_manager();
        return class_exists(\local_kopere_bi\page_access::class)
            && $manager->table_exists(new \xmldb_table("local_kopere_bi_page"))
            && $manager->field_exists(new \xmldb_table("local_kopere_bi_page"), new \xmldb_field("capability"));
    }

    /**
     * Protect existing Helpdesk reports without overwriting custom page restrictions or SQL.
     *
     * @return void
     */
    public static function protect_existing(): void {
        global $DB;
        if (!self::has_page_access()) {
            return;
        }
        $catid = $DB->get_field("local_kopere_bi_cat", "id", ["refkey" => "local_helpdesk"]);
        if (!$catid) {
            return;
        }
        $pages = $DB->get_records("local_kopere_bi_page", ["cat_id" => $catid], "", "id, capability");
        foreach ($pages as $page) {
            if (trim((string)$page->capability) === "") {
                $DB->set_field("local_kopere_bi_page", "capability", "local/helpdesk:reportall", ["id" => $page->id]);
            }
        }
    }

    /**
     * Update the bundled legacy agent report without replacing customised SQL or other report fields.
     *
     * @return void
     */
    public static function exclude_internal_notes(): void {
        global $DB, $CFG;
        if (!self::has_page_access()) {
            return;
        }
        $definition = json_decode(file_get_contents($CFG->dirroot . "/local/helpdesk/db/files/page-assignment_reports.json"));
        $sql = $definition->blocks[0]->elements[0]->commandsql;
        $legacy = str_replace("WHERE r.type IN ('message', 'status', 'info')\r\n", "", $sql);
        $records = $DB->get_records_sql(
            "SELECT e.id, e.commandsql
               FROM {local_kopere_bi_element} e
               JOIN {local_kopere_bi_block} b ON b.id = e.block_id
               JOIN {local_kopere_bi_page} p ON p.id = b.page_id
               JOIN {local_kopere_bi_cat} c ON c.id = p.cat_id
              WHERE c.refkey = :category AND p.refkey = :page AND e.refkey = :element",
            ["category" => "local_helpdesk", "page" => "assignment_reports", "element" => "tickets_by_agent"]
        );
        foreach ($records as $record) {
            $normalise = static fn($value) => trim(preg_replace("/\s+/", " ", $value));
            $variants = [
                [$legacy, $sql],
                [str_replace("mdl_", $CFG->prefix, $legacy), str_replace("mdl_", $CFG->prefix, $sql)],
                [str_replace(["mdl_local_helpdesk_response", "mdl_user"], ["{local_helpdesk_response}", "{user}"], $legacy),
                    str_replace(["mdl_local_helpdesk_response", "mdl_user"], ["{local_helpdesk_response}", "{user}"], $sql)],
            ];
            foreach ($variants as [$before, $after]) {
                if ($normalise($record->commandsql) === $normalise($before)) {
                    $DB->set_field("local_kopere_bi_element", "commandsql", $after, ["id" => $record->id]);
                    break;
                }
            }
        }
    }

    /**
     * Fail closed if a persisted BI query references the response table without the reviewed public predicate.
     *
     * Do not rewrite arbitrary administrator-defined SQL. Database administrators and users allowed to
     * define arbitrary SQL remain trusted and must not create reports exposing private data.
     *
     * @return void
     */
    public static function require_safe_note_reports(): void {
        global $DB, $CFG;
        if (!$DB->get_manager()->table_exists(new \xmldb_table("local_kopere_bi_element"))) {
            return;
        }
        $definition = json_decode(file_get_contents($CFG->dirroot . "/local/helpdesk/db/files/page-assignment_reports.json"));
        $canonical = $definition->blocks[0]->elements[0]->commandsql;
        $normalise = static fn($value) => trim(preg_replace("/\s+/", " ", $value));
        $allowed = [
            $normalise($canonical),
            $normalise(str_replace("mdl_", $CFG->prefix, $canonical)),
            $normalise(str_replace(["mdl_local_helpdesk_response", "mdl_user"],
                ["{local_helpdesk_response}", "{user}"], $canonical)),
        ];
        $where = $DB->sql_like("commandsql", ":responses", false);
        $records = $DB->get_recordset_select("local_kopere_bi_element", $where,
            ["responses" => "%" . $DB->sql_like_escape("local_helpdesk_response") . "%"], "", "id, commandsql");
        try {
            foreach ($records as $record) {
                if (!in_array($normalise($record->commandsql), $allowed, true)) {
                    throw new \moodle_exception("internalnotebireview", "local_helpdesk");
                }
            }
        } finally {
            $records->close();
        }
    }

    /**
     * Refuse scoped role activation if the user's independent BI access may bypass the report restriction.
     *
     * @param int $userid User to activate.
     * @return void
     */
    public static function require_safe_scope(int $userid): void {
        global $DB;
        $context = \context_system::instance();
        if (!$DB->get_manager()->table_exists(new \xmldb_table("local_kopere_bi_page"))) {
            return;
        }
        if (!has_capability("local/kopere_bi:view", $context, $userid)
                && !has_capability("local/kopere_bi:manage", $context, $userid)) {
            return;
        }
        if (!self::has_page_access()) {
            throw new \moodle_exception("staffbiupgrade", "local_helpdesk");
        }
        self::protect_existing();
        $catid = $DB->get_field("local_kopere_bi_cat", "id", ["refkey" => "local_helpdesk"]);
        if ($catid) {
            $pages = $DB->get_records("local_kopere_bi_page", ["cat_id" => $catid], "", "id, capability");
            foreach ($pages as $page) {
                if (!in_array($page->capability, ["local/helpdesk:reportall", "local/helpdesk:ticketmanage"], true)) {
                    throw new \moodle_exception("staffbireview", "local_helpdesk");
                }
            }
        }
    }

}
