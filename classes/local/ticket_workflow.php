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

use context_system;
use local_helpdesk\access;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;
use moodle_exception;

/**
 * Authorise state transitions and reply activity in the same transaction as history.
 */
final class ticket_workflow {
    /**
     * Change a ticket state from the UI or existing integration.
     *
     * @param int $id Ticket database ID.
     * @param string $status New status.
     * @param string $reason Reopening reason.
     * @param int|null $actor Explicit identity or current user.
     * @param string $expected Optional preview fingerprint.
     * @return bool
     */
    public static function transition(int $id, string $status, string $reason = "", ?int $actor = null,
            string $expected = ""): bool {
        global $USER;
        $actor = $actor ?? (int)$USER->id;
        return ticket_lock::run($id, static function(ticket $item) use ($status, $reason, $actor, $expected) {
            if ($expected !== "" && !hash_equals(ticket_history::fingerprint($item), $expected)) {
                throw new moodle_exception("workflowstale", "local_helpdesk");
            }
            return self::apply($item, $status, $actor, $reason);
        });
    }

    /**
     * Check transition rights and constraints without mutating records.
     *
     * @param ticket $item Ticket.
     * @param string $status New status.
     * @param int $actor Acting user.
     * @param string $reason Justification.
     * @return void
     */
    public static function validate(ticket $item, string $status, int $actor, string $reason = ""): void {
        $context = access::ticket_context($item);
        if (!in_array($status, ticket::statuses(), true)) {
            throw new \invalid_parameter_exception("Invalid ticket status");
        }
        $staff = $context && access::can_manage_ticket($item, $context, $actor);
        $owner = $context && (int)$item->get_userid() === $actor && access::can_reply($item, $context, $actor);
        $reopening = self::reopening($item, $status);
        if (!$staff && (!$owner || (!in_array($status, [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true)
                && !$reopening))) {
            throw new \required_capability_exception($context ?? context_system::instance(),
                "local/helpdesk:ticketmanage", "nopermissions", "");
        }
        if ($item->get_status() === $status) {
            return;
        }
        if (in_array($item->get_status(), [ticket::STATUS_CLOSED, ticket::STATUS_RESOLVED], true)) {
            if ($item->get_status() === ticket::STATUS_RESOLVED && $status === ticket::STATUS_CLOSED) {
                return;
            }
            if (!$reopening || self::reason($reason) === "") {
                throw new moodle_exception("workflowreopenreason", "local_helpdesk");
            }
        }
    }

    /**
     * Apply a validated transition inside an existing ticket lock.
     *
     * @param ticket $item Fresh locked ticket.
     * @param string $status New state.
     * @param int $actor Acting user.
     * @param string $reason Optional reason.
     * @return bool
     */
    public static function apply(ticket $item, string $status, int $actor, string $reason = ""): bool {
        self::validate($item, $status, $actor, $reason);
        return self::persist($item, $status, $actor, $reason);
    }

    /**
     * Save a reply and update the first real answer and workflow state.
     *
     * @param ticket $item Fresh locked ticket.
     * @param int $actor Acting user.
     * @param string $message Sanitised message.
     * @return response
     */
    public static function reply(ticket $item, int $actor, string $message): response {
        $context = access::ticket_context($item);
        if (!$context || !access::can_reply($item, $context, $actor) || $item->has_closed()) {
            throw new \required_capability_exception($context ?? context_system::instance(),
                "local/helpdesk:view", "nopermissions", "");
        }
        $support = (int)$item->get_userid() !== $actor && access::can_manage_ticket($item, $context, $actor);
        $now = time();
        if ($support && !$item->get_answeredat()) {
            $item->set_answeredat($now);
        }
        $item->set_updatedat($now);
        $item->save();
        if (($support && $item->get_status() === ticket::STATUS_OPEN)
                || ((int)$item->get_userid() === $actor && $item->get_status() === ticket::STATUS_PENDING)) {
            self::persist($item, ticket::STATUS_PROGRESS, $actor, "");
        }
        $reply = new response([
            "ticketid" => $item->get_id(), "userid" => $actor, "type" => response::TYPE_MESSAGE,
            "message" => $message, "createdat" => $now,
        ]);
        $reply->save($item);
        automation_dispatcher::enqueue($item, "reply", (int)$reply->get_id());
        return $reply;
    }

    /**
     * Close only a still-resolved, due ticket, independently of the cron session user.
     *
     * @param int $id Ticket ID.
     * @param int $cutoff Latest eligible resolution timestamp.
     * @return bool
     */
    public static function close_due(int $id, int $cutoff): bool {
        return ticket_lock::run($id, static function(ticket $item) use ($cutoff): bool {
            if ($item->get_status() !== ticket::STATUS_RESOLVED || !$item->get_resolvedat()
                    || $item->get_resolvedat() > $cutoff) {
                return false;
            }
            return self::persist($item, ticket::STATUS_CLOSED, 0, "");
        });
    }

    /**
     * Provide only selectable states; reopening uses the dedicated confirmation form.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    public static function options(ticket $item): array {
        $current = $item->get_status();
        return array_values(array_filter(ticket::get_status_options($current), static function(array $option) use ($current): bool {
            if ($current === ticket::STATUS_RESOLVED) {
                return in_array($option["key"], [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true);
            }
            return $current !== ticket::STATUS_CLOSED || $option["key"] === ticket::STATUS_CLOSED;
        }));
    }

    /**
     * Whether a terminal state is being reopened.
     *
     * @param ticket $item Ticket.
     * @param string $status Target status.
     * @return bool
     */
    private static function reopening(ticket $item, string $status): bool {
        return in_array($item->get_status(), [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true)
            && $status === ticket::STATUS_PROGRESS;
    }

    /**
     * Store plain-text justification, never HTML.
     *
     * @param string $reason Reason.
     * @return string
     */
    public static function reason(string $reason): string {
        return \core_text::substr(trim(clean_param($reason, PARAM_TEXT)), 0, 1000);
    }

    /**
     * Persist transition and legacy conversation audit once, within the caller's lock.
     *
     * @param ticket $item Ticket.
     * @param string $status New state.
     * @param int $actor Actor ID.
     * @param string $reason Justification.
     * @return bool
     */
    private static function persist(ticket $item, string $status, int $actor, string $reason): bool {
        $before = $item->get_status();
        if ($before === $status) {
            return false;
        }
        $action = self::reopening($item, $status) ? "reopen" : "status";
        $previous = self::snapshot($item);
        $now = time();
        $item->set_status($status);
        $item->set_updatedat($now);
        if ($status === ticket::STATUS_RESOLVED) {
            $item->set_resolvedat($now);
            $item->set_closedat(0);
        } else if ($status === ticket::STATUS_CLOSED) {
            $item->set_closedat($now);
        } else {
            $item->set_resolvedat(0);
            $item->set_closedat(0);
        }
        $item->save();
        satisfaction_cycle::transition($item, $before, $now);
        ticket_history::record($item, $actor, $action, json_encode($previous),
            json_encode(self::snapshot($item)), self::reason($reason));
        (new response([
            "ticketid" => $item->get_id(), "userid" => $actor, "type" => response::TYPE_STATUS,
            "message" => get_string("lognewstatus", "local_helpdesk", $item->get_status_translated()),
            "createdat" => $now,
        ]))->save($item);
        return true;
    }

    /**
     * Preserve the lifecycle timestamps that would otherwise be reset by reopening.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    private static function snapshot(ticket $item): array {
        return ["status" => $item->get_status(), "resolvedat" => $item->get_resolvedat(), "closedat" => $item->get_closedat()];
    }

}
