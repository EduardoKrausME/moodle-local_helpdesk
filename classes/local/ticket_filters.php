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
 * Normalised ticket list filters.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Validate all persisted and request filters against fixed domains.
 */
final class ticket_filters {
    /**
     * Read the request using Moodle parameter APIs.
     *
     * @param bool $staff Staff operations are available.
     * @return array
     */
    public static function request(bool $staff): array {
        $data = [];
        foreach (["find_category", "courseid", "find_user", "departmentid", "teamid", "assigneduserid",
                "pagesize"] as $key) {
            $data[$key] = optional_param($key, 0, PARAM_INT);
        }
        foreach (["find_status", "find_priority", "tab", "sort", "assignment"] as $key) {
            $data[$key] = optional_param($key, "", PARAM_ALPHA);
        }
        foreach (["createdfrom", "createdto", "updatedfrom", "updatedto"] as $key) {
            $value = optional_param($key, "", PARAM_TEXT);
            $date = \DateTimeImmutable::createFromFormat("!Y-m-d", $value, \core_date::get_user_timezone_object());
            $data[$key] = $date && $date->format("Y-m-d") === $value ? $date->getTimestamp() : 0;
        }
        $data["search"] = optional_param("search", "", PARAM_TEXT);
        if (!optional_param("find_status", "", PARAM_ALPHA) && $data["search"] !== ""
                && !optional_param("filterapplied", 0, PARAM_BOOL)) {
            $data["find_status"] = "all";
        }
        $data["profile_filter"] = optional_param_array("profile_filter", [], PARAM_ALPHANUM);
        return self::normalise($data, $staff);
    }

    /**
     * Normalise even untrusted saved JSON; it never carries an access grant.
     *
     * @param array $data Input.
     * @param bool $staff Allow operational filters.
     * @return array
     */
    public static function normalise(array $data, bool $staff): array {
        $out = [];
        foreach (["find_category", "courseid", "find_user", "departmentid", "teamid", "assigneduserid",
                "createdfrom", "createdto", "updatedfrom", "updatedto"] as $key) {
            $out[$key] = max(0, is_scalar($data[$key] ?? null) ? (int)$data[$key] : 0);
        }
        $out["search"] = is_string($data["search"] ?? null) ? \core_text::substr(trim($data["search"]), 0, 255) : "";
        $domains = [
            "find_status" => array_merge(["", "all"], ticket::statuses()),
            "find_priority" => ["", "low", "medium", "high", "urgent"],
            "tab" => $staff ? ["all", "mine", "unassigned", "departments"] : ["all"],
            "sort" => ["priority", "newest", "oldest", "updated"],
            "assignment" => $staff ? ["", "assigned", "unassigned"] : [""],
            "pagesize" => [25, 50, 100],
        ];
        foreach ($domains as $key => $values) {
            $value = $data[$key] ?? null;
            $out[$key] = in_array($value, $values, true) ? $value : $values[0];
        }
        $out["profile_filter"] = [];
        if ($staff && is_array($data["profile_filter"] ?? null)) {
            foreach ($data["profile_filter"] as $id => $value) {
                if ((int)$id > 0 && is_string($value) && preg_match("/^[a-f0-9]{64}$/D", $value)) {
                    $out["profile_filter"][(int)$id] = $value;
                }
            }
        }
        if (!$staff) {
            foreach (["departmentid", "teamid", "assigneduserid"] as $key) {
                $out[$key] = 0;
            }
        }
        return $out;
    }

    /**
     * Stable allowlisted order, including a unique tie-breaker.
     *
     * @param string $sort Ordering key.
     * @return string
     */
    public static function order(string $sort): string {
        switch ($sort) {
            case "newest":
                return "t.createdat DESC, t.id DESC";
            case "oldest":
                return "t.createdat ASC, t.id ASC";
            case "updated":
                return "t.updatedat DESC, t.id DESC";
            default:
                return "CASE t.priority WHEN 'urgent' THEN 1 WHEN 'high' THEN 2 WHEN 'medium' THEN 3 ELSE 4 END,
                    CASE t.status WHEN 'open' THEN 1 WHEN 'progress' THEN 2 WHEN 'pending' THEN 3
                        WHEN 'onhold' THEN 4 WHEN 'resolved' THEN 5 ELSE 6 END, t.createdat ASC, t.id ASC";
        }
    }
}
