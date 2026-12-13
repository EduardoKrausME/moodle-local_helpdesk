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
 * access file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$capabilities = [
    "local/helpdesk:view" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "archetypes" => [
            "user" => CAP_ALLOW,
            "student" => CAP_ALLOW,
        ],
    ],
    "local/helpdesk:viewall" => [
        "captype" => "read",
        "contextlevel" => CONTEXT_SYSTEM,
        "archetypes" => [],
    ],
    "local/helpdesk:ticketmanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "archetypes" => [
            "teacher" => CAP_ALLOW,
            "editingteacher" => CAP_ALLOW,
            "coursecreator" => CAP_ALLOW,
            "manager" => CAP_ALLOW,
        ],
    ],
    "local/helpdesk:categorymanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "archetypes" => [
            "editingteacher" => CAP_ALLOW,
            "coursecreator" => CAP_ALLOW,
            "manager" => CAP_ALLOW,
        ],
    ],
    "local/helpdesk:ticketassist" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "archetypes" => [],
    ],
    "local/helpdesk:ticketrelate" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "archetypes" => [],
    ],
    "local/helpdesk:ticketmerge" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "archetypes" => [],
    ],
    "local/helpdesk:viewsatisfaction" => [
        "captype" => "read",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "archetypes" => [],
    ],
    "local/helpdesk:automationmanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL | RISK_DATALOSS,
        "archetypes" => [],
    ],
    "local/helpdesk:cannedmanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "archetypes" => [],
    ],
    "local/helpdesk:viewinternalnotes" => [
        "captype" => "read",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "archetypes" => [],
    ],
    "local/helpdesk:addinternalnotes" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL | RISK_XSS,
        "archetypes" => [],
    ],
    "local/helpdesk:agentmanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL | RISK_DATALOSS,
        "archetypes" => [],
    ],
    "local/helpdesk:reportall" => [
        "captype" => "read",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL,
        "clonepermissionsfrom" => "local/helpdesk:ticketmanage",
        "archetypes" => [],
    ],
    "local/helpdesk:teammanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_PERSONAL | RISK_DATALOSS,
        "archetypes" => [],
    ],
    "local/helpdesk:departmentmanage" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "riskbitmask" => RISK_DATALOSS,
        "archetypes" => [],
    ],
    "local/helpdesk:categorydelete" => [
        "captype" => "write",
        "contextlevel" => CONTEXT_SYSTEM,
        "archetypes" => [
            "editingteacher" => CAP_ALLOW,
            "coursecreator" => CAP_ALLOW,
            "manager" => CAP_ALLOW,
        ],
    ],
];
