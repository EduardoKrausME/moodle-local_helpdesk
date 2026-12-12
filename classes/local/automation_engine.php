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
 * Process durable automation jobs.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Bounded cron worker. Mutation and final result share one transaction.
 */
final class automation_engine {
    /** @var int Maximum retry attempts. */
    const MAX_ATTEMPTS = 3;

    /**
     * Process a bounded batch in insertion order; older pending jobs block later jobs for the same ticket.
     *
     * @return void
     */
    public static function run(): void {
        global $DB;
        $lock = automation_rules::lock();
        try {
            if (!automation_rules::state()["enabled"]) {
                // Turning off automation cancels pending work, not just its dispatch.
                $DB->execute("UPDATE {local_helpdesk_auto_job} SET outcome = :cancelled, timemodified = :now
                    WHERE outcome = :pending", ["cancelled" => "cancelled", "now" => time(), "pending" => "pending"]);
                return;
            }
            $jobs = $DB->get_records_sql(
                "SELECT j.id FROM {local_helpdesk_auto_job} j
                  WHERE j.outcome = :pending AND j.nextattempt <= :now
                    AND NOT EXISTS (SELECT 1 FROM {local_helpdesk_auto_job} p
                                     WHERE p.ticketid = j.ticketid AND p.id < j.id AND p.outcome = :older)
               ORDER BY j.id ASC",
                ["pending" => "pending", "older" => "pending", "now" => time()], 0, 100
            );
            foreach ($jobs as $job) {
                self::process((int)$job->id);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Process a job under the worker's management lock.
     *
     * @param int $id Job.
     * @return void
     */
    private static function process(int $id): void {
        global $DB;
        $job = $DB->get_record("local_helpdesk_auto_job", ["id" => $id, "outcome" => "pending"]);
        if (!$job) {
            return;
        }
        try {
            ticket_lock::run((int)$job->ticketid, static function(ticket $item) use ($DB, $job) {
                $current = $DB->get_record("local_helpdesk_auto_job", ["id" => $job->id, "outcome" => "pending"]);
                if (!$current) {
                    return;
                }
                $rule = $DB->get_record("local_helpdesk_auto_rule", ["id" => $current->ruleid]);
                $outcome = "cancelled";
                $global = automation_rules::state();
                if ($global["enabled"] && $rule && $rule->enabled
                        && (int)$rule->revision === (int)$current->revision) {
                    $current->userid = $rule->userid;
                    $state = json_decode($current->snapshot, true, 8, JSON_THROW_ON_ERROR);
                    if ((int)($state["generation"] ?? 0) === $global["generation"]) {
                        $outcome = "skipped";
                        $fresh = automation_conditions::snapshot($item, $state["previous"]);
                        if (automation_conditions::matches($rule, $state) && automation_conditions::matches($rule, $fresh)
                                && ($current->eventtype !== "transition" || $state["status"] === $fresh["status"])) {
                            $outcome = automation_dispatcher::within($current,
                                static fn() => automation_actions::execute($item, $rule));
                        }
                    }
                }
                self::finish($current, $outcome);
            }, true);
        } catch (\Throwable $error) {
            // An exception may occur after commit; never repeat an already recorded result.
            $current = $DB->get_record("local_helpdesk_auto_job", ["id" => $id, "outcome" => "pending"]);
            if (!$current) {
                return;
            }
            $rule = $DB->get_record("local_helpdesk_auto_rule", ["id" => $current->ruleid, "revision" => $current->revision]);
            if ($rule) {
                $current->userid = $rule->userid;
            }
            $outcome = bulk_operations::outcome($error);
            if ($outcome === "busy" || $outcome === "failed" || $outcome === "capacity") {
                $attempts = (int)$current->attempts + 1;
                if ($attempts < self::MAX_ATTEMPTS) {
                    $DB->update_record("local_helpdesk_auto_job", (object)["id" => $id, "attempts" => $attempts,
                        "nextattempt" => time() + MINSECS * (2 ** $attempts), "timemodified" => time(),
                        "userid" => $current->userid ?? null]);
                    return;
                }
            }
            self::finish($current, $outcome);
        }
    }

    /**
     * Save a terminal outcome without message bodies or exception content.
     *
     * @param \stdClass $job Job.
     * @param string $outcome Outcome.
     * @return void
     */
    private static function finish(\stdClass $job, string $outcome): void {
        global $DB;
        $DB->update_record("local_helpdesk_auto_job", (object)["id" => $job->id, "outcome" => $outcome,
            "userid" => $job->userid ?? null, "attempts" => (int)$job->attempts + 1, "timemodified" => time()]);
    }

    /**
     * Retain complete root chains for 30 days, never purge a root with unfinished work.
     *
     * @return void
     */
    public static function purge(): void {
        global $DB;
        $lock = automation_rules::lock();
        try {
            $cutoff = time() - 30 * DAYSECS;
            $DB->execute("UPDATE {local_helpdesk_auto_job} SET outcome = :expired, timemodified = :now
                WHERE outcome = :pending AND timecreated < :cutoff",
                ["expired" => "expired", "now" => time(), "pending" => "pending", "cutoff" => $cutoff]);
            $roots = $DB->get_records_sql(
                "SELECT rootkey, MAX(timemodified) AS lastchange FROM {local_helpdesk_auto_job}
               GROUP BY rootkey HAVING MAX(timemodified) < :cutoff
                  AND SUM(CASE WHEN outcome = :pending THEN 1 ELSE 0 END) = 0",
                ["cutoff" => $cutoff, "pending" => "pending"], 0, 500
            );
            foreach ($roots as $root) {
                $DB->delete_records("local_helpdesk_auto_job", ["rootkey" => $root->rootkey]);
            }
        } finally {
            $lock->release();
        }
    }
}
