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
 * Ticket distribution and self-assignment.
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
 * Select candidates under the same routing lock as manual assignment.
 */
final class ticket_distribution {
    /**
     * Select a new ticket's automatic destination under the creation transaction.
     * No automatic assignment occurs if the category has ambiguous policies.
     *
     * @param ticket $item Newly inserted ticket.
     * @return array|null Team, assignee and next non-personal rotation cursor.
     */
    public static function choose(ticket $item): ?array {
        $teams = array_values(array_filter(distribution_candidates::teams($item), static function($team): bool {
            return in_array($team->distributionmode, [distribution_policy::ROUNDROBIN, distribution_policy::WORKLOAD], true);
        }));
        if (count($teams) !== 1) {
            return null;
        }
        $team = $teams[0];
        $rows = distribution_candidates::listing($item, $team);
        if (!$rows) {
            return null;
        }
        if ($team->distributionmode === distribution_policy::ROUNDROBIN) {
            $count = count($rows);
            $start = (int)$team->distributioncursor % $count;
            for ($i = 0; $i < $count; $i++) {
                $index = ($start + $i) % $count;
                if ($rows[$index]->eligible) {
                    return [$team, (int)$rows[$index]->userid, ($index + 1) % $count];
                }
            }
            return null;
        }
        $eligible = array_values(array_filter($rows, static fn($row) => $row->eligible));
        usort($eligible, static function($a, $b): int {
            return ((int)$a->workload <=> (int)$b->workload)
                ?: ((int)$a->lastassignment <=> (int)$b->lastassignment)
                ?: ((int)$a->userid <=> (int)$b->userid);
        });
        return $eligible ? [$team, (int)$eligible[0]->userid, (int)$team->distributioncursor] : null;
    }

    /**
     * Offer only teams in which the current staff member may claim the ticket.
     *
     * @param ticket $item Ticket.
     * @param int $userid Actor.
     * @return array
     */
    public static function claim_options(ticket $item, int $userid): array {
        $context = access::ticket_context($item);
        if (!$context || !access::can_manage_ticket($item, $context, $userid) || $item->get_assigneduserid()
                || !in_array($item->get_status(), distribution_candidates::active_statuses(), true)) {
            return [];
        }
        $options = [];
        foreach (distribution_candidates::teams($item) as $team) {
            if ((!$item->get_teamid() || $item->get_teamid() === (int)$team->id)
                    && distribution_candidates::eligible($item, $team, $userid)) {
                $options[] = ["id" => $team->id, "name" => $team->name];
            }
        }
        return $options;
    }

    /**
     * Atomically claim an unassigned active ticket, never overwrite another assignee.
     *
     * @param int $id Ticket ID.
     * @param int $teamid Team.
     * @param string $expected Workflow fingerprint.
     * @return void
     */
    public static function claim(int $id, int $teamid, string $expected): void {
        global $USER;
        ticket_lock::run($id, static function(ticket $item) use ($teamid, $expected, $USER) {
            access::require_manage_ticket($item);
            if (!hash_equals(ticket_history::fingerprint($item), $expected)) {
                throw new moodle_exception("workflowstale", "local_helpdesk");
            }
            $options = self::claim_options($item, (int)$USER->id);
            if (!in_array($teamid, array_map("intval", array_column($options, "id")), true)) {
                throw new moodle_exception("distributionunavailable", "local_helpdesk");
            }
            ticket_assignment::apply($item, (int)$item->get_categoryid(), $teamid, (int)$USER->id,
                (int)$USER->id, "claim");
        }, true);
    }
}
