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
 * Native form for a private note.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\form;

/**
 * Separate submission and draft area for internal notes.
 */
final class internal_note_form extends \moodleform {
    /**
     * Define the note form.
     *
     * @return void
     */
    protected function definition() {
        $mform = $this->_form;
        $mform->addElement("hidden", "id");
        $mform->setType("id", PARAM_INT);
        $mform->addElement("hidden", "central");
        $mform->setType("central", PARAM_RAW_TRIMMED);
        $mform->addElement("hidden", "action", "internalnote");
        $mform->setType("action", PARAM_ALPHA);
        $mform->addElement("editor", "notemessage", get_string("internalnote", "local_helpdesk"), null,
            ["maxfiles" => 0, "maxbytes" => 0]);
        $mform->setType("notemessage", PARAM_RAW);
        $mform->addRule("notemessage", null, "required");
        $mform->addElement("filemanager", "noteattachment", get_string("internalnoteattachment", "local_helpdesk"), null,
            ["maxfiles" => 5, "subdirs" => 0, "accepted_types" => "*", "maxbytes" => 0]);
        $buttons = [
            $mform->createElement("submit", "notesubmit", get_string("internalnoteadd", "local_helpdesk")),
            $mform->createElement("cancel", "notecancel", get_string("cancel")),
        ];
        $mform->addGroup($buttons, "notebuttons", "", [" "], false);
        $mform->closeHeaderBefore("notebuttons");
    }

    /**
     * Validate nonempty cleaned content.
     *
     * @param array $data Form values.
     * @param array $files Files.
     * @return array
     */
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        if (trim(html_to_text(clean_param($data["notemessage"]["text"] ?? "", PARAM_CLEANHTML))) === "") {
            $errors["notemessage"] = get_string("internalnoteempty", "local_helpdesk");
        }
        return $errors;
    }
}
