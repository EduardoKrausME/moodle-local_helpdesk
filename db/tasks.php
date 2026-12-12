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
 * task file
 *
 * @package   local_helpdesk
 * @copyright 2017 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$tasks = [
    [
        "classname" => "\\local_helpdesk\\task\\satisfaction_invites",
        "blocking" => 0,
        "minute" => "*",
        "hour" => "*",
        "day" => "*",
        "dayofweek" => "*",
        "month" => "*",
    ],
    [
        "classname" => "\\local_helpdesk\\task\\run_automations",
        "blocking" => 0,
        "minute" => "*",
        "hour" => "*",
        "day" => "*",
        "dayofweek" => "*",
        "month" => "*",
    ],
    [
        "classname" => "\\local_helpdesk\\task\\purge_batches",
        "blocking" => 0,
        "minute" => "R",
        "hour" => "*",
        "day" => "*",
        "dayofweek" => "*",
        "month" => "*",
    ],
    [
        "classname" => "\\local_helpdesk\\task\\close_tickets",
        "blocking" => 1,
        "minute" => "0",
        "hour" => "0",
        "day" => "*",
        "dayofweek" => "*",
        "month" => "*",
    ],
    [
        "classname" => "\\local_helpdesk\\task\\response_tickets",
        "blocking" => 1,
        "minute" => "0",
        "hour" => "0",
        "day" => "*",
        "dayofweek" => "*",
        "month" => "*",
    ],
];
