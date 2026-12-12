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
 * Native Moodle selector for team candidates.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\form;

use local_helpdesk\local\team_service;
use user_selector_base;

defined("MOODLE_INTERNAL") || die();

require_once("{$CFG->dirroot}/user/selector/lib.php");

/**
 * Search eligible Moodle users with the native selector and its AJAX support.
 */
final class team_candidate_selector extends user_selector_base {
    /** @var int Team ID. */
    protected $teamid;

    /**
     * Set selector options.
     *
     * @param string $name Form field name.
     * @param array $options Selector options.
     */
    public function __construct($name, $options) {
        $this->teamid = (int)$options["teamid"];
        $options["includecustomfields"] = true;
        parent::__construct($name, $options);
    }

    /**
     * Find eligible users, including validation of submitted selections.
     *
     * @param string $search Search string.
     * @return array
     */
    public function find_users($search) {
        global $DB;
        $team = (new team_service())->get($this->teamid);
        if (!$team->active || !$team->departmentactive) {
            return [];
        }
        [$where, $params] = $this->search_sql($search, "u");
        $params = array_merge($params, $this->userfieldsparams, ["teamid" => $this->teamid]);
        $from = " FROM {user} u
                  LEFT JOIN {local_helpdesk_team_user} m ON m.userid = u.id AND m.teamid = :teamid AND m.active = 1
                  {$this->userfieldsjoin}
                 WHERE m.id IS NULL AND u.suspended = 0 AND {$where}";
        if (!$this->is_validating()) {
            $count = $DB->count_records_sql("SELECT COUNT(1)" . $from, $params);
            if ($count > $this->maxusersperpage) {
                return $this->too_many_results($search, $count);
            }
        }
        [$sort, $sortparams] = users_order_by_sql("u", $search, $this->accesscontext, $this->userfieldsmappings);
        $users = $DB->get_records_sql("SELECT u.id, {$this->userfieldsselects}" . $from . " ORDER BY " . $sort,
            array_merge($params, $sortparams));
        return $users ? [get_string("teammembers", "local_helpdesk") => $users] : [];
    }

    /**
     * Persist the trusted options for native AJAX requests.
     *
     * @return array
     */
    protected function get_options() {
        $options = parent::get_options();
        $options["teamid"] = $this->teamid;
        $options["file"] = "local/helpdesk/classes/form/team_candidate_selector.php";
        return $options;
    }
}
