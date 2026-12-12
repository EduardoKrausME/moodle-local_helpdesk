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
 * Team ticket distribution policies.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use core\lock\lock_config;
use context_system;
use moodle_exception;

/**
 * Explicit team configuration; existing teams remain manual by default.
 */
final class distribution_policy {
    /** @var string Manual assignment only. */
    public const MANUAL = "manual";
    /** @var string Circular assignment. */
    public const ROUNDROBIN = "roundrobin";
    /** @var string Lowest active workload. */
    public const WORKLOAD = "workload";

    /**
     * Return supported strategies.
     *
     * @return array
     */
    public static function strategies(): array {
        return [self::MANUAL, self::ROUNDROBIN, self::WORKLOAD];
    }

    /**
     * Hash the editable policy, excluding the automatic rotation cursor.
     *
     * @param \stdClass $team Team.
     * @return string
     */
    public static function fingerprint(\stdClass $team): string {
        return hash("sha256", serialize([(int)$team->id, $team->distributionmode, (int)$team->distributionlimit]));
    }

    /**
     * Update an authorised team's policy under the shared topology lock.
     *
     * @param int $teamid Team.
     * @param string $mode Strategy.
     * @param int $limit Active ticket limit, zero for unlimited.
     * @param string $expected Previous policy fingerprint.
     * @return void
     */
    public static function save(int $teamid, string $mode, int $limit, string $expected): void {
        global $DB;
        team_service::require_manage();
        if (!in_array($mode, self::strategies(), true) || $limit < 0 || $limit > 10000) {
            throw new moodle_exception("distributioninvalid", "local_helpdesk");
        }
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $team = (new team_service())->get($teamid);
                if (!hash_equals(self::fingerprint($team), $expected)) {
                    throw new moodle_exception("workflowstale", "local_helpdesk");
                }
                if ($mode !== self::MANUAL && (!$team->active || !$team->departmentactive)) {
                    throw new moodle_exception("teaminactiveerror", "local_helpdesk");
                }
                if ($mode !== $team->distributionmode || $limit !== (int)$team->distributionlimit) {
                    $DB->update_record("local_helpdesk_team", (object)[
                        "id" => $teamid, "distributionmode" => $mode, "distributionlimit" => $limit,
                        "distributioncursor" => $mode === $team->distributionmode ? $team->distributioncursor : 0,
                        "timemodified" => time(),
                    ]);
                    \local_helpdesk\event\team_updated::create([
                        "context" => context_system::instance(), "objectid" => $teamid,
                        "other" => ["distributionmode" => $mode, "distributionlimit" => $limit],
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
