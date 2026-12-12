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
 * Department administration and category associations.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use core\lock\lock_config;
use core_text;
use moodle_exception;
use stdClass;

/**
 * Administrative department operations; department membership is not ticket access control.
 */
final class department_service {
    /**
     * Require the independent global administrative capability.
     *
     * @return void
     */
    public static function require_manage(): void {
        require_capability("local/helpdesk:departmentmanage", context_system::instance());
    }

    /**
     * Get a department for an authorised administrator.
     *
     * @param int $id Department ID.
     * @return stdClass
     */
    public function get(int $id): stdClass {
        global $DB;
        self::require_manage();
        return $DB->get_record("local_helpdesk_department", ["id" => $id], "*", MUST_EXIST);
    }

    /**
     * Get a deterministic fingerprint for stale edits, including same-second updates.
     *
     * @param stdClass $record Department record.
     * @return string
     */
    public function fingerprint(stdClass $record): string {
        return hash("sha256", serialize([
            (int)$record->id, $record->name, $record->description, (int)$record->active,
            (int)$record->sortorder, (int)$record->timemodified,
        ]));
    }

    /**
     * List departments or categories, with bounded database pagination.
     *
     * @param string $search Name search.
     * @param int $page Zero-based page.
     * @param bool $categories List categories instead of departments.
     * @return array
     */
    public function listing(string $search, int $page, bool $categories = false): array {
        global $DB;
        self::require_manage();
        $table = $categories ? "local_helpdesk_category" : "local_helpdesk_department";
        $params = [];
        $where = "";
        if ($search !== "") {
            $where = " WHERE " . $DB->sql_like("a.name", ":search", false);
            $params["search"] = "%" . $DB->sql_like_escape($search) . "%";
        }
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {{$table}} a" . $where, $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / 25) - 1));
        if ($categories) {
            $sql = "SELECT a.id, a.name, a.departmentid, d.name AS departmentname
                      FROM {local_helpdesk_category} a
                 LEFT JOIN {local_helpdesk_department} d ON d.id = a.departmentid"
                . $where . " ORDER BY a.name, a.id";
        } else {
            $sql = "SELECT a.*, (SELECT COUNT(1) FROM {local_helpdesk_category} c
                                 WHERE c.departmentid = a.id) AS categorycount
                      FROM {local_helpdesk_department} a"
                . $where . " ORDER BY a.sortorder, a.name, a.id";
        }
        return [
            "records" => $DB->get_records_sql($sql, $params, $page * 25, 25),
            "total" => $total,
            "page" => $page,
        ];
    }

    /**
     * Obtain the category, current assignment, impact count and selectable departments.
     *
     * @param int $categoryid Category ID.
     * @return array
     */
    public function association(int $categoryid): array {
        global $DB;
        self::require_manage();
        $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
        $current = (int)$category->departmentid;
        $choices = $DB->get_records_select(
            "local_helpdesk_department",
            "active = :active OR id = :current",
            ["active" => 1, "current" => $current],
            "sortorder, name, id"
        );
        return [
            "category" => $category,
            "count" => $DB->count_records("local_helpdesk_ticket", ["categoryid" => $categoryid]),
            "choices" => $choices,
        ];
    }

    /**
     * Create or edit a department.
     *
     * @param int $id Zero for creation.
     * @param string $name Department name.
     * @param string $description Plain text description.
     * @param int $sortorder Sort order.
     * @param string $expected Expected fingerprint for edits.
     * @return int
     */
    public function save(int $id, string $name, string $description, int $sortorder, string $expected = ""): int {
        global $DB;
        self::require_manage();
        $name = trim($name);
        if ($id < 0 || $name === "" || core_text::strlen($name) > 255 || $sortorder < 0 || $sortorder > 2147483647) {
            throw new moodle_exception("departmentinvalid", "local_helpdesk");
        }
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $record = $id ? $this->get($id) : new stdClass();
                if ($id && !hash_equals($this->fingerprint($record), $expected)) {
                    throw new moodle_exception("departmentstale", "local_helpdesk");
                }
                foreach ($DB->get_records("local_helpdesk_department", null, "", "id, name") as $other) {
                    if ((int)$other->id !== $id && core_text::strtolower($other->name) === core_text::strtolower($name)) {
                        throw new moodle_exception("departmentduplicate", "local_helpdesk");
                    }
                }
                $record->name = $name;
                $record->description = $description;
                $record->sortorder = $sortorder;
                $record->timemodified = time();
                if ($id) {
                    $DB->update_record("local_helpdesk_department", $record);
                    \local_helpdesk\event\department_updated::create([
                        "context" => context_system::instance(), "objectid" => $id,
                    ])->trigger();
                } else {
                    $record->active = 1;
                    $record->timecreated = $record->timemodified;
                    $id = $DB->insert_record("local_helpdesk_department", $record);
                    \local_helpdesk\event\department_created::create([
                        "context" => context_system::instance(), "objectid" => $id,
                    ])->trigger();
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
            return $id;
        } finally {
            $lock->release();
        }
    }

    /**
     * Change availability without deleting the department or its associations.
     *
     * @param int $id Department ID.
     * @param bool $active Desired availability.
     * @param string $expected Expected record fingerprint.
     * @return void
     */
    public function set_active(int $id, bool $active, string $expected): void {
        global $DB;
        self::require_manage();
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $record = $this->get($id);
                if (!hash_equals($this->fingerprint($record), $expected)) {
                    throw new moodle_exception("departmentstale", "local_helpdesk");
                }
                if ((bool)$record->active !== $active) {
                    $record->active = (int)$active;
                    $record->timemodified = time();
                    $DB->update_record("local_helpdesk_department", $record);
                    $event = $active ? \local_helpdesk\event\department_activated::class
                        : \local_helpdesk\event\department_deactivated::class;
                    $event::create(["context" => context_system::instance(), "objectid" => $id])->trigger();
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Change a category association only after the administrator confirms its impact.
     *
     * @param int $categoryid Category ID.
     * @param int $departmentid Zero means no department.
     * @param int $expected Current department shown at confirmation.
     * @param int $expectedcount Ticket count shown at confirmation.
     * @return void
     */
    public function associate(int $categoryid, int $departmentid, int $expected, int $expectedcount): void {
        global $DB;
        self::require_manage();
        if ($categoryid <= 0 || $departmentid < 0 || $expected < 0 || $expectedcount < 0) {
            throw new moodle_exception("departmentinvalid", "local_helpdesk");
        }
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $category = $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "*", MUST_EXIST);
                $current = (int)$category->departmentid;
                $count = $DB->count_records("local_helpdesk_ticket", ["categoryid" => $categoryid]);
                if ($current !== $expected || $count !== $expectedcount) {
                    throw new moodle_exception("departmentstale", "local_helpdesk");
                }
                if ($departmentid !== $current) {
                    if ($DB->record_exists_select("local_helpdesk_ticket",
                            "categoryid = :categoryid AND departmentid IS NOT NULL", ["categoryid" => $categoryid])) {
                        throw new moodle_exception("workflowroutinglinked", "local_helpdesk");
                    }
                    if ($DB->record_exists("local_helpdesk_team_cat", ["categoryid" => $categoryid])) {
                        throw new moodle_exception("teamcategorylinked", "local_helpdesk");
                    }
                    if ($departmentid && !(int)$this->get($departmentid)->active) {
                        throw new moodle_exception("departmentinactiveerror", "local_helpdesk");
                    }
                    $DB->set_field("local_helpdesk_category", "departmentid", $departmentid ?: null, ["id" => $categoryid]);
                    \local_helpdesk\event\category_department_changed::create([
                        "context" => context_system::instance(),
                        "objectid" => $categoryid,
                        "other" => ["previous" => $current, "departmentid" => $departmentid, "ticketcount" => $count],
                    ])->trigger();
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }
}
