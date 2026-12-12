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
 * Read configured Moodle user profile fields without copying their values.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Request-scoped profile field presentation and filtering.
 */
final class profile_fields {
    /** @var array Configured field definitions. */
    private array $fields = [];

    /** @var array Profile values already loaded in this request. */
    private array $values = [];

    /**
     * Load the selected definitions, ignoring fields removed from Moodle.
     */
    public function __construct() {
        global $CFG;

        require_once($CFG->dirroot . "/user/profile/lib.php");
        $selected = array_filter(array_map("intval", explode(",", (string)get_config("local_helpdesk", "profilefields"))));
        if (!$selected) {
            return;
        }
        foreach (profile_get_custom_fields() as $id => $field) {
            if (in_array((int)$id, $selected, true)) {
                $this->fields[$id] = $field;
            }
        }
    }

    /**
     * List Moodle profile fields for the administrator's multiselect.
     *
     * @return array
     */
    public static function choices(): array {
        global $CFG;

        require_once($CFG->dirroot . "/user/profile/lib.php");
        $choices = [];
        foreach (profile_get_custom_fields() as $id => $field) {
            $choices[$id] = format_string($field->name);
        }
        return $choices;
    }

    /**
     * Return configured column headings.
     *
     * @return array
     */
    public function headings(): array {
        $headings = [];
        foreach ($this->fields as $id => $field) {
            $headings[$id] = ["id" => $id, "label" => format_string($field->name, true, ["escape" => false])];
        }
        return $headings;
    }

    /**
     * Retrieve only values visible to the current viewer via Moodle's native API.
     *
     * @param int $userid Profile owner.
     * @return array
     */
    public function for_user(int $userid): array {
        global $DB;

        if (!$this->fields || $userid <= 0) {
            return [];
        }
        if (array_key_exists($userid, $this->values)) {
            return $this->values[$userid];
        }
        $this->values[$userid] = [];
        if (!$DB->record_exists("user", ["id" => $userid, "deleted" => 0])) {
            return [];
        }
        foreach (profile_get_user_fields_with_data($userid) as $field) {
            $id = (int)$field->fieldid;
            if (!isset($this->fields[$id]) || !$field->is_visible() || $field->is_empty()) {
                continue;
            }
            $value = trim(html_entity_decode(strip_tags($field->display_data()), ENT_QUOTES | ENT_HTML5, "UTF-8"));
            if ($value === "") {
                continue;
            }
            $this->values[$userid][$id] = [
                "label" => $field->display_name(false),
                "value" => $value,
                "filterkey" => $this->fields[$id]->datatype === "menu" ? hash("sha256", $value) : "",
            ];
        }
        return $this->values[$userid];
    }

    /**
     * Whether dropdown facets require data from more than the current page.
     *
     * @return bool
     */
    public function has_menu(): bool {
        foreach ($this->fields as $field) {
            if ($field->datatype === "menu") {
                return true;
            }
        }
        return false;
    }

    /**
     * Resolve configured native fields in batches for authorised profile owners.
     *
     * @param array $userids Authorised profile owner IDs.
     * @return void
     */
    public function preload(array $userids): void {
        global $DB;
        if (!$this->fields) {
            return;
        }
        $ids = array_values(array_diff(array_unique(array_map("intval", $userids)), array_keys($this->values)));
        $defs = $DB->get_records_list("user_info_field", "id", array_keys($this->fields));
        if (!$defs) {
            return;
        }
        foreach (array_chunk($ids, 200) as $chunk) {
            $users = $DB->get_records_list("user", "id", $chunk, "", "id, deleted");
            [$insql, $params] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, "pfu");
            [$fieldsql, $fieldparams] = $DB->get_in_or_equal(array_keys($defs), SQL_PARAMS_NAMED, "pff");
            $rows = $DB->get_records_select("user_info_data", "userid {$insql} AND fieldid {$fieldsql}",
                $params + $fieldparams, "", "id, userid, fieldid, data, dataformat");
            $byuser = [];
            foreach ($rows as $row) {
                $byuser[$row->userid][$row->fieldid] = $row;
            }
            foreach ($chunk as $userid) {
                $this->values[$userid] = [];
                if (!isset($users[$userid]) || $users[$userid]->deleted) {
                    continue;
                }
                foreach ($defs as $id => $def) {
                    $record = clone $def;
                    $data = $byuser[$userid][$id] ?? null;
                    $record->hasuserdata = (bool)$data;
                    $record->data = $data->data ?? null;
                    $record->dataformat = $data->dataformat ?? FORMAT_MOODLE;
                    $field = profile_get_user_field($record->datatype, (int)$id, $userid, $record);
                    if (!$field->is_visible() || $field->is_empty()) {
                        continue;
                    }
                    $value = trim(html_entity_decode(strip_tags($field->display_data()), ENT_QUOTES | ENT_HTML5, "UTF-8"));
                    if ($value !== "") {
                        $this->values[$userid][$id] = [
                            "label" => $field->display_name(false), "value" => $value,
                            "filterkey" => $record->datatype === "menu" ? hash("sha256", $value) : "",
                        ];
                    }
                }
            }
        }
    }

    /**
     * Ticket owners and authorised support agents can see permitted profile values.
     *
     * @param ticket $ticket Ticket.
     * @return array
     */
    public function for_ticket(ticket $ticket): array {
        global $USER;

        $context = $ticket->get_courseid()
            ? \context_course::instance($ticket->get_courseid(), IGNORE_MISSING)
            : \context_system::instance();
        if (!$context) {
            return [];
        }
        if ((int)$ticket->get_userid() !== (int)$USER->id
                && !\local_helpdesk\access::can_manage_ticket($ticket, $context)) {
            return [];
        }
        if (!\local_helpdesk\access::can_view_ticket($ticket, $context)) {
            return [];
        }
        return $this->for_user((int)$ticket->get_userid());
    }

    /**
     * Align visible values with the configured columns.
     *
     * @param array $values Visible field values.
     * @return array
     */
    public function columns(array $values): array {
        $columns = [];
        foreach ($this->fields as $id => $field) {
            $columns[] = ["value" => $values[$id]["value"] ?? ""];
        }
        return $columns;
    }

    /**
     * Build dropdown filters from values already visible in the ticket list.
     *
     * @param array $rows Visible values by ticket.
     * @param array $selected Requested filter keys.
     * @return array
     */
    public function filters(array $rows, array $selected): array {
        $filters = [];
        foreach ($this->headings() as $id => $heading) {
            if ($this->fields[$id]->datatype !== "menu") {
                continue;
            }
            $options = [];
            foreach ($rows as $values) {
                if (!empty($values[$id]["filterkey"])) {
                    $key = $values[$id]["filterkey"];
                    $options[$key] = [
                        "key" => $key,
                        "label" => $values[$id]["value"],
                        "selected" => ($selected[$id] ?? "") === $key,
                    ];
                }
            }
            uasort($options, static fn($a, $b) => strnatcasecmp($a["label"], $b["label"]));
            if ($options || !empty($selected[$id])) {
                $missing = !empty($selected[$id]) && !isset($options[$selected[$id]]);
                $filters[] = $heading + ["options" => array_values($options),
                    "missing" => $missing, "missingkey" => $missing ? $selected[$id] : ""];
            }
        }
        return $filters;
    }

    /**
     * Test a row against configured menu filters; unknown fields are ignored.
     *
     * @param array $values Visible profile values.
     * @param array $selected Requested filter keys.
     * @return bool
     */
    public function matches(array $values, array $selected): bool {
        foreach ($selected as $id => $key) {
            if ($key === "" || !isset($this->fields[$id]) || $this->fields[$id]->datatype !== "menu") {
                continue;
            }
            if (($values[$id]["filterkey"] ?? "") !== $key) {
                return false;
            }
        }
        return true;
    }
}
