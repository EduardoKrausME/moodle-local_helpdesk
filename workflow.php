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
 * Helpdesk workflow administration.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . "/../../config.php");

require_login(null, false);
$id = required_param("id", PARAM_INT);
$item = \local_helpdesk\model\ticket::get_by_id($id);
if (!$item) {
    throw new moodle_exception("ticketnotfound", "local_helpdesk");
}
$context = \local_helpdesk\access::ticket_context($item);
if (!$context || !\local_helpdesk\access::can_view_ticket($item, $context)) {
    throw new required_capability_exception($context ?? context_system::instance(), "local/helpdesk:view", "nopermissions", "");
}
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url("/local/helpdesk/workflow.php", [
    "id" => $item->get_idkey(), "central" => \local_helpdesk\local\central_return::request(),
]));
$PAGE->set_title(get_string("workflowtitle", "local_helpdesk"));
$PAGE->set_heading(get_string("workflowtitle", "local_helpdesk"));
(new \local_helpdesk\local\workflow_page())->display($item);
