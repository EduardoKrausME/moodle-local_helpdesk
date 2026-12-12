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
 * Authorised satisfaction submission and presentation.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Requester-only write policy and scoped individual review.
 */
final class satisfaction {
    /**
     * Store one voluntary rating using the existing ticket lock and unique cycle.
     *
     * @param int $ticketid Internal ticket ID.
     * @param int $cycle Expected cycle number.
     * @param int $rating Rating between one and five.
     * @param string $feedback Optional plain text.
     * @return void
     */
    public static function submit(int $ticketid, int $cycle, int $rating, string $feedback): void {
        global $USER, $DB;
        if ($rating < 1 || $rating > 5 || \core_text::strlen($feedback) > 2000) {
            throw new \moodle_exception("satisfactioninvalid", "local_helpdesk");
        }
        $feedback = trim(clean_param($feedback, PARAM_TEXT));
        ticket_lock::run($ticketid, static function(ticket $item) use ($cycle, $rating, $feedback, $USER, $DB) {
            $offer = satisfaction_cycle::current($item);
            if (!$offer || (int)$offer->cycle !== $cycle || !satisfaction_cycle::eligible($item, $offer, (int)$USER->id)) {
                throw new \moodle_exception("satisfactionunavailable", "local_helpdesk");
            }
            $DB->update_record("local_helpdesk_satisfaction", (object)[
                "id" => $offer->id, "rating" => $rating, "feedback" => $feedback === "" ? null : $feedback,
                "timecreated" => time(), "invite" => $offer->invite ?: 2,
            ]);
            \local_helpdesk\event\satisfaction_created::create([
                "context" => access::ticket_context($item), "objectid" => $offer->id, "userid" => $USER->id,
            ])->trigger();
        });
    }

    /**
     * A staff reviewer needs current access and access to the snapshot category.
     *
     * @param ticket $item Ticket.
     * @param \stdClass $cycle Offer.
     * @param int $actor Viewer.
     * @return bool
     */
    public static function can_review(ticket $item, \stdClass $cycle, int $actor): bool {
        global $DB;
        $context = access::ticket_context($item);
        if ((int)$cycle->ticketid !== (int)$item->get_id() || !$context
                || !access::can_manage_ticket($item, $context, $actor)
                || !has_capability("local/helpdesk:viewsatisfaction", $context, $actor)
                || !access::can_manage_category((int)$cycle->categoryid, $context, $actor)) {
            return false;
        }
        if (access::can_manage_all($context, $actor)) {
            return true;
        }
        // A category can move departments after an unassigned ticket was resolved.
        // A scoped grant over the current category must not disclose another department's historical feedback.
        $category = $DB->get_record("local_helpdesk_category", ["id" => $cycle->categoryid], "id, departmentid");
        return $category && (int)$category->departmentid === (int)$cycle->departmentid;
    }

    /**
     * Prepare escaped Mustache values; no survey is disclosed to unauthorised staff.
     *
     * @param ticket $item Ticket.
     * @param string $returntoken Central state.
     * @return array
     */
    public static function presentation(ticket $item, string $returntoken): array {
        global $DB, $USER;
        $actor = (int)$USER->id;
        $context = access::ticket_context($item);
        if (!$context || !access::can_view_ticket($item, $context, $actor)) {
            return [];
        }
        $current = satisfaction_cycle::current($item);
        $owner = $actor === (int)$item->get_userid();
        $canrate = $current && satisfaction_cycle::eligible($item, $current, $actor);
        $ratings = [];
        if ($owner || (access::can_manage_ticket($item, $context, $actor)
                && has_capability("local/helpdesk:viewsatisfaction", $context, $actor))) {
            $records = $DB->get_records_select("local_helpdesk_satisfaction", "ticketid = :ticket AND rating IS NOT NULL",
                ["ticket" => $item->get_id()], "cycle DESC", "*", 0, 25);
            foreach ($records as $record) {
                if (($owner && (int)$record->userid === $actor) || self::can_review($item, $record, $actor)) {
                    $ratings[] = ["cycle" => $record->cycle, "rating" => $record->rating,
                        "feedback" => $record->feedback, "date" => userdate($record->timecreated)];
                }
            }
        }
        if (!$canrate && !$ratings) {
            return [];
        }
        return ["canrate" => $canrate, "cycle" => $current->cycle ?? 0,
            "idkey" => $item->get_idkey(), "central" => $returntoken, "sesskey" => sesskey(),
            "url" => (new \moodle_url("/local/helpdesk/ticket.php"))->out(false),
            "expires" => $canrate ? userdate($current->expiresat) : "", "ratings" => $ratings,
            "choices" => array_map(static fn($n) => ["value" => $n,
                "label" => get_string("satisfactionrating" . $n, "local_helpdesk")], range(1, 5))];
    }
}
