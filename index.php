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
 * file
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use local_helpdesk\access;
use local_helpdesk\form\ticket_controller;
use local_helpdesk\model\category;
use local_helpdesk\model\category_users;
use local_helpdesk\model\ticket;

require_once(__DIR__ . "/../../config.php");
require_once(__DIR__ . "/lib.php");

global $DB, $OUTPUT, $PAGE, $USER;

$action = optional_param("action", "", PARAM_ALPHA);
$ticketid = optional_param("id", false, PARAM_INT);

$findpriority = optional_param("find_priority", false, PARAM_TEXT);
$findstatus = optional_param("find_status", false, PARAM_TEXT);
$findcategory = optional_param("find_category", false, PARAM_INT);
$courseid = optional_param("courseid", false, PARAM_INT);
$finduser = optional_param("find_user", false, PARAM_INT);
$search = optional_param("search", "", PARAM_TEXT);

$context = $courseid ? context_course::instance($courseid) : context_system::instance();
require_login();
$PAGE->set_context($context);
$PAGE->set_url(new moodle_url("/local/helpdesk/index.php"));

\local_helpdesk\mcp_banner::dismiss_if_requested($PAGE->url);
$PAGE->set_title(get_string("tickets", "local_helpdesk"));
$PAGE->set_heading(get_string("tickets", "local_helpdesk"));

$globalmanage = access::can_manage_all($context);
$hasticketmanage = access::is_staff($context);
$hasviewall = access::can_view_all($context);
$canlistothers = $hasviewall || access::has_scoped_access($context);
$cancreate = access::can_create($context);
$hascategorymanage = has_capability("local/helpdesk:categorymanage", $context);
if (!$cancreate && !$canlistothers) {
    throw new required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
}

\local_helpdesk\output\page::start();

// Add HelpDesk secondary nav.
if ($hasticketmanage) {
    \local_helpdesk\navigation::set_secondarynav();
} else {
    $PAGE->set_secondary_navigation(false);
}

$PAGE->navbar->add(get_string("tickets", "local_helpdesk"),
    new moodle_url("/local/helpdesk/"));

// Categories.
$categoryoptions = [];
if ($hasticketmanage) {
    $categorys = category::get_all(null, null, "name ASC");
    /** @var category $category */
    foreach ($categorys as $category) {

        $option = [
            "key" => $category->get_id(),
            "label" => $category->get_name(),
            "selected" => $findcategory == $category->get_id() ? "selected" : "",
        ];

        if ($globalmanage && $hascategorymanage) {
            $categoryoptions[] = $option;
        } else {
            if (access::can_manage_category((int)$category->get_id(), $context)) {
                $categoryoptions[] = $option;
            }
        }
    }
} else {
    $categorys = category::get_all(null, null, "name ASC");
    /** @var category $category */
    foreach ($categorys as $category) {
        $categoryoptions[] = [
            "key" => $category->get_id(),
            "label" => $category->get_name(),
            "selected" => $findcategory == $category->get_id() ? "selected" : "",
        ];
    }
}

if (count($categoryoptions) == 0 && $hascategorymanage) {
    redirect(new moodle_url("/local/helpdesk/categories.php?actionform=add"),
        get_string("createcategoryfirst", "local_helpdesk"), null, "warning");
}

$coursefullname = get_string("findcourse", "local_helpdesk");
if ($courseid) {
    $course = $DB->get_record("course", ["id" => $courseid]);
    if ($course && ($hasviewall || can_access_course($course, $USER))) {
        $coursefullname = $course->fullname;
    }
}
$userfullname = get_string("finduser", "local_helpdesk");
if ($finduser && $hasviewall) {
    $user = $DB->get_record("user", ["id" => $finduser]);
    if ($user) {
        $userfullname = fullname($user);
    }
}

$profilefields = new \local_helpdesk\local\profile_fields();
$profilefilter = $hasticketmanage ? optional_param_array("profile_filter", [], PARAM_ALPHANUM) : [];

$templatecontext = [
    "profile_headings" => $hasticketmanage ? array_values($profilefields->headings()) : [],
    "profile_filters" => [],
    "status_options" => ticket::get_status_options($findstatus, true),
    "priority_options" => ticket::get_priority_options($findpriority),
    "category_options" => $categoryoptions,
    "find_course" => \local_helpdesk\util\filter::create_filter_course($coursefullname, $courseid),
    "find_user" => $globalmanage ? \local_helpdesk\util\filter::create_filter_user($userfullname, $finduser) : "",
    "find_user_id" => $finduser ?: "",
    "has_user_filter" => $canlistothers,
    "has_globalmanage" => $globalmanage,
    "tickets" => [],

    "courseid" => $courseid,

    "search" => $search,

    "has_manage" => $hasticketmanage,
    "has_viewall" => $canlistothers,
    "can_create" => $cancreate,
    "has_categorymanage" => $hascategorymanage,
    "has_siteconfig" => has_capability("moodle/site:config", $context),
    "has_ticketdelete" => is_siteadmin(),
];

if ($action == "add") {
    if (!$cancreate) {
        throw new required_capability_exception($context, "local/helpdesk:view", "nopermissions", "");
    }
    $controller = new ticket_controller();
    $controller->insert_ticket();
} else if ($action == "edit") {
    $controller = new ticket_controller();
    $controller->update_ticket($ticketid);
} else {
    $params = [];
    if ($findpriority) {
        $params["priority"] = $findpriority;
    }
    if ($findstatus) {
        if ($findstatus != "all") {
            $params["status"] = $findstatus;
        }
    } else {
        $params[] = "status NOT IN('resolved','closed')";
    }
    if ($findcategory) {
        $params["categoryid"] = $findcategory;
    }
    if ($courseid) {
        $params["courseid"] = $courseid;
    }

    if ($canlistothers && $finduser) {
        $params["userid"] = $finduser;
    }

    $order = "
        CASE
            WHEN priority = 'urgent' THEN 1
            WHEN priority = 'high'   THEN 2
            WHEN priority = 'medium' THEN 3
            WHEN priority = 'low'    THEN 4
            ELSE 5
        END,
        CASE
            WHEN status = 'open'     THEN 1
            WHEN status = 'progress' THEN 2
            WHEN status = 'pending'  THEN 3
            WHEN status = 'onhold'   THEN 4
            WHEN status = 'resolved' THEN 5
            WHEN status = 'closed'   THEN 6
            ELSE 5
        END,
        createdat ASC";

    $wheres = [];
    $bound = [];
    foreach ($params as $key => $value) {
        if (is_int($key)) {
            $wheres[] = $value;
        } else {
            $wheres[] = "{$key} = :{$key}";
            $bound[$key] = $value;
        }
    }
    [$scope, $scopeparams] = \local_helpdesk\local\ticket_query::condition($context, (int)$USER->id);
    $wheres[] = $scope;
    $bound += $scopeparams;
    if (isset($search[2])) {
        $wheres[] = "(" . $DB->sql_like("subject", ":search1", false) . " OR "
            . $DB->sql_like("description", ":search2", false) . ")";
        $bound["search1"] = "%" . $DB->sql_like_escape($search) . "%";
        $bound["search2"] = $bound["search1"];
    }
    $tickets = \local_helpdesk\local\ticket_query::filter(
        ticket::get_all($wheres, $bound, $order), $context, (int)$USER->id
    );

    $profilevalues = [];
    if ($hasticketmanage && $profilefields->headings()) {
        foreach ($tickets as $ticket) {
            $profilevalues[$ticket->get_id()] = $profilefields->for_ticket($ticket);
        }
        $templatecontext["profile_filters"] = $profilefields->filters($profilevalues, $profilefilter);
    }

    /** @var ticket $ticket */
    foreach ($tickets as $ticket) {
        $values = $profilevalues[$ticket->get_id()] ?? [];
        if (!$profilefields->matches($values, $profilefilter)) {
            continue;
        }

        $user = $DB->get_record("user", ["id" => $ticket->get_userid()]);
        $course = $DB->get_record("course", ["id" => $ticket->get_courseid()], "id, fullname");

        $templatecontext["tickets"][] = [
            "user_picture" => (new user_picture($user))->get_url($PAGE),
            "user_fullname" => fullname($user),
            "profile_columns" => $hasticketmanage ? $profilefields->columns($values) : [],
            "course_fullname" => $course ? $course->fullname : "",
            "id" => $ticket->get_id(),
            "idkey" => $ticket->get_idkey(),
            "subject" => $ticket->get_subject(),
            "status" => $ticket->get_status(),
            "status_translated" => $ticket->get_status_translated(),
            "priority" => $ticket->get_priority(),
            "priority_translated" => $ticket->get_priority_translated(),
            "category" => $ticket->get_categoryid(),
            "category_translate" => $ticket->get_category()->get_name(),
            "createdat" => userdate($ticket->get_createdat(), get_string("strftimedatetimeshort", "langconfig")),
            "can_manage_ticket" => access::can_manage_ticket($ticket, $context),
            "has_ticketdelete" => is_siteadmin(),
            "delete_url" => new moodle_url("/local/helpdesk/ticket.php", [
                "id" => $ticket->get_idkey(),
                "action" => "delete",
            ]),
        ];
    }
}

\local_helpdesk\output\page::header();
if (\local_helpdesk\mcp_banner::should_show()) {
    echo \local_helpdesk\mcp_banner::render($OUTPUT, $PAGE->url);
}

if ($hasticketmanage) {
    $counts = \local_helpdesk\local\ticket_query::statistics($context, (int)$USER->id, (int)$courseid);
    $statuscounts = $counts["by_status"];
    $completed = ($statuscounts["closed"] ?? 0) + ($statuscounts["resolved"] ?? 0);
    $templatecontexttop = [
        "all_open_tickets" => $counts["total"] - $completed,
        "unanswered_tickets" => $statuscounts["open"] ?? 0,
        "completed_tickets" => $completed,
        "urgent_tickets" => $counts["urgent_open"],
    ];
    echo $OUTPUT->render_from_template("local_helpdesk/index-top", $templatecontexttop);
}
echo $OUTPUT->render_from_template("local_helpdesk/index", $templatecontext);
$PAGE->requires->js_call_amd("local_helpdesk/index", "init");

\local_helpdesk\output\page::finish();
