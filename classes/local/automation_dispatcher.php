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
 * Transactional automation outbox.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Queue work in the originating transaction, without executing rules inline.
 */
final class automation_dispatcher {
    /** @var int Maximum automation chain depth. */
    const MAX_DEPTH = 5;

    /** @var \stdClass|null Parent execution in the current PHP process. */
    private static $parent = null;

    /**
     * Run an action with its durable root identity for any resulting transition.
     *
     * @param \stdClass $job Parent execution.
     * @param callable $callback Action.
     * @return mixed
     */
    public static function within(\stdClass $job, callable $callback) {
        $previous = self::$parent;
        self::$parent = $job;
        try {
            return $callback();
        } finally {
            self::$parent = $previous;
        }
    }

    /**
     * Queue enabled matching rules, in a stable order, in the caller's transaction.
     *
     * @param ticket $item Ticket.
     * @param string $event Event type.
     * @param int $source Durable event source ID.
     * @param string $previous Previous status.
     * @return void
     */
    public static function enqueue(ticket $item, string $event, int $source, string $previous = ""): void {
        global $DB;
        $global = automation_rules::state();
        if (!$global["enabled"]) {
            return;
        }
        $parent = self::$parent && (int)self::$parent->ticketid === (int)$item->get_id() ? self::$parent : null;
        $depth = $parent ? (int)$parent->depth + 1 : 0;
        if ($depth >= self::MAX_DEPTH) {
            return;
        }
        $root = $parent ? $parent->rootkey : self::root_key((int)$item->get_id(), $event, $source);
        $state = automation_conditions::snapshot($item, $previous);
        // An originating transaction may overlap a global stop; its generation must not be resurrected.
        $state["generation"] = $global["generation"];
        $rules = $DB->get_records("local_helpdesk_auto_rule",
            ["enabled" => 1, "eventtype" => $event, "categoryid" => $state["categoryid"]], "sortorder ASC, id ASC");
        foreach ($rules as $rule) {
            if (!automation_conditions::matches($rule, $state)
                    || $DB->record_exists("local_helpdesk_auto_job", ["rootkey" => $root, "ruleid" => $rule->id])) {
                continue;
            }
            $DB->insert_record("local_helpdesk_auto_job", (object)[
                "rootkey" => $root, "ruleid" => $rule->id, "revision" => $rule->revision,
                "ticketid" => $item->get_id(), "depth" => $depth,
                "eventtype" => $event, "snapshot" => json_encode($state), "outcome" => "pending",
                "attempts" => 0, "nextattempt" => time(), "timecreated" => time(), "timemodified" => time(),
            ]);
        }
    }

    /**
     * Derive the same immutable root key for dispatch and privacy erasure.
     *
     * @param int $ticketid Ticket.
     * @param string $event Event type.
     * @param int $source Durable source ID.
     * @return string
     */
    public static function root_key(int $ticketid, string $event, int $source): string {
        return hash("sha256", $ticketid . ":" . $event . ":" . $source);
    }

    /**
     * Remove the complete chain of an erased public reply or transition source.
     *
     * @param int $ticketid Ticket.
     * @param string $event Event type.
     * @param int $source Durable source ID.
     * @return void
     */
    public static function discard_source(int $ticketid, string $event, int $source): void {
        global $DB;
        $DB->delete_records("local_helpdesk_auto_job", ["rootkey" => self::root_key($ticketid, $event, $source)]);
    }
}
