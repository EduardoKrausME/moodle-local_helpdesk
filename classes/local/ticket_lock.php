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
 * Central Helpdesk ticket authorisation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use core\lock\lock_config;
use local_helpdesk\model\ticket;
use moodle_exception;

/**
 * Serialize the complete mutation of an existing ticket, including its audit records.
 */
final class ticket_lock {
    /**
     * Acquire the ticket lock and transaction, then read a fresh model.
     *
     * @param int $id Database ticket ID.
     * @param callable $callback Mutation of the fresh ticket.
     * @param bool $routing Also protect category and team topology.
     * @return mixed
     */
    public static function run(int $id, callable $callback, bool $routing = false) {
        global $DB;
        $organisation = null;
        if ($routing) {
            $organisation = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
            if (!$organisation) {
                throw new moodle_exception("departmentbusy", "local_helpdesk");
            }
        }
        try {
            $lock = lock_config::get_lock_factory("local_helpdesk_ticket")->get_lock("ticket_{$id}", 10);
            if (!$lock) {
                throw new moodle_exception("workflowbusy", "local_helpdesk");
            }
            try {
                $transaction = $DB->start_delegated_transaction();
                try {
                    $item = new ticket($DB->get_record("local_helpdesk_ticket", ["id" => $id], "*", MUST_EXIST));
                    $result = $callback($item);
                    $transaction->allow_commit();
                    return $result;
                } catch (\Throwable $exception) {
                    $transaction->rollback($exception);
                }
            } finally {
                $lock->release();
            }
        } finally {
            if ($organisation) {
                $organisation->release();
            }
        }
    }

    /**
     * Serialise creation-time routing before the new ticket becomes visible to other transactions.
     *
     * @param callable $callback Creation and routing.
     * @return void
     */
    public static function create(callable $callback): void {
        global $DB;
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $callback();
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Lock a set of existing tickets in ascending ID order under the topology lock.
     *
     * @param array $ids Ticket IDs.
     * @param callable $callback Mutation of fresh models keyed by ID.
     * @return mixed
     */
    public static function run_many(array $ids, callable $callback) {
        global $DB;
        $ids = array_values(array_unique(array_map("intval", $ids)));
        sort($ids, SORT_NUMERIC);
        if (count($ids) < 2 || count($ids) > 25 || $ids[0] < 1) {
            throw new \invalid_parameter_exception("Invalid ticket lock set");
        }
        $organisation = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$organisation) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        $locks = [];
        try {
            $factory = lock_config::get_lock_factory("local_helpdesk_ticket");
            foreach ($ids as $id) {
                $lock = $factory->get_lock("ticket_{$id}", 10);
                if (!$lock) {
                    throw new moodle_exception("workflowbusy", "local_helpdesk");
                }
                $locks[] = $lock;
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $items = [];
                foreach ($ids as $id) {
                    $items[$id] = new ticket($DB->get_record("local_helpdesk_ticket", ["id" => $id], "*", MUST_EXIST));
                }
                $result = $callback($items);
                $transaction->allow_commit();
                return $result;
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            foreach (array_reverse($locks) as $lock) {
                $lock->release();
            }
            $organisation->release();
        }
    }
}
