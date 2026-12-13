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
 * Ticket relationship administration.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . "/../../config.php");

require_login(null, false);
$id = required_param("id", PARAM_INT);
$record = $DB->get_record("local_helpdesk_ticket", ["idkey" => $id]);
if (!$record) {
    throw new moodle_exception("relationshipunavailable", "local_helpdesk");
}
$item = new \local_helpdesk\model\ticket($record);
\local_helpdesk\local\relationship_policy::require_manage($item);
$PAGE->set_context(\local_helpdesk\access::ticket_context($item));
$PAGE->set_url(\local_helpdesk\local\relationship_page::url($item, \local_helpdesk\local\central_return::request()));
$PAGE->set_title(get_string("relationships", "local_helpdesk"));
$PAGE->set_heading(get_string("relationships", "local_helpdesk"));
(new \local_helpdesk\local\relationship_page())->display($item);
