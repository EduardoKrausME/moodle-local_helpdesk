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
 * Expiring ticket batch previews and replay protection.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use core\lock\lock_config;
use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Store immutable previews and commit each result atomically with its ticket mutation.
 */
final class bulk_preview {
    /** @var int Maximum tickets per batch. */
    public const LIMIT = 100;
    /** @var int Retention in seconds. */
    public const TTL = 86400;

    /**
     * Validate bounded selection and return only tickets the actor may manage.
     *
     * @param array $ids Database ticket IDs.
     * @return array
     */
    public static function selection(array $ids): array {
        global $DB;
        if (count($ids) > self::LIMIT) {
            throw new \moodle_exception("bulkinvalid", "local_helpdesk");
        }
        $ids = array_values(array_unique(array_filter(array_map("intval", $ids), static fn($id) => $id > 0)));
        if (!$ids || count($ids) > self::LIMIT) {
            throw new \moodle_exception("bulkinvalid", "local_helpdesk");
        }
        $records = $DB->get_records_list("local_helpdesk_ticket", "id", $ids);
        $allowed = [];
        foreach ($ids as $id) {
            if (!isset($records[$id])) {
                continue;
            }
            $item = new ticket($records[$id]);
            $context = access::ticket_context($item);
            if ($context && access::can_manage_ticket($item, $context)) {
                $allowed[$id] = $item;
            }
        }
        return ["tickets" => $allowed, "ids" => $ids, "unavailable" => count($ids) - count($allowed)];
    }

    /**
     * Persist the exact selection, operation and fingerprints before confirmation.
     *
     * @param array $ids Ticket IDs.
     * @param array $plan Operation.
     * @return string
     */
    public static function create(array $ids, array $plan): string {
        global $DB, $USER;
        canned_responses::require_staff();
        $plan = bulk_operations::normalise($plan["operation"], $plan["value"], $plan["categoryid"], $plan["reason"]);
        $selection = self::selection($ids);
        $entries = [];
        $results = [];
        foreach ($selection["tickets"] as $id => $item) {
            try {
                bulk_operations::validate($item, $plan);
                $entries[$id] = ticket_history::fingerprint($item);
            } catch (\moodle_exception $error) {
                $results[$id] = bulk_operations::outcome($error);
            }
        }
        $token = bin2hex(random_bytes(32));
        $DB->insert_record("local_helpdesk_bulk", (object)[
            "userid" => $USER->id, "token" => $token, "payload" => json_encode([
                "plan" => $plan, "entries" => $entries, "unavailable" => $selection["unavailable"],
            ]), "results" => json_encode($results), "timecreated" => time(), "expiresat" => time() + self::TTL,
        ]);
        return $token;
    }

    /**
     * Load a preview belonging to the current eligible actor.
     *
     * @param string $token Confirmation token.
     * @return \stdClass
     */
    public static function get(string $token): \stdClass {
        global $DB, $USER;
        $record = $DB->get_record("local_helpdesk_bulk", ["token" => $token, "userid" => $USER->id]);
        if (!$record || $record->expiresat <= time() || !access::is_staff(\context_system::instance())) {
            throw new \moodle_exception("bulkunavailable", "local_helpdesk");
        }
        return $record;
    }

    /**
     * Execute only pending entries. A committed mutation and its outcome cannot be separated by a crash.
     *
     * @param string $token Confirmation token.
     * @return \stdClass
     */
    public static function execute(string $token): \stdClass {
        global $DB;
        $record = self::get($token);
        $lock = lock_config::get_lock_factory("local_helpdesk_bulk")->get_lock("batch_" . $record->id, 10);
        if (!$lock) {
            throw new \moodle_exception("workflowbusy", "local_helpdesk");
        }
        try {
            $record = self::get($token);
            $payload = json_decode($record->payload, true, 8, JSON_THROW_ON_ERROR);
            $results = json_decode($record->results, true, 8, JSON_THROW_ON_ERROR);
            foreach ($payload["entries"] as $id => $expected) {
                if (array_key_exists($id, $results)) {
                    continue;
                }
                try {
                    $results = ticket_lock::run((int)$id, static function(ticket $item) use (
                        $DB, $record, $payload, $expected, $id, $results
                    ) {
                        // A missing batch (for example an approved privacy erasure) cannot authorise a mutation.
                        if (!$DB->record_exists("local_helpdesk_bulk", ["id" => $record->id])) {
                            throw new \moodle_exception("bulkunavailable", "local_helpdesk");
                        }
                        access::require_manage_ticket($item);
                        if (!hash_equals(ticket_history::fingerprint($item), $expected)) {
                            throw new \moodle_exception("workflowstale", "local_helpdesk");
                        }
                        $changed = bulk_operations::apply($item, $payload["plan"]);
                        $next = $results;
                        $next[$id] = $changed ? "success" : "unchanged";
                        $DB->set_field("local_helpdesk_bulk", "results", json_encode($next), ["id" => $record->id]);
                        return $next;
                    }, true);
                } catch (\Exception $error) {
                    // Re-read first: never overwrite a result if the database committed before reporting an error.
                    $results = json_decode($DB->get_field("local_helpdesk_bulk", "results",
                        ["id" => $record->id], MUST_EXIST), true, 8, JSON_THROW_ON_ERROR);
                    if (!array_key_exists($id, $results)) {
                        $results[$id] = bulk_operations::outcome($error);
                        $DB->set_field("local_helpdesk_bulk", "results", json_encode($results), ["id" => $record->id]);
                    }
                }
            }
            return self::get($token);
        } finally {
            $lock->release();
        }
    }

    /**
     * Remove approved user's batches under the same confirmation locks.
     *
     * @param int $userid Approved user.
     * @return void
     */
    public static function delete_user(int $userid): void {
        global $DB;
        $records = $DB->get_records("local_helpdesk_bulk", ["userid" => $userid], "id", "id");
        foreach ($records as $record) {
            $lock = lock_config::get_lock_factory("local_helpdesk_bulk")->get_lock("batch_" . $record->id, 10);
            if (!$lock) {
                throw new \moodle_exception("workflowbusy", "local_helpdesk");
            }
            try {
                $DB->delete_records("local_helpdesk_bulk", ["id" => $record->id, "userid" => $userid]);
            } finally {
                $lock->release();
            }
        }
    }

    /**
     * Remove expired batches without racing a live confirmation.
     *
     * @return void
     */
    public static function purge(): void {
        global $DB;
        $records = $DB->get_records_select("local_helpdesk_bulk", "expiresat <= :now", ["now" => time()], "id", "id", 0, 500);
        foreach ($records as $record) {
            $lock = lock_config::get_lock_factory("local_helpdesk_bulk")->get_lock("batch_" . $record->id, 0);
            if ($lock) {
                try {
                    $DB->delete_records_select("local_helpdesk_bulk", "id = :id AND expiresat <= :now",
                        ["id" => $record->id, "now" => time()]);
                } finally {
                    $lock->release();
                }
            }
        }
    }
}
