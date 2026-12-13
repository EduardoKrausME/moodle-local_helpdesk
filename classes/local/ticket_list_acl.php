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
 * Context-aware list authorisation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_course;
use context_system;
use local_helpdesk\access;

/**
 * Compile the existing ticket policy into SQL before counts, filters or pagination.
 */
final class ticket_list_acl {
    /** @var int Viewer ID. */
    private int $userid;
    /** @var array Context groups keyed by policy. */
    private array $groups = [];
    /** @var array Explicit category scope. */
    private array $categories = [];

    /**
     * Resolve each distinct ticket context once using native capabilities.
     *
     * @param int $userid Viewer.
     * @param string|null $capability Additional capability required in each context.
     */
    public function __construct(int $userid, ?string $capability = null) {
        global $DB;
        $this->userid = $userid;
        if (!access::eligible($userid)) {
            return;
        }
        $system = context_system::instance();
        $scoped = has_capability("local/helpdesk:ticketassist", $system, $userid);
        $this->categories = staff_scope::category_ids($userid);
        $courses = array_unique(array_map("intval", $DB->get_fieldset_sql(
            "SELECT DISTINCT courseid FROM {local_helpdesk_ticket}"
        )));
        foreach ($courses as $id) {
            $context = $id ? context_course::instance($id, IGNORE_MISSING) : $system;
            if (!$context || ($capability !== null && !has_capability($capability, $context, $userid))) {
                continue;
            }
            $manage = has_capability("local/helpdesk:ticketmanage", $context, $userid);
            $read = $manage || has_capability("local/helpdesk:viewall", $context, $userid);
            $assist = $scoped && $this->categories && has_capability("local/helpdesk:ticketassist", $context, $userid);
            $owner = has_capability("local/helpdesk:view", $context, $userid);
            $mask = (int)$manage | ((int)$read << 1) | ((int)$assist << 2) | ((int)$owner << 3);
            $this->groups[$mask][] = $id;
        }
    }

    /**
     * Return a parameterised predicate over the fixed ticket alias t.
     *
     * @param string $prefix Unique parameter prefix.
     * @param bool $manageonly Require write authority.
     * @return array
     */
    public function condition(string $prefix, bool $manageonly = false): array {
        $conditions = [];
        $params = [];
        foreach ($this->groups as $mask => $courses) {
            $key = $prefix . "g" . $mask;
            $rights = [];
            if (($mask & 1) || (!$manageonly && ($mask & 2))) {
                $rights[] = "1 = 1";
            } else {
                if ($mask & 4) {
                    [$sql, $bound] = self::in("t.categoryid", $this->categories, $key . "cat");
                    $rights[] = $sql;
                    $params += $bound;
                }
                if (!$manageonly && ($mask & 8)) {
                    $rights[] = "t.userid = :{$key}owner";
                    $params[$key . "owner"] = $this->userid;
                }
            }
            if (!$rights) {
                continue;
            }
            $contexts = [];
            if (in_array(0, $courses, true)) {
                $contexts[] = "(t.courseid IS NULL OR t.courseid = 0)";
                $courses = array_values(array_diff($courses, [0]));
            }
            if ($courses) {
                [$sql, $bound] = self::in("t.courseid", $courses, $key . "course");
                $contexts[] = $sql;
                $params += $bound;
            }
            $conditions[] = "((" . implode(" OR ", $contexts) . ") AND (" . implode(" OR ", $rights) . "))";
        }
        return [$conditions ? "(" . implode(" OR ", $conditions) . ")" : "1 = 0", $params];
    }

    /**
     * Construct portable IN predicates with bounded groups.
     *
     * @param string $column Fixed SQL column.
     * @param array $ids Integer values.
     * @param string $prefix Unique parameter prefix.
     * @return array
     */
    public static function in(string $column, array $ids, string $prefix): array {
        global $DB;
        $parts = [];
        $params = [];
        foreach (array_chunk(array_values(array_unique(array_map("intval", $ids))), 500) as $i => $chunk) {
            [$sql, $bound] = $DB->get_in_or_equal($chunk, SQL_PARAMS_NAMED, $prefix . "x" . $i . "p");
            $parts[] = "{$column} {$sql}";
            $params += $bound;
        }
        return [$parts ? "(" . implode(" OR ", $parts) . ")" : "1 = 0", $params];
    }

    /**
     * Department scope is derived from active category relationships, not from global privilege.
     *
     * @return array
     */
    public function departments(): array {
        global $DB;
        if (!$this->categories) {
            return [];
        }
        [$sql, $params] = self::in("id", $this->categories, "mydept");
        return array_map("intval", $DB->get_fieldset_select("local_helpdesk_category",
            "DISTINCT departmentid", "{$sql} AND departmentid IS NOT NULL", $params));
    }
}
