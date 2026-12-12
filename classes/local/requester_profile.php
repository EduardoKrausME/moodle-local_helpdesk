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
 * Privacy-aware requester profile for Helpdesk.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_course;
use context_user;
use local_helpdesk\access;
use local_helpdesk\model\ticket;
use moodle_url;

/**
 * Keep ticket authority separate from permission to inspect academic and profile data.
 */
final class requester_profile {
    /**
     * Return only profile data visible through Moodle's native user APIs.
     *
     * @param ticket $ticket Authorised ticket.
     * @return array
     */
    public static function details(ticket $ticket): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . "/user/lib.php");
        $context = access::ticket_context($ticket);
        if (!$context || !access::can_view_ticket($ticket, $context)
                || ((int)$ticket->get_userid() !== (int)$USER->id && !access::can_manage_ticket($ticket, $context))
                || !$ticket->get_userid()) {
            return [];
        }

        $user = $ticket->get_user();
        if (!$user || $user->deleted) {
            return [];
        }
        $course = $ticket->get_courseid() ? get_course($ticket->get_courseid()) : null;
        $own = (int)$USER->id === (int)$user->id;
        $fields = ["email", "phone1", "phone2", "city", "country", "lang", "lastaccess"];
        $details = [];
        if ($own) {
            $details = array_intersect_key((array)$user, array_flip($fields));
        } else if ($course && can_access_course($course, $USER) && groups_user_groups_visible($course, $user->id)
                && self::can_view_profile($user, $course)) {
            $details = self::user_details($user, $course, $fields) ?? [];
        } else if (has_capability("moodle/user:viewdetails", context_user::instance($user->id))
                && self::can_view_profile($user)) {
            $details = self::user_details($user, null, $fields) ?? [];
        }
        $details = array_intersect_key($details, array_flip($fields));
        if (!empty($details["lastaccess"])) {
            $details["lastaccess"] = userdate($details["lastaccess"]);
        }
        return $details;
    }

    /**
     * List only enrolments the current viewer is authorised to inspect.
     *
     * @param ticket $ticket Authorised ticket.
     * @return array
     */
    public static function courses(ticket $ticket): array {
        global $CFG, $USER;
        require_once($CFG->dirroot . "/user/lib.php");
        $context = access::ticket_context($ticket);
        $own = (int)$ticket->get_userid() === (int)$USER->id;
        if (!$context || !access::can_view_ticket($ticket, $context)
                || (!$own && !access::can_manage_ticket($ticket, $context)) || !$ticket->get_userid()) {
            return [];
        }

        $user = $ticket->get_user();
        if (!$user || $user->deleted) {
            return [];
        }
        $rows = [];
        foreach (enrol_get_all_users_courses($user->id) as $course) {
            $coursecontext = context_course::instance($course->id);
            if (!can_access_course($course, $USER)) {
                continue;
            }
            if (!$own && (!has_capability("moodle/course:enrolreview", $coursecontext)
                    || !groups_user_groups_visible($course, $user->id) || !self::can_view_profile($user, $course))) {
                continue;
            }
            $rows[] = [
                "fullname" => format_string($course->fullname, true, ["context" => $coursecontext]),
                "url" => (new moodle_url("/course/view.php", ["id" => $course->id]))->out(true),
            ];
        }
        return $rows;
    }

    /**
     * Use the current native profile permission API when available.
     *
     * @param \stdClass $user Profile owner.
     * @param \stdClass|null $course Optional course.
     * @return bool
     */
    private static function can_view_profile(\stdClass $user, ?\stdClass $course = null): bool {
        if (method_exists(\core\user::class, "can_view_profile")) {
            return \core\user::can_view_profile($user, $course);
        }
        return user_can_view_profile($user, $course);
    }

    /**
     * Obtain only the requested fields through the appropriate native API.
     *
     * @param \stdClass $user Profile owner.
     * @param \stdClass|null $course Optional course.
     * @param array $fields Requested fields.
     * @return array|null
     */
    private static function user_details(\stdClass $user, ?\stdClass $course, array $fields): ?array {
        if (method_exists(\core\user::class, "get_user_details")) {
            return \core\user::get_user_details($user, $course, $fields);
        }
        return user_get_user_details($user, $course, $fields);
    }
}
