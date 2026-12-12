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
 * Explicit native role activation and legacy migration.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use local_helpdesk\access;
use local_helpdesk\util\reports;
use moodle_exception;

/**
 * Own only the scoped role created by this plugin.
 */
final class staff_roles {
    /**
     * Require native role administration by a site administrator.
     *
     * @return void
     */
    private static function require_admin(): void {
        if (!is_siteadmin()) {
            throw new \required_capability_exception(context_system::instance(), "moodle/role:assign", "nopermissions", "");
        }
    }

    /**
     * Find or create the plugin-owned scoped role.
     *
     * @return int
     */
    private static function scoped_role(): int {
        global $DB;
        $roleid = (int)get_config("local_helpdesk", "scopedroleid");
        if ($roleid && $DB->record_exists("role", ["id" => $roleid])) {
            $caps = $DB->get_records("role_capabilities", ["roleid" => $roleid]);
            if (count($caps) !== 1) {
                throw new moodle_exception("staffrolecustomised", "local_helpdesk");
            }
            $cap = reset($caps);
            if ($cap->capability !== "local/helpdesk:ticketassist" || (int)$cap->permission !== CAP_ALLOW
                    || (int)$cap->contextid !== (int)context_system::instance()->id) {
                throw new moodle_exception("staffrolecustomised", "local_helpdesk");
            }
            return $roleid;
        }
        $shortname = "helpdesk_scoped";
        for ($suffix = 1; $DB->record_exists("role", ["shortname" => $shortname]); $suffix++) {
            $shortname = "helpdesk_scoped_{$suffix}";
        }
        $roleid = create_role(get_string("staffscopedrole", "local_helpdesk"), $shortname,
            get_string("staffscopeddescription", "local_helpdesk"));
        set_role_contextlevels($roleid, [CONTEXT_SYSTEM]);
        assign_capability("local/helpdesk:ticketassist", CAP_ALLOW, $roleid, context_system::instance()->id);
        set_config("scopedroleid", $roleid, "local_helpdesk");
        return (int)$roleid;
    }

    /**
     * Grant or remove only the native role assignment owned by the plugin.
     *
     * @param int $userid User ID.
     * @param bool $active Desired grant.
     * @return void
     */
    public static function set_active(int $userid, bool $active): void {
        global $DB;
        self::require_admin();
        if ($active) {
            if (!access::eligible($userid)) {
                throw new moodle_exception("teaminvaliduser", "local_helpdesk");
            }
            reports::require_safe_scope($userid);
            role_assign(self::scoped_role(), $userid, context_system::instance()->id, "local_helpdesk", 0);
        } else {
            $roleid = (int)get_config("local_helpdesk", "scopedroleid");
            if ($roleid && $DB->record_exists("role", ["id" => $roleid])) {
                role_unassign($roleid, $userid, context_system::instance()->id, "local_helpdesk", 0);
            }
        }
    }

    /**
     * Detect the managed assignment independently of other native permissions.
     *
     * @param int $userid User ID.
     * @return bool
     */
    public static function owns_assignment(int $userid): bool {
        global $DB;
        $roleid = (int)get_config("local_helpdesk", "scopedroleid");
        return $roleid > 0 && $DB->record_exists("role_assignments", [
            "roleid" => $roleid, "userid" => $userid, "contextid" => context_system::instance()->id,
            "component" => "local_helpdesk", "itemid" => 0,
        ]);
    }

    /**
     * Review exact legacy assignments and the new category scope.
     *
     * @param int $userid User ID.
     * @return array
     */
    public static function preview(int $userid): array {
        global $DB;
        $roleid = $DB->get_field("role", "id", ["shortname" => "helpdesk"]);
        $assignments = [];
        $legacy = $DB->get_records("local_helpdesk_category_user", ["userid" => $userid], "id", "id, categoryid");
        $categories = staff_scope::category_ids($userid);
        sort($categories);
        $safe = !empty($legacy) && !array_diff(array_column($legacy, "categoryid"), $categories);
        $caps = [];
        if ($roleid) {
            $caps = $DB->get_records("role_capabilities", ["roleid" => $roleid], "id");
            $safe = $safe && !empty($caps);
            foreach ($caps as $cap) {
                if ((int)$cap->contextid !== (int)context_system::instance()->id || (int)$cap->permission !== CAP_ALLOW
                        || !in_array($cap->capability, [
                            "local/helpdesk:ticketmanage", "local/kopere_dashboard:view", "local/helpdesk:reportall",
                        ], true)) {
                    $safe = false;
                }
            }
            $safe = $safe && in_array("local/helpdesk:ticketmanage", array_column($caps, "capability"), true);
            $assignments = $DB->get_records_select("role_assignments",
                "roleid = :roleid AND userid = :userid AND contextid = :contextid AND itemid = 0
                     AND (component = :manual OR component = :owned)",
                ["roleid" => $roleid, "userid" => $userid, "contextid" => context_system::instance()->id,
                    "manual" => "", "owned" => "local_helpdesk"], "id");
        }
        return [
            "assignments" => array_values($assignments), "categories" => $categories,
            "safe" => $safe && !empty($assignments) && access::eligible($userid) && !is_siteadmin($userid),
            "fingerprint" => hash("sha256", serialize([$assignments, $legacy, $categories, $roleid, $caps])),
        ];
    }

    /**
     * Migrate only explicitly reviewed assignments, preserving unrelated roles.
     *
     * @param int $userid User ID.
     * @param string $expected Preview fingerprint.
     * @return void
     */
    public static function migrate(int $userid, string $expected): void {
        self::require_admin();
        $preview = self::preview($userid);
        if (!$preview["safe"] || !hash_equals($preview["fingerprint"], $expected)) {
            throw new moodle_exception("staffmigrationblocked", "local_helpdesk");
        }
        self::set_active($userid, true);
        foreach ($preview["assignments"] as $assignment) {
            role_unassign($assignment->roleid, $userid, $assignment->contextid, $assignment->component, 0);
        }
    }
}
