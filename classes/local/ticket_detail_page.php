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
 * Ticket detail page presentation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;
use local_helpdesk\util\files;
use moodle_url;
use user_picture;

/**
 * Compose the authorised conversation, properties and requester information.
 */
final class ticket_detail_page {
    /**
     * Prepare one page of the conversation and its operational properties.
     *
     * @param ticket $item Current ticket.
     * @param string $returntoken Central navigation state.
     * @param int $page Conversation page.
     * @param int $snapshot Conversation snapshot.
     * @param int $attachmentpage Attachment page.
     * @return array
     */
    public static function prepare(ticket $item, string $returntoken, int $page = 0, int $snapshot = 0,
            int $attachmentpage = 0): array {
        global $DB, $PAGE, $USER;
        $context = access::ticket_context($item);
        if (!$context || !access::can_view_ticket($item, $context)) {
            throw new \required_capability_exception($context ?? \context_system::instance(),
                "local/helpdesk:view", "nopermissions", "");
        }
        $staff = access::can_manage_ticket($item, $context);
        $reply = access::can_reply($item, $context);
        $details = $staff || (int)$item->get_userid() === (int)$USER->id;
        $requester = $item->get_userid() ? $DB->get_record("user", ["id" => $item->get_userid()]) : null;
        $active = $requester && !$requester->deleted;
        $data = conversation_query::page($item, $page, $snapshot);
        $attachments = conversation_query::attachments($item, $attachmentpage);
        $id = (int)$item->get_idkey();
        $url = central_return::ticket_url($id, $returntoken);
        $workflow = new moodle_url("/local/helpdesk/workflow.php", ["id" => $id, "central" => $returntoken]);
        $ticketfiles = files::all("ticket", $item->get_id());
        $category = $DB->get_record("local_helpdesk_category", ["id" => $item->get_categoryid()]);
        $profile = $details && $active ? requester_profile::details($item) : [];
        $courses = $details && $active ? requester_profile::courses($item) : [];
        $result = [
            "idkey" => $id, "subject" => $item->get_subject(),
            "description" => format_text($item->get_description(), FORMAT_HTML, [
                "context" => $context, "filter" => false, "noclean" => false, "trusted" => false,
            ]),
            "createdat" => userdate($item->get_createdat()), "updatedat" => userdate($item->get_updatedat()),
            "status" => $item->get_status(), "status_translated" => $item->get_status_translated(),
            "priority" => $item->get_priority(), "priority_translated" => $item->get_priority_translated(),
            "category_translate" => $category ? $category->name : "",
            "user_fullname" => !$item->get_userid() ? get_string("coresystem")
                : ($active ? fullname($requester) : get_string("userdeleted")),
            "user_picture" => $active ? (new user_picture($requester))->get_url($PAGE)->out(true) : "",
            "has_requester_info" => !empty($profile), "has_requester_courses" => !empty($courses),
            "detail" => ["user" => $profile], "requester_courses" => $courses,
            "profile_fields" => $details && $active ? array_values((new profile_fields())->for_ticket($item)) : [],
            "staff" => $staff, "can_reply" => $reply, "has_closed" => $item->has_closed(),
            "claimteams" => $staff ? ticket_distribution::claim_options($item, (int)$USER->id) : [],
            "canchange" => $staff && !$item->has_closed(),
            "canmarkresolved" => $reply && !$item->has_closed() && $item->get_status() !== ticket::STATUS_RESOLVED,
            "canmarkclosed" => $reply && !$item->has_closed(),
            "has_workflow" => $staff || ($reply && in_array($item->get_status(),
                [ticket::STATUS_RESOLVED, ticket::STATUS_CLOSED], true)),
            "workflowurl" => $workflow->out(true), "historyurl" => $workflow->out(true) . "#helpdesk-operational-history",
            "has_ticketdelete" => is_siteadmin(),
            "delete_url" => central_return::ticket_url($id, $returntoken, ["action" => "delete"])->out(true),
            "returnurl" => central_return::url($returntoken)->out(true), "ticketurl" => $url->out(true),
            "central" => $returntoken, "sesskey" => sesskey(), "expected" => ticket_history::fingerprint($item),
            "status_options" => ticket_workflow::options($item),
            "priority_options" => ticket::get_priority_options($item->get_priority()),
            "responses" => $data["responses"], "ticketfiles" => $ticketfiles,
            "allfiles" => $attachments["files"],
            "attachmentcount" => get_string("detailattachmentcount", "local_helpdesk", $attachments["total"]),
            "hasolderfiles" => ($attachments["page"] + 1) * conversation_query::PAGE_SIZE < $attachments["total"],
            "hasnewerfiles" => $attachments["page"] > 0,
            "olderfilesurl" => central_return::ticket_url($id, $returntoken, [
                "attachmentpage" => $attachments["page"] + 1, "conversationpage" => $data["page"],
                "snapshot" => $data["snapshot"],
            ])->out(true),
            "newerfilesurl" => central_return::ticket_url($id, $returntoken, [
                "attachmentpage" => max(0, $attachments["page"] - 1), "conversationpage" => $data["page"],
                "snapshot" => $data["snapshot"],
            ])->out(true),
            "conversationcount" => get_string("detailconversationcount", "local_helpdesk", $data["total"]),
            "hasolder" => ($data["page"] + 1) * conversation_query::PAGE_SIZE < $data["total"],
            "hasnewer" => $data["page"] > 0,
            "olderurl" => central_return::ticket_url($id, $returntoken, [
                "conversationpage" => $data["page"] + 1, "snapshot" => $data["snapshot"],
                "attachmentpage" => $attachments["page"],
            ])->out(true),
            "newerurl" => central_return::ticket_url($id, $returntoken, [
                "conversationpage" => max(0, $data["page"] - 1), "snapshot" => $data["snapshot"],
                "attachmentpage" => $attachments["page"],
            ])->out(true),
        ];
        $result["canclaim"] = !empty($result["claimteams"]);
        $result["claimunavailable"] = $staff && !$item->get_assigneduserid() && !$result["canclaim"]
            && in_array($item->get_status(), distribution_candidates::active_statuses(), true);
        if ($staff) {
            $department = $item->get_departmentid() ?: (int)($category->departmentid ?? 0);
            $team = $item->get_teamid();
            $agentid = $item->get_assigneduserid();
            $agent = $agentid ? $DB->get_record("user", ["id" => $agentid, "deleted" => 0]) : null;
            $result["departmentname"] = $department ? $DB->get_field("local_helpdesk_department", "name", ["id" => $department])
                : get_string("departmentnone", "local_helpdesk");
            $result["teamname"] = $team ? $DB->get_field("local_helpdesk_team", "name", ["id" => $team])
                : get_string("workflowunassigned", "local_helpdesk");
            $result["agentname"] = $agent ? fullname($agent) : get_string("workflowunassigned", "local_helpdesk");
        }
        $result["satisfaction"] = satisfaction::presentation($item, $returntoken);
        if (relationship_policy::allowed($item)) {
            $result["relationshipsurl"] = relationship_page::url($item, $returntoken)->out(true);
            $result["relationships"] = relationship_page::listing($item, $returntoken);
        }
        return $result;
    }

    /**
     * Update a property through the existing locked workflow, without a parallel policy.
     *
     * @param ticket $item Ticket.
     * @param string $property Property.
     * @param string $value New value.
     * @param string $expected Confirmation fingerprint.
     * @return void
     */
    public static function update(ticket $item, string $property, string $value, string $expected): void {
        global $USER;
        ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($property, $value, $expected, $USER) {
            access::require_manage_ticket($fresh);
            if (!hash_equals(ticket_history::fingerprint($fresh), $expected)) {
                throw new \moodle_exception("workflowstale", "local_helpdesk");
            }
            if ($fresh->has_closed()) {
                throw new \moodle_exception("workflowclosed", "local_helpdesk");
            }
            if ($property === "status") {
                ticket_workflow::apply($fresh, $value, (int)$USER->id);
            } else if ($property === "priority") {
                $fresh->change_priority($value);
            } else {
                throw new \invalid_parameter_exception("Invalid ticket property");
            }
        });
    }
}
