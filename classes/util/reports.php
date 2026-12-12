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
