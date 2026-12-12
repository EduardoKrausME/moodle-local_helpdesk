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
 * Native canned response editor.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\form;

use local_helpdesk\local\response_variables;

/**
 * Edit plain-text templates with an explicit sharing scope.
 */
final class canned_response_form extends \moodleform {
    /**
     * Form definition.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement("hidden", "action", "edit");
        $mform->setType("action", PARAM_ALPHA);
        $mform->addElement("hidden", "id");
        $mform->setType("id", PARAM_INT);
        $mform->addElement("hidden", "expected");
        $mform->setType("expected", PARAM_ALPHANUM);
        $mform->setDefault("expected", "");
        $mform->addElement("text", "name", get_string("cannedname", "local_helpdesk"), ["maxlength" => 100]);
        $mform->setType("name", PARAM_TEXT);
        $mform->addRule("name", null, "required");
        $scopes = ["personal" => get_string("cannedscope_personal", "local_helpdesk")];
        if ($this->_customdata["teams"]) {
            $scopes["team"] = get_string("cannedscope_team", "local_helpdesk");
        }
        if ($this->_customdata["global"]) {
            $scopes["global"] = get_string("cannedscope_global", "local_helpdesk");
        }
        $mform->addElement("select", "scope", get_string("cannedscope", "local_helpdesk"), $scopes);
        $teams = [0 => get_string("workflowunassigned", "local_helpdesk")];
        foreach ($this->_customdata["teams"] as $team) {
            $teams[$team->id] = $team->name;
        }
        $mform->addElement("select", "teamid", get_string("teamname", "local_helpdesk"), $teams);
        $mform->setType("teamid", PARAM_INT);
        $mform->addElement("textarea", "body", get_string("cannedbody", "local_helpdesk"), ["rows" => 8]);
        $mform->setType("body", PARAM_RAW);
        $mform->addRule("body", null, "required");
        $mform->addHelpButton("body", "cannedbody", "local_helpdesk");
        $this->add_action_buttons();
    }

    /**
     * Validate the text variable syntax.
     *
     * @param array $data Submitted values.
     * @param array $files Files.
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        try {
            response_variables::validate($data["body"]);
        } catch (\moodle_exception $error) {
            $errors["body"] = get_string("cannedinvalidvariable", "local_helpdesk");
        }
        if (($data["scope"] === "team") !== ((int)$data["teamid"] > 0)) {
            $errors["teamid"] = get_string("cannedinvalid", "local_helpdesk");
        }
        return $errors;
    }
}
