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
 * Individual authorised operations for ticket batches.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Resolve and apply each operation through the existing workflow and assignment services.
 */
final class bulk_operations {
    /**
     * Supported operations.
     *
     * @return array
     */
    public static function operations(): array {
        return ["status", "priority", "category", "department", "team", "agent"];
    }

    /**
     * Canonicalise requested values before they are saved in a batch.
     *
     * @param string $operation Operation.
     * @param string $value Selected value.
     * @param int $categoryid Explicit destination category for a department change.
     * @param string $reason Justification.
     * @return array
     */
    public static function normalise(string $operation, string $value, int $categoryid, string $reason): array {
        if (!in_array($operation, self::operations(), true)) {
            throw new \moodle_exception("bulkinvalid", "local_helpdesk");
        }
        if ($operation === "status") {
            $valid = in_array($value, ticket::statuses(), true);
        } else if ($operation === "priority") {
            $valid = in_array($value, [ticket::PRIORITY_LOW, ticket::PRIORITY_MEDIUM,
                ticket::PRIORITY_HIGH, ticket::PRIORITY_URGENT], true);
        } else {
            $valid = ctype_digit($value) && strlen($value) <= 10
                && (in_array($operation, ["team", "agent"], true) || (int)$value > 0);
        }
        if (!$valid || ($operation === "department" && $categoryid <= 0)) {
            throw new \moodle_exception("bulkinvalid", "local_helpdesk");
        }
        return ["operation" => $operation, "value" => $value, "categoryid" => $categoryid,
            "reason" => ticket_workflow::reason($reason)];
    }

    /**
     * Validate a ticket and its exact destination without modifying it.
     *
     * @param ticket $item Ticket.
     * @param array $plan Normalised operation.
     * @param int|null $actor Explicit authorised executor.
     * @return array
     */
    public static function validate(ticket $item, array $plan, ?int $actor = null): array {
        global $DB, $USER;
        $actor = $actor ?? (int)$USER->id;
        access::require_manage_ticket($item, null, $actor);
        $operation = $plan["operation"];
        $value = $plan["value"];
        if ($operation === "status") {
            ticket_workflow::validate($item, $value, $actor, $plan["reason"]);
            return [];
        }
        if ($operation === "priority") {
            if ($item->has_closed()) {
                throw new \moodle_exception("workflowclosed", "local_helpdesk");
            }
            return [];
        }
        $category = (int)$item->get_categoryid();
        $team = $item->get_teamid();
        $agent = $item->get_assigneduserid();
        if ($operation === "category" || $operation === "department") {
            $category = $operation === "category" ? (int)$value : $plan["categoryid"];
            $team = 0;
            $agent = 0;
            if ($operation === "department" && !$DB->record_exists_sql(
                    "SELECT c.id FROM {local_helpdesk_category} c
                      JOIN {local_helpdesk_department} d ON d.id = c.departmentid
                     WHERE c.id = :category AND d.id = :department AND d.active = 1",
                    ["category" => $category, "department" => (int)$value])) {
                throw new \moodle_exception("bulkinvalid", "local_helpdesk");
            }
        } else if ($operation === "team") {
            $team = (int)$value;
            $agent = 0;
        } else if ($operation === "agent") {
            $agent = (int)$value;
        }
        ticket_assignment::check_destination($item, $category, $team, $agent, $actor);
        return [$category, $team, $agent];
    }

    /**
     * Apply a revalidated plan under the existing locks.
     *
     * @param ticket $item Fresh ticket.
     * @param array $plan Normalised operation.
     * @param int|null $actor Explicit authorised executor.
     * @return bool Whether a change occurred.
     */
    public static function apply(ticket $item, array $plan, ?int $actor = null): bool {
        global $USER;
        $actor = $actor ?? (int)$USER->id;
        $destination = self::validate($item, $plan, $actor);
        if ($plan["operation"] === "status") {
            return ticket_workflow::apply($item, $plan["value"], $actor, $plan["reason"]);
        }
        if ($plan["operation"] === "priority") {
            return $item->change_priority($plan["value"], $actor);
        }
        return ticket_assignment::apply($item, $destination[0], $destination[1], $destination[2],
            $actor, $plan["reason"]);
    }

    /**
     * Return only known, non-sensitive outcome codes.
     *
     * @param \Throwable $error Failure.
     * @return string
     */
    public static function outcome(\Throwable $error): string {
        if ($error instanceof \required_capability_exception || $error instanceof \dml_missing_record_exception) {
            return "unavailable";
        }
        if ($error instanceof \moodle_exception) {
            return match ($error->errorcode) {
                "workflowstale" => "stale",
                "distributioncapacity" => "capacity",
                "workflowbusy", "departmentbusy" => "busy",
                "workflowclosed", "workflowreopenreason", "workflowinvalidteam", "workflowinvalidagent",
                    "departmentinactiveerror", "bulkinvalid", "invalidparameter" => "invalid",
                default => "failed",
            };
        }
        return "failed";
    }
}
