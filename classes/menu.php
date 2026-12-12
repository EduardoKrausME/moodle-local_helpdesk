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
 * Kopere Dashboard menu integration.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk;

use context;
use local_kopere_dashboard\api\subplugin_manager;
use moodle_url;

/**
 * Support menu definition for Kopere Dashboard.
 */
class menu {
    /**
     * Return menu entries for authorised Helpdesk support staff.
     *
     * @param context $context Dashboard context.
     * @return array
     */
    public static function get_definition(context $context): array {
        $canmanage = access::can_manage_all($context);
        $canscoped = access::has_scoped_access($context);
        $canview = access::can_view_all($context) || $canscoped;
        $candepartment = has_capability("local/helpdesk:departmentmanage", \context_system::instance());
        $canteam = has_capability("local/helpdesk:teammanage", \context_system::instance());
        $canagent = has_capability("local/helpdesk:agentmanage", \context_system::instance());
        if (!$canview && !$candepartment && !$canteam && !$canagent) {
            return [];
        }

        $children = $canview ? [
            [
                "title" => get_string("tickets", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/index.php"),
                "activeurls" => [
                    new moodle_url("/local/helpdesk/index.php"),
                    new moodle_url("/local/helpdesk/ticket.php"),
                ],
                "icon" => "confirmation_number",
            ],
        ] : [];
        if ($canmanage || $canscoped) {
            $children[] = [
                "title" => get_string("cannedresponses", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/canned.php"),
                "icon" => "description",
            ];
        }
        if ($canmanage && has_capability("local/helpdesk:automationmanage", \context_system::instance())) {
            $children[] = [
                "title" => get_string("automations", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/automations.php"),
                "icon" => "settings",
                "capability" => "local/helpdesk:automationmanage",
            ];
        }
        if ($canview && has_capability("moodle/site:config", $context)) {
            $children[] = [
                "title" => get_string("categories", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/categories.php"),
                "icon" => "category",
                "capability" => "moodle/site:config",
            ];
        }

        if ($candepartment) {
            $children[] = [
                "title" => get_string("departments", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/departments.php"),
                "icon" => "business",
                "capability" => "local/helpdesk:departmentmanage",
            ];
        }

        if ($canteam) {
            $children[] = [
                "title" => get_string("teams", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/teams.php"),
                "icon" => "groups",
                "capability" => "local/helpdesk:teammanage",
            ];
        }

        if ($canagent) {
            $children[] = [
                "title" => get_string("agents", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/agents.php"),
                "icon" => "support_agent",
                "capability" => "local/helpdesk:agentmanage",
            ];
        }

        if (has_capability("local/helpdesk:reportall", $context) && has_capability("local/kopere_bi:view", $context)) {
            $children[] = [
                "title" => get_string("report_general_reports_page_title", "local_helpdesk"),
                "url" => new moodle_url("/local/helpdesk/report.php"),
                "icon" => "bar_chart",
                "capability" => "local/kopere_bi:view",
            ];
        }

        $rootcap = "local/helpdesk:agentmanage";
        $rooturl = "/local/helpdesk/agents.php";
        if ($canview) {
            $rooturl = "/local/helpdesk/index.php";
            $rootcap = $canmanage ? "local/helpdesk:ticketmanage"
                : ($canscoped ? "local/helpdesk:ticketassist" : "local/helpdesk:viewall");
        } else if ($candepartment) {
            $rooturl = "/local/helpdesk/departments.php";
            $rootcap = "local/helpdesk:departmentmanage";
        } else if ($canteam) {
            $rooturl = "/local/helpdesk/teams.php";
            $rootcap = "local/helpdesk:teammanage";
        }

        return [
            "category" => subplugin_manager::CAT_TOOLS,
            "items" => [
                [
                    "title" => get_string("pluginname", "local_helpdesk"),
                    "url" => new moodle_url($rooturl),
                    "activeurls" => [
                        new moodle_url("/local/helpdesk/index.php"),
                        new moodle_url("/local/helpdesk/ticket.php"),
                        new moodle_url("/local/helpdesk/categories.php"),
                        new moodle_url("/local/helpdesk/departments.php"),
                        new moodle_url("/local/helpdesk/teams.php"),
                        new moodle_url("/local/helpdesk/agents.php"),
                    ],
                    "icon" => "support_agent",
                    "capability" => $rootcap,
                    "children" => $children,
                ],
            ],
        ];
    }
}
