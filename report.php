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
 * Report file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_helpdesk\util\reports;

require_once("../../config.php");

require_login();
$context = context_system::instance();
require_capability("local/helpdesk:reportall", $context);
require_capability("local/kopere_bi:view", $context);
if (!reports::has_page_access()) {
    throw new moodle_exception("staffbiupgrade", "local_helpdesk");
}
reports::check_instaled();
reports::protect_existing();

$surl = new moodle_url("/local/kopere_bi/index.php", ["classname" => "dashboard", "method" => "start"]);
redirect($surl);
