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
 * Authorised relationship search, preview and consolidated conversation.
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
use moodle_url;

/**
 * Prepare only authorised relationship data for Mustache.
 */
final class relationship_page {
    /**
     * Resolve a public ticket key, with no fallback to internal IDs.
     *
     * @param int $key Public key.
     * @return ticket
     */
    private static function find(int $key): ticket {
        global $DB;
        $record = $DB->get_record("local_helpdesk_ticket", ["idkey" => $key]);
        if (!$record) {
            throw new \moodle_exception("relationshipunavailable", "local_helpdesk");
        }
        $item = new ticket($record);
        relationship_policy::require_manage($item);
        return $item;
    }

    /**
     * Search with the management ACL and dedicated capability applied before pagination.
     *
     * @param ticket $item Original ticket.
     * @param string $query Public key or subject.
     * @param int $page Page.
     * @return array
     */
    public static function search(ticket $item, string $query, int $page = 0): array {
        global $DB, $USER;
        relationship_policy::require_manage($item);
        $query = trim($query);
        if (\core_text::strlen($query) < 2 || \core_text::strlen($query) > 100) {
            return ["rows" => [], "more" => false];
        }
        [$scope, $params] = (new ticket_list_acl((int)$USER->id, "local/helpdesk:ticketrelate"))->condition("relsearch", true);
        $where = "{$scope} AND t.id <> :current AND ";
        $params["current"] = $item->get_id();
        if (ctype_digit($query)) {
            if (strlen($query) > 18) {
                return ["rows" => [], "more" => false];
            }
            $where .= "t.idkey = :publickey";
            $params["publickey"] = $query;
        } else {
            $where .= $DB->sql_like("t.subject", ":subject", false);
            $params["subject"] = "%" . $DB->sql_like_escape($query) . "%";
        }
        $records = $DB->get_records_sql("SELECT t.* FROM {local_helpdesk_ticket} t WHERE {$where} ORDER BY t.id DESC",
            $params, max(0, $page) * 25, 26);
        $more = count($records) > 25;
        $rows = [];
        foreach (array_slice($records, 0, 25) as $record) {
            $other = new ticket($record);
            if (relationship_policy::allowed($other)) {
                $rows[] = self::summary($other);
            }
        }
        return ["rows" => $rows, "more" => $more];
    }

    /**
     * Summarise an authorised ticket without exposing private conversation content.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    private static function summary(ticket $item): array {
        return ["idkey" => $item->get_idkey(), "subject" => $item->get_subject(),
            "status" => $item->get_status_translated(), "priority" => $item->get_priority_translated()];
    }

    /**
     * Preview only visible message, note and attachment counts.
     *
     * @param ticket $item Ticket.
     * @return array
     */
    private static function preview_summary(ticket $item): array {
        global $DB;
        $id = $item->get_id();
        $data = self::summary($item);
        $data["messages"] = $DB->count_records("local_helpdesk_response", ["ticketid" => $id, "type" => response::TYPE_MESSAGE]);
        $data["shownotes"] = response_visibility::can_view_internal($item);
        if ($data["shownotes"]) {
            $data["notes"] = $DB->count_records("local_helpdesk_response", ["ticketid" => $id, "type" => response::TYPE_INTERNAL]);
        }
        $data["attachments"] = conversation_query::attachments($item)["total"];
        return $data;
    }

    /**
     * Construct a fixed local relationship URL.
     *
     * @param ticket $item Original.
     * @param string $central Navigation state.
     * @param array $extra Parameters.
     * @return moodle_url
     */
    public static function url(ticket $item, string $central, array $extra = []): moodle_url {
        return new moodle_url("/local/helpdesk/relationships.php", ["id" => $item->get_idkey(), "central" => $central] + $extra);
    }

    /**
     * List active links only where both originals remain independently authorised.
     *
     * @param ticket $item Ticket.
     * @param string $central Navigation state.
     * @return array
     */
    public static function listing(ticket $item, string $central): array {
        global $DB;
        if (!relationship_policy::allowed($item)) {
            return [];
        }
        $id = (int)$item->get_id();
        $links = ticket_relationship::links($id);
        $ids = [];
        foreach ($links as $link) {
            $ids[] = (int)$link->primaryid === $id ? (int)$link->secondaryid : (int)$link->primaryid;
        }
        $records = $ids ? $DB->get_records_list("local_helpdesk_ticket", "id", $ids) : [];
        $rows = [];
        foreach ($links as $link) {
            $primary = (int)$link->primaryid === $id;
            $otherid = $primary ? (int)$link->secondaryid : (int)$link->primaryid;
            if (!isset($records[$otherid])) {
                continue;
            }
            $other = new ticket($records[$otherid]);
            $merge = $link->kind === "merged";
            if (!relationship_policy::allowed($item, $merge) || !relationship_policy::allowed($other, $merge)) {
                continue;
            }
            $compatible = !$merge || relationship_policy::compatible($item, $other);
            $row = self::summary($other) + [
                "kind" => get_string("relationshipkind_" . $link->kind, "local_helpdesk"),
                "direction" => $link->kind === "related" ? "" : get_string($primary ? "relationshipsecondary" :
                    "relationshipprimary", "local_helpdesk"),
                "ticketurl" => central_return::ticket_url((int)$other->get_idkey(), $central)->out(true),
                "removeurl" => self::url($item, $central, ["action" => "preview", "other" => $other->get_idkey(),
                    "kind" => $link->kind, "reverse" => (int)!$primary, "remove" => 1])->out(true),
            ];
            if ($merge && $compatible) {
                $root = $primary ? $item : $other;
                $row["mergeurl"] = self::url($root, $central, ["action" => "merged"])->out(true);
            }
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Prepare an accessible management or read-only merged page.
     *
     * @param ticket $item Original.
     * @return void
     */
    public function display(ticket $item): void {
        global $OUTPUT;
        relationship_policy::require_manage($item);
        $central = central_return::request();
        $url = self::url($item, $central);
        $action = optional_param("action", "", PARAM_ALPHA);
        $data = ["idkey" => $item->get_idkey(), "subject" => $item->get_subject(), "central" => $central,
            "url" => $url->out(true), "sesskey" => sesskey(), "anchorid" => $item->get_idkey(),
            "returnurl" => central_return::ticket_url((int)$item->get_idkey(), $central)->out(true)];
        if ($action === "confirm" || $action === "preview") {
            $other = self::find(required_param("other", PARAM_INT));
            $kind = required_param("kind", PARAM_ALPHA);
            $reverse = optional_param("reverse", 0, PARAM_BOOL);
            $remove = optional_param("remove", 0, PARAM_BOOL);
            [$primary, $secondary] = $reverse ? [$other, $item] : [$item, $other];
            if ($action === "confirm") {
                if (!data_submitted()) {
                    throw new \moodle_exception("relationshipinvalid", "local_helpdesk");
                }
                require_sesskey();
                ticket_relationship::change((int)$primary->get_id(), (int)$secondary->get_id(), $kind, $remove,
                    required_param("expected", PARAM_ALPHANUM));
                redirect($url, get_string("relationshipsaved", "local_helpdesk"));
            }
            $first = (int)$primary->get_id();
            $second = (int)$secondary->get_id();
            if ($first === $second) {
                throw new \moodle_exception("relationshipinvalid", "local_helpdesk");
            }
            $data += ticket_lock::run_many([$first, $second], static function(array $items) use ($first, $second,
                    $kind, $remove): array {
                global $DB;
                $primary = $items[$first];
                $secondary = $items[$second];
                $existing = ticket_relationship::validate($primary, $secondary, $kind, $remove);
                $audit = [];
                if ($existing) {
                    $history = $DB->get_records("local_helpdesk_rel_audit", ["relationid" => $existing->id],
                        "id DESC", "*", 0, 10);
                    foreach ($history as $entry) {
                        if ($entry->kind === "merged" && (!relationship_policy::allowed($primary, true)
                                || !relationship_policy::allowed($secondary, true))) {
                            continue;
                        }
                        $audit[] = ["kind" => get_string("relationshipkind_" . $entry->kind, "local_helpdesk"),
                            "operation" => get_string("relationshipaudit_" . $entry->operation, "local_helpdesk"),
                            "date" => userdate($entry->timecreated)];
                    }
                }
                return ["primary" => self::preview_summary($primary), "secondary" => self::preview_summary($secondary),
                    "audit" => $audit, "expected" => ticket_relationship::fingerprint($primary, $secondary, $kind, $remove)];
            });
            $data += ["preview" => true, "other" => $other->get_idkey(), "kind" => $kind,
                "kindlabel" => get_string("relationshipkind_" . $kind, "local_helpdesk"),
                "reverse" => (int)$reverse, "remove" => (int)$remove, "removing" => $remove];
        } else if ($action === "merged") {
            $page = ticket_merge::page($item, optional_param("page", 0, PARAM_INT), optional_param("snapshot", 0, PARAM_INT));
            $data["merged"] = true;
            $data["sources"] = [];
            foreach ($page["sources"] as $source) {
                $data["sources"][] = self::summary($source) + [
                    "ticketurl" => central_return::ticket_url((int)$source->get_idkey(), $central)->out(true),
                    "description" => format_text($source->get_description(), FORMAT_HTML, [
                        "context" => access::ticket_context($source), "filter" => false, "noclean" => false, "trusted" => false,
                    ]),
                    "files" => files::all("ticket", $source->get_id()),
                ];
            }
            $data["responses"] = $page["responses"];
            $data["paging"] = $OUTPUT->paging_bar($page["total"], $page["page"], conversation_query::PAGE_SIZE,
                self::url($item, $central, ["action" => "merged", "snapshot" => $page["snapshot"]]));
        } else {
            $query = optional_param("query", "", PARAM_TEXT);
            $page = max(0, optional_param("page", 0, PARAM_INT));
            $results = self::search($item, $query, $page);
            $data += ["listing" => true, "links" => self::listing($item, $central), "query" => $query,
                "searched" => $query !== "", "results" => $results["rows"]];
            $kinds = [];
            foreach (ticket_relationship::kinds() as $kind) {
                if ($kind !== "merged" || relationship_policy::allowed($item, true)) {
                    $kinds[] = ["value" => $kind, "label" => get_string("relationshipkind_" . $kind, "local_helpdesk")];
                }
            }
            $data["kinds"] = $kinds;
            if ($results["more"]) {
                $data["nexturl"] = self::url($item, $central, ["query" => $query, "page" => $page + 1])->out(true);
            }
            if ($page > 0) {
                $data["previousurl"] = self::url($item, $central, ["query" => $query, "page" => $page - 1])->out(true);
            }
        }
        \local_helpdesk\output\page::start();
        \local_helpdesk\output\page::header();
        echo $OUTPUT->render_from_template("local_helpdesk/relationships", $data);
        \local_helpdesk\output\page::finish();
    }
}
