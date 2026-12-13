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
 * Authorised paginated ticket conversation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\response;
use local_helpdesk\model\ticket;
use local_helpdesk\util\files;
use user_picture;

/**
 * Fetch only the current page of public conversation records.
 */
final class conversation_query {
    /** @var int Number of responses per page. */
    public const PAGE_SIZE = 25;

    /**
     * List newest pages, displaying each page in chronological order.
     *
     * @param ticket $item Authorised ticket.
     * @param int $page Zero-based page.
     * @param int $snapshot Maximum response ID, zero for current latest page.
     * @return array
     */
    public static function page(ticket $item, int $page = 0, int $snapshot = 0): array {
        global $DB;
        $context = access::ticket_context($item);
        if (!$context || !access::can_view_ticket($item, $context)) {
            throw new \required_capability_exception($context ?? \context_system::instance(),
                "local/helpdesk:view", "nopermissions", "");
        }
        // Legacy informational records were not rendered in the conversation. Do not change their visibility.
        [$types, $params] = response_visibility::condition("type", "convtype",
            response_visibility::can_view_internal($item), false);
        $where = "ticketid = :ticketid AND {$types}";
        $params["ticketid"] = $item->get_id();
        $latest = (int)$DB->get_field_sql("SELECT MAX(id) FROM {local_helpdesk_response} WHERE {$where}", $params);
        $snapshot = $snapshot > 0 ? min($snapshot, $latest) : $latest;
        $where .= " AND id <= :snapshot";
        $params["snapshot"] = $snapshot;
        $total = $DB->count_records_select("local_helpdesk_response", $where, $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / self::PAGE_SIZE) - 1));
        $records = $DB->get_records_select("local_helpdesk_response", $where, $params,
            "createdat DESC, id DESC", "*", $page * self::PAGE_SIZE, self::PAGE_SIZE);
        $rows = self::format_records($records, [(int)$item->get_id() => $item]);
        return ["responses" => $rows, "total" => $total,
            "page" => $page, "snapshot" => $snapshot];
    }

    /**
     * Format authorised records with their original context, authors and file URLs.
     *
     * @param array $records Newest-first authorised response records.
     * @param array $items Original tickets keyed by internal ID.
     * @return array
     */
    public static function format_records(array $records, array $items): array {
        global $DB, $PAGE;
        $ids = array_values(array_filter(array_unique(array_map("intval", array_column($records, "userid")))));
        $users = $ids ? $DB->get_records_list("user", "id", $ids) : [];
        $rows = [];
        foreach (array_reverse($records, true) as $record) {
            $item = $items[(int)$record->ticketid] ?? null;
            $context = $item ? access::ticket_context($item) : null;
            if (!$context || !response_visibility::can_view($item, new response($record))) {
                continue;
            }
            $author = $users[$record->userid] ?? null;
            $system = !(int)$record->userid;
            $message = $record->type === response::TYPE_MESSAGE;
            $owner = (int)$record->userid === (int)$item->get_userid() && !$system;
            $responsefiles = files::all("response", $record->id);
            $rows[] = [
                "id" => (int)$record->id, "has_message" => $message,
                "sourcekey" => $item->get_idkey(),
                "has_status" => $record->type === response::TYPE_STATUS,
                "has_internal" => $record->type === response::TYPE_INTERNAL,
                "user_fullname" => $system ? get_string("coresystem")
                    : ($author && !$author->deleted ? fullname($author) : get_string("userdeleted")),
                "user_picture" => $author && !$author->deleted ? (new user_picture($author))->get_url($PAGE)->out(true) : "",
                "authorrole" => get_string($owner ? "detailrequester" : "detailparticipant", "local_helpdesk"),
                "is_requester" => $owner, "createdat" => userdate($record->createdat),
                "message" => format_text($record->message, FORMAT_HTML, [
                    "context" => $context, "filter" => false, "noclean" => false, "trusted" => false,
                ]),
                "responsefiles_count" => count($responsefiles), "responsefiles" => $responsefiles,
            ];
        }
        return $rows;
    }

    /**
     * List all attachment areas for the authorised ticket, independently of the conversation page.
     *
     * @param ticket $item Ticket.
     * @param int $page Attachment page.
     * @return array
     */
    public static function attachments(ticket $item, int $page = 0): array {
        global $DB;
        $context = access::ticket_context($item);
        if (!$context || !access::can_view_ticket($item, $context)) {
            throw new \required_capability_exception($context ?? \context_system::instance(),
                "local/helpdesk:view", "nopermissions", "");
        }
        [$types, $typeparams] = response_visibility::condition("r.type", "filetype",
            response_visibility::can_view_internal($item));
        $where = "f.contextid = :systemid AND f.component = :component AND f.filename <> :directory
                  AND ((f.filearea = :ticketarea AND f.itemid = :ticketid)
                    OR (f.filearea = :responsearea AND EXISTS
                        (SELECT 1 FROM {local_helpdesk_response} r WHERE r.id = f.itemid
                             AND r.ticketid = :responseid AND {$types})))";
        $params = [
            "systemid" => \context_system::instance()->id, "component" => "local_helpdesk", "directory" => ".",
            "ticketarea" => "ticket", "ticketid" => $item->get_id(),
            "responsearea" => "response", "responseid" => $item->get_id(),
        ] + $typeparams;
        $total = $DB->count_records_sql("SELECT COUNT(1) FROM {files} f WHERE {$where}", $params);
        $page = min(max(0, $page), max(0, (int)ceil($total / self::PAGE_SIZE) - 1));
        $records = $DB->get_records_sql("SELECT f.id FROM {files} f WHERE {$where} ORDER BY f.id DESC",
            $params, $page * self::PAGE_SIZE, self::PAGE_SIZE);
        $storage = get_file_storage();
        $rows = [];
        foreach (array_keys($records) as $id) {
            $file = $storage->get_file_by_id($id);
            if ($file && !$file->is_directory()) {
                $description = files::describe($file);
                $description["internal"] = $file->get_filearea() === "response"
                    && $DB->record_exists("local_helpdesk_response", [
                        "id" => $file->get_itemid(), "type" => response::TYPE_INTERNAL,
                    ]);
                $rows[] = $description;
            }
        }
        return ["files" => $rows, "page" => $page, "total" => $total];
    }

}
