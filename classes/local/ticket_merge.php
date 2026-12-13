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
 * Read-only consolidated ticket membership.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\model\ticket;

/**
 * Resolve original tickets for a read-only merged conversation.
 */
final class ticket_merge {
    /**
     * Return only independently authorised, currently compatible merged sources.
     *
     * @param ticket $item Primary ticket.
     * @return array
     */
    public static function sources(ticket $item): array {
        global $DB;
        if (!relationship_policy::allowed($item, true)) {
            return [];
        }
        $id = (int)$item->get_id();
        $links = $DB->get_records("local_helpdesk_ticket_rel",
            ["primaryid" => $id, "kind" => "merged", "active" => 1], "id");
        $ids = array_map("intval", array_column($links, "secondaryid"));
        if (!$ids) {
            return [];
        }
        $records = $DB->get_records_list("local_helpdesk_ticket", "id", $ids);
        $items = [$item];
        foreach ($ids as $secondary) {
            if (!isset($records[$secondary])) {
                continue;
            }
            $other = new ticket($records[$secondary]);
            if (relationship_policy::allowed($other, true) && relationship_policy::compatible($item, $other)) {
                $items[] = $other;
            }
        }
        return count($items) > 1 ? $items : [];
    }

    /**
     * Query a consolidated conversation without changing any original response or file area.
     *
     * @param ticket $primary Primary ticket.
     * @param int $page Conversation page.
     * @param int $snapshot Highest visible response ID.
     * @return array
     */
    public static function page(ticket $primary, int $page, int $snapshot): array {
        global $DB;
        $sources = self::sources($primary);
        if (!$sources) {
            throw new \moodle_exception("relationshipunavailable", "local_helpdesk");
        }
        $items = [];
        $conditions = [];
        $params = [];
        foreach ($sources as $index => $item) {
            $items[(int)$item->get_id()] = $item;
            [$types, $bound] = response_visibility::condition(
                "type", "merge" . $index . "type", response_visibility::can_view_internal($item), false
            );
            $key = "merge" . $index . "ticket";
            $conditions[] = "(ticketid = :{$key} AND {$types})";
            $params += $bound + [$key => $item->get_id()];
        }
        $where = "(" . implode(" OR ", $conditions) . ")";
        $latest = (int)$DB->get_field_sql("SELECT MAX(id) FROM {local_helpdesk_response} WHERE {$where}", $params);
        $snapshot = $snapshot > 0 ? min($snapshot, $latest) : $latest;
        $where .= " AND id <= :mergesnapshot";
        $params["mergesnapshot"] = $snapshot;
        $total = $DB->count_records_select("local_helpdesk_response", $where, $params);
        $size = conversation_query::PAGE_SIZE;
        $page = min(max(0, $page), max(0, (int)ceil($total / $size) - 1));
        $records = $DB->get_records_select("local_helpdesk_response", $where, $params,
            "createdat DESC, id DESC", "*", $page * $size, $size);
        return ["sources" => $sources, "responses" => conversation_query::format_records($records, $items),
            "total" => $total, "page" => $page, "snapshot" => $snapshot];
    }
}
