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
 * Reversible relationship persistence and audit.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;
use moodle_exception;

/**
 * Persist only logical relationships; never mutate the linked ticket contents or workflow.
 */
final class ticket_relationship {
    /** @var int Maximum active links incident to a ticket. */
    public const MAX_LINKS = 25;

    /**
     * Supported link kinds.
     *
     * @return array
     */
    public static function kinds(): array {
        return ["related", "duplicate", "child", "merged"];
    }

    /**
     * Load all incident links, including inactive records when needed for stale checks.
     *
     * @param int $id Ticket.
     * @param bool $active Active only.
     * @return array
     */
    public static function links(int $id, bool $active = true): array {
        global $DB;
        $where = "(lowid = :low OR highid = :high)" . ($active ? " AND active = 1" : "");
        return $DB->get_records_select("local_helpdesk_ticket_rel", $where, ["low" => $id, "high" => $id], "id");
    }

    /**
     * Find a canonical pair irrespective of direction.
     *
     * @param int $first Ticket.
     * @param int $second Ticket.
     * @return \stdClass|false
     */
    private static function pair(int $first, int $second) {
        global $DB;
        return $DB->get_record("local_helpdesk_ticket_rel", ["lowid" => min($first, $second), "highid" => max($first, $second)]);
    }

    /**
     * Validate the operation, including a flat directed hierarchy without cycles or multiple parents.
     *
     * @param ticket $primary Primary.
     * @param ticket $secondary Secondary.
     * @param string $kind Type.
     * @param bool $remove Reverse an existing link.
     * @return \stdClass|false
     */
    public static function validate(ticket $primary, ticket $secondary, string $kind, bool $remove = false) {
        $first = (int)$primary->get_id();
        $second = (int)$secondary->get_id();
        if (!$first || !$second || $first === $second || !in_array($kind, self::kinds(), true)) {
            throw new moodle_exception("relationshipinvalid", "local_helpdesk");
        }
        relationship_policy::require_manage($primary, $kind === "merged");
        relationship_policy::require_manage($secondary, $kind === "merged");
        $existing = self::pair($first, $second);
        if ($remove) {
            if (!$existing || !$existing->active || $existing->kind !== $kind
                    || (int)$existing->primaryid !== $first || (int)$existing->secondaryid !== $second) {
                throw new moodle_exception("workflowstale", "local_helpdesk");
            }
            return $existing;
        }
        if ($existing && $existing->active) {
            throw new moodle_exception("relationshipduplicate", "local_helpdesk");
        }
        if ($kind === "merged" && !relationship_policy::compatible($primary, $secondary)) {
            throw new moodle_exception("relationshipincompatible", "local_helpdesk");
        }
        $left = self::links($first);
        $right = self::links($second);
        if (count($left) >= self::MAX_LINKS || count($right) >= self::MAX_LINKS) {
            throw new moodle_exception("relationshiplimit", "local_helpdesk");
        }
        if ($kind !== "related") {
            foreach (array_merge(array_values($left), array_values($right)) as $link) {
                if ($link->kind !== "related" && ((int)$link->secondaryid === $first
                        || (int)$link->secondaryid === $second || (int)$link->primaryid === $second)) {
                    throw new moodle_exception("relationshipcycle", "local_helpdesk");
                }
            }
        }
        return $existing;
    }

    /**
     * Fingerprint visible conversation state and current relation revisions for confirmation.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    private static function snapshot(ticket $item): array {
        global $DB;
        [$where, $params] = response_visibility::condition("type", "reltype", response_visibility::can_view_internal($item));
        $params["ticketid"] = $item->get_id();
        $stats = $DB->get_record_sql("SELECT COUNT(id) AS total, MAX(id) AS latest FROM {local_helpdesk_response}
             WHERE ticketid = :ticketid AND {$where}", $params);
        $links = [];
        foreach (self::links((int)$item->get_id()) as $link) {
            $links[] = [(int)$link->id, (int)$link->revision, (int)$link->active];
        }
        $files = conversation_query::attachments($item);
        return [ticket_history::fingerprint($item), (int)$item->get_userid(), (int)$item->get_courseid(),
            relationship_policy::department($item), $item->get_subject(), hash("sha256", $item->get_description()),
            (int)$stats->total, (int)$stats->latest,
            $files["total"], array_column($files["files"], "fullurl"), $links];
    }

    /**
     * Bind confirmation to the two originals, direction, type, operation and actor session.
     *
     * @param ticket $primary Primary.
     * @param ticket $secondary Secondary.
     * @param string $kind Type.
     * @param bool $remove Reverse.
     * @return string
     */
    public static function fingerprint(ticket $primary, ticket $secondary, string $kind, bool $remove = false): string {
        $pair = self::pair((int)$primary->get_id(), (int)$secondary->get_id());
        $revision = $pair ? [(int)$pair->id, (int)$pair->revision, (int)$pair->active] : [];
        return hash_hmac("sha256",
            serialize([$kind, $remove, $revision, self::snapshot($primary), self::snapshot($secondary)]), sesskey());
    }

    /**
     * Revalidate and persist under ordered ticket locks and the shared topology lock.
     *
     * @param int $first Primary ID.
     * @param int $second Secondary ID.
     * @param string $kind Type.
     * @param bool $remove Reverse.
     * @param string $expected Confirmation fingerprint.
     * @return int
     */
    public static function change(int $first, int $second, string $kind, bool $remove, string $expected): int {
        global $DB, $USER;
        if ($first <= 0 || $second <= 0 || $first === $second) {
            throw new moodle_exception("relationshipinvalid", "local_helpdesk");
        }
        return ticket_lock::run_many([$first, $second], static function(array $items) use ($first, $second, $kind,
                $remove, $expected, $DB, $USER): int {
            $primary = $items[$first];
            $secondary = $items[$second];
            $existing = self::validate($primary, $secondary, $kind, $remove);
            if (!hash_equals(self::fingerprint($primary, $secondary, $kind, $remove), $expected)) {
                throw new moodle_exception("workflowstale", "local_helpdesk");
            }
            $record = (object)["lowid" => min($first, $second), "highid" => max($first, $second),
                "primaryid" => $first, "secondaryid" => $second, "kind" => $kind, "active" => $remove ? 0 : 1,
                "revision" => $existing ? (int)$existing->revision + 1 : 1, "timemodified" => time()];
            if ($existing) {
                $record->id = $existing->id;
                $DB->update_record("local_helpdesk_ticket_rel", $record);
                $id = (int)$record->id;
            } else {
                $record->timecreated = time();
                $id = (int)$DB->insert_record("local_helpdesk_ticket_rel", $record);
            }
            $DB->insert_record("local_helpdesk_rel_audit", (object)["relationid" => $id, "userid" => $USER->id,
                "kind" => $kind, "operation" => $remove ? "remove" : "add",
                "primaryislow" => (int)($first < $second), "timecreated" => time()]);
            \local_helpdesk\event\relationship_changed::create([
                "context" => access::ticket_context($primary), "objectid" => $id,
            ])->trigger();
            return $id;
        });
    }

    /**
     * Remove links only when the original ticket is legitimately deleted.
     *
     * @param int $id Deleted ticket.
     * @return void
     */
    public static function delete_ticket(int $id): void {
        global $DB;
        foreach (self::links($id, false) as $link) {
            $DB->delete_records("local_helpdesk_rel_audit", ["relationid" => $link->id]);
            $DB->delete_records("local_helpdesk_ticket_rel", ["id" => $link->id]);
        }
    }
}
