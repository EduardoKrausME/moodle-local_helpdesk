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
 * Helpdesk ticket model.
 *
 * @package   local_helpdesk
 * @copyright 2025 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\model;

/**
 * Ticket model.
 */
class ticket {

    /**
     * low
     */
    const PRIORITY_LOW = "low";
    /**
     * medium
     */
    const PRIORITY_MEDIUM = "medium";
    /**
     * high
     */
    const PRIORITY_HIGH = "high";
    /**
     * urgent
     */
    const PRIORITY_URGENT = "urgent";

    /**
     * open
     */
    const STATUS_OPEN = "open";
    /**
     * progress
     */
    const STATUS_PROGRESS = "progress";
    /** Waiting for the requester. */
    const STATUS_PENDING = "pending";
    /** Waiting for an internal dependency. */
    const STATUS_ONHOLD = "onhold";
    /**
     * resolved
     */
    const STATUS_RESOLVED = "resolved";
    /**
     * closed
     */
    const STATUS_CLOSED = "closed";

    /** @var int */
    protected $id;
    /** @var string */
    protected $idkey;
    /** @var int */
    protected $categoryid;
    /** @var int */
    protected $userid;
    /** @var int */
    protected $courseid;
    /** @var string */
    protected $subject;
    /** @var string */
    protected $description;
    /** @var string */
    protected $status;
    /** @var string */
    protected $priority;
    /** @var int */
    protected $createdat;
    /** @var int */
    protected $updatedat;
    /** @var int */
    protected $answeredat;
    /** @var int */
    protected $resolvedat;
    /** @var int */
    protected $closedat;
    /** @var int */
    protected $remindedat;

    /** @var int|null Operational department. */
    protected $departmentid;
    /** @var int|null Operational team. */
    protected $teamid;
    /** @var int|null Assigned agent. */
    protected $assigneduserid;
    /** @var int|null Assignment timestamp. */
    protected $assignedat;

    /** @var category|null */
    private $category;
    /** @var \stdClass|null */
    private $user;

    /**
     * Constructor.
     *
     * @param object|array $obj
     */
    public function __construct($obj) {
        foreach ($obj as $key => $value) {
            if (property_exists($this, $key)) {
                $this->$key = $value;
            }
        }
    }

    /**
     * Get ticket using the numeric database id or the public idkey.
     *
     * @param string|int $ticketid
     * @return ticket|null
     */
    public static function get_by_id($ticketid) {
        global $DB;

        if ($ticketid > 10000000) {
            $record = $DB->get_record("local_helpdesk_ticket", ["idkey" => $ticketid]);
        } else {
            $record = $DB->get_record("local_helpdesk_ticket", ["id" => $ticketid]);
        }

        return $record ? new self($record) : null;
    }

    /**
     * Get all tickets.
     *
     * @param array|string|null $wheres
     * @param array $params
     * @param string|null $order
     * @return array
     */
    public static function get_all($wheres = null, $params = [], $order = null) {
        return model_base::get_all("local_helpdesk_ticket", self::class, $wheres, $params, $order);
    }

    /**
     * Convert the model to a database record without cached relationship properties.
     *
     * @return \stdClass
     */
    private function to_record() {
        return (object)[
            "id" => $this->id,
            "idkey" => $this->idkey,
            "categoryid" => $this->categoryid,
            "userid" => $this->userid,
            "courseid" => $this->courseid,
            "subject" => $this->subject,
            "description" => $this->description,
            "status" => $this->status,
            "priority" => $this->priority,
            "createdat" => $this->createdat,
            "updatedat" => $this->updatedat,
            "answeredat" => $this->answeredat,
            "resolvedat" => $this->resolvedat,
            "closedat" => $this->closedat,
            "remindedat" => $this->remindedat,
        ];
    }

    /**
     * Save ticket.
     *
     * @return bool|int
     */
    public function save() {
        global $DB, $USER;

        if (!$this->userid) {
            $this->userid = $USER->id;
        }

        if ($this->id) {
            return $DB->update_record("local_helpdesk_ticket", $this->to_record());
        }

        $this->answeredat = (int)($this->answeredat ?? 0);
        $this->resolvedat = (int)($this->resolvedat ?? 0);
        $this->closedat = (int)($this->closedat ?? 0);
        $this->remindedat = (int)($this->remindedat ?? 0);

        // Serialise public key allocation to avoid collisions when tickets are created in the same second.
        $lock = \core\lock\lock_config::get_lock_factory("local_helpdesk_ticket")->get_lock("idkey", 10);
        if (!$lock) {
            throw new \moodle_exception("ticketkeybusy", "local_helpdesk");
        }
        try {
            $prefix = date("Ym");
            $suffix = (int)substr((string)time(), -6);
            for ($attempt = 0; $attempt < 1000000; $attempt++) {
                $this->idkey = $prefix . str_pad((string)(($suffix + $attempt) % 1000000), 6, "0", STR_PAD_LEFT);
                if (!$DB->record_exists("local_helpdesk_ticket", ["idkey" => $this->idkey])) {
                    $record = $this->to_record();
                    unset($record->id);
                    $this->id = $DB->insert_record("local_helpdesk_ticket", $record);
                    return $this->id;
                }
            }
            throw new \moodle_exception("ticketkeybusy", "local_helpdesk");
        } finally {
            $lock->release();
        }
    }

    /**
     * Delete ticket, responses and attached files.
     *
     * @return bool
     */
    public function delete() {
        global $DB;

        $context = \context_system::instance();
        $fs = get_file_storage();

        $responses = $DB->get_records("local_helpdesk_response", ["ticketid" => $this->id], "", "id");
        foreach ($responses as $response) {
            $fs->delete_area_files($context->id, "local_helpdesk", "response", $response->id);
        }

        $fs->delete_area_files($context->id, "local_helpdesk", "ticket", $this->id);
        $DB->delete_records("local_helpdesk_response", ["ticketid" => $this->id]);
        $DB->delete_records("local_helpdesk_ticket_history", ["ticketid" => $this->id]);
        $DB->delete_records("local_helpdesk_auto_job", ["ticketid" => $this->id]);
        $DB->delete_records("local_helpdesk_satisfaction", ["ticketid" => $this->id]);
        \local_helpdesk\local\ticket_relationship::delete_ticket((int)$this->id);
        return $DB->delete_records("local_helpdesk_ticket", ["id" => $this->id]);
    }

    /**
     * get_id
     *
     * @return int
     */
    public function get_id() {
        return $this->id;
    }

    /**
     * get_idkey
     *
     * @return string
     */
    public function get_idkey() {
        return $this->idkey;
    }

    /**
     * get_categoryid
     *
     * @return int
     */
    public function get_categoryid() {
        return $this->categoryid;
    }

    /**
     * get_category
     *
     * @return category|null
     * @throws \dml_exception
     */
    public function get_category() {
        global $DB;

        if ($this->category) {
            return $this->category;
        }

        $record = $DB->get_record("local_helpdesk_category", ["id" => $this->get_categoryid()], "*", MUST_EXIST);
        $this->category = new category($record);
        return $this->category;
    }

    /**
     * get_userid
     *
     * @return int
     */
    public function get_userid() {
        return $this->userid;
    }

    /**
     * get_user
     *
     * @return false|mixed|object|\stdClass|null
     * @throws \coding_exception
     * @throws \dml_exception
     */
    public function get_user() {
        global $DB;

        if ($this->user) {
            return $this->user;
        }

        if ((int)$this->userid === 0) {
            $this->user = (object)[
                "id" => 0,
                "firstname" => get_string("coresystem"),
                "lastname" => "",
                "email" => "",
            ];
            return $this->user;
        }

        $this->user = $DB->get_record("user", ["id" => $this->userid], "*", MUST_EXIST);
        return $this->user;
    }

    /**
     * get_courseid
     *
     * @return int
     */
    public function get_courseid() {
        return $this->courseid;
    }

    /**
     * get_subject
     *
     * @return string
     */
    public function get_subject() {
        return $this->subject;
    }

    /**
     * get_description
     *
     * @return string
     */
    public function get_description() {
        return $this->description;
    }

    /**
     * get_status
     *
     * @return string
     */
    public function get_status() {
        return $this->status;
    }

    /**
     * has_closed
     *
     * @return bool
     */
    public function has_closed() {
        return $this->get_status() === self::STATUS_CLOSED;
    }

    /**
     * get_status_options
     *
     * @param $selected
     * @param $addall
     * @return array[]
     * @throws \coding_exception
     */
    public static function get_status_options($selected, $addall = false) {
        $status = [
            ["key" => self::STATUS_OPEN, "label" => get_string("status_open", "local_helpdesk"),
                "selected" => $selected === self::STATUS_OPEN ? "selected" : ""],
            ["key" => self::STATUS_PROGRESS, "label" => get_string("status_progress", "local_helpdesk"),
                "selected" => $selected === self::STATUS_PROGRESS ? "selected" : ""],
            ["key" => self::STATUS_PENDING, "label" => get_string("status_pending", "local_helpdesk"),
                "selected" => $selected === self::STATUS_PENDING ? "selected" : ""],
            ["key" => self::STATUS_ONHOLD, "label" => get_string("status_onhold", "local_helpdesk"),
                "selected" => $selected === self::STATUS_ONHOLD ? "selected" : ""],
            ["key" => self::STATUS_RESOLVED, "label" => get_string("status_resolved", "local_helpdesk"),
                "selected" => $selected === self::STATUS_RESOLVED ? "selected" : ""],
            ["key" => self::STATUS_CLOSED, "label" => get_string("status_closed", "local_helpdesk"),
                "selected" => $selected === self::STATUS_CLOSED ? "selected" : ""],
        ];

        if ($addall) {
            $status[] = [
                "key" => "all",
                "label" => get_string("status_all", "local_helpdesk"),
                "selected" => $selected === "all" ? "selected" : "",
            ];
        }

        return $status;
    }

    /**
     * get_status_translated
     *
     * @return \lang_string|mixed|string
     */
    public function get_status_translated() {
        return self::status_translated($this->status);
    }

    /**
     * status_translated
     *
     * @param $status
     * @return \lang_string|mixed|string
     * @throws \coding_exception
     */
    public static function status_translated($status) {
        switch ($status) {
            case self::STATUS_OPEN:
                return get_string("status_open", "local_helpdesk");
            case self::STATUS_PROGRESS:
                return get_string("status_progress", "local_helpdesk");
            case self::STATUS_PENDING:
                return get_string("status_pending", "local_helpdesk");
            case self::STATUS_ONHOLD:
                return get_string("status_onhold", "local_helpdesk");
            case self::STATUS_RESOLVED:
                return get_string("status_resolved", "local_helpdesk");
            case self::STATUS_CLOSED:
                return get_string("status_closed", "local_helpdesk");
            default:
                return $status;
        }
    }

    /**
     * get_priority
     *
     * @return string
     */
    public function get_priority() {
        return $this->priority;
    }

    /**
     * get_priority_options
     *
     * @param $selected
     * @return array[]
     * @throws \coding_exception
     */
    public static function get_priority_options($selected) {
        return [
            ["key" => self::PRIORITY_LOW, "label" => get_string("priority_low", "local_helpdesk"),
                "selected" => $selected === self::PRIORITY_LOW ? "selected" : ""],
            ["key" => self::PRIORITY_MEDIUM, "label" => get_string("priority_medium", "local_helpdesk"),
                "selected" => $selected === self::PRIORITY_MEDIUM ? "selected" : ""],
            ["key" => self::PRIORITY_HIGH, "label" => get_string("priority_high", "local_helpdesk"),
                "selected" => $selected === self::PRIORITY_HIGH ? "selected" : ""],
            ["key" => self::PRIORITY_URGENT, "label" => get_string("priority_urgent", "local_helpdesk"),
                "selected" => $selected === self::PRIORITY_URGENT ? "selected" : ""],
        ];
    }

    /**
     * get_priority_translated
     *
     * @return \lang_string|mixed|string
     */
    public function get_priority_translated() {
        return self::priority_translated($this->priority);
    }

    /**
     * priority_translated
     *
     * @param $priority
     * @return \lang_string|mixed|string
     * @throws \coding_exception
     */
    public static function priority_translated($priority) {
        switch ($priority) {
            case self::PRIORITY_LOW:
                return get_string("priority_low", "local_helpdesk");
            case self::PRIORITY_MEDIUM:
                return get_string("priority_medium", "local_helpdesk");
            case self::PRIORITY_HIGH:
                return get_string("priority_high", "local_helpdesk");
            case self::PRIORITY_URGENT:
                return get_string("priority_urgent", "local_helpdesk");
            default:
                return $priority;
        }
    }

    /**
     * get_createdat
     *
     * @return int
     */
    public function get_createdat() {
        return $this->createdat;
    }

    /**
     * get_updatedat
     *
     * @return int
     */
    public function get_updatedat() {
        return $this->updatedat;
    }

    /**
     * get_answeredat
     *
     * @return int
     */
    public function get_answeredat() {
        return (int)$this->answeredat;
    }

    /**
     * get_resolvedat
     *
     * @return int
     */
    public function get_resolvedat() {
        return (int)$this->resolvedat;
    }

    /**
     * get_closedat
     *
     * @return int
     */
    public function get_closedat() {
        return (int)$this->closedat;
    }

    /**
     * get_remindedat
     *
     * @return int
     */
    public function get_remindedat() {
        return (int)$this->remindedat;
    }

    /**
     * set_categoryid
     *
     * @param $categoryid
     * @return void
     */
    public function set_categoryid($categoryid) {
        $this->categoryid = $categoryid;
        $this->category = null;
    }

    /**
     * set_userid
     *
     * @param $userid
     * @return void
     */
    public function set_userid($userid) {
        $this->userid = $userid;
        $this->user = null;
    }

    /**
     * set_subject
     *
     * @param $subject
     * @return void
     */
    public function set_subject($subject) {
        $this->subject = $subject;
    }

    /**
     * set_description
     *
     * @param $description
     * @return void
     */
    public function set_description($description) {
        $this->description = $description;
    }

    /**
     * set_status
     *
     * @param $status
     * @return void
     */
    public function set_status($status) {
        $this->status = $status;
    }

    /**
     * Change status and maintain status timestamps in one place.
     *
     * @param string $newstatus
     * @return bool
     */
    public function change_status($newstatus) {
        $changed = \local_helpdesk\local\ticket_workflow::transition((int)$this->id, $newstatus);
        $this->refresh();
        return $changed;
    }

    /**
     * Reload persisted state after an atomic workflow operation.
     *
     * @return void
     */
    public function refresh(): void {
        global $DB;
        $record = $DB->get_record("local_helpdesk_ticket", ["id" => $this->id], "*", MUST_EXIST);
        foreach ($record as $key => $value) {
            if (property_exists($this, $key)) {
                $this->$key = $value;
            }
        }
        $this->category = null;
        $this->user = null;
    }

    /**
     * Current stored operational department.
     *
     * @return int
     */
    public function get_departmentid(): int {
        return (int)$this->departmentid;
    }

    /**
     * Current operational team.
     *
     * @return int
     */
    public function get_teamid(): int {
        return (int)$this->teamid;
    }

    /**
     * Current assigned agent.
     *
     * @return int
     */
    public function get_assigneduserid(): int {
        return (int)$this->assigneduserid;
    }

    /**
     * Current assignment timestamp.
     *
     * @return int
     */
    public function get_assignedat(): int {
        return (int)$this->assignedat;
    }

    /**
     * All supported state identifiers.
     *
     * @return string[]
     */
    public static function statuses(): array {
        return [self::STATUS_OPEN, self::STATUS_PROGRESS, self::STATUS_PENDING, self::STATUS_ONHOLD,
            self::STATUS_RESOLVED, self::STATUS_CLOSED];
    }

    /**
     * set_priority
     *
     * @param $priority
     * @return void
     */
    public function set_priority($priority) {
        $this->priority = $priority;
    }

    /**
     * change_priority
     *
     * @param $newpriority
     * @param int|null $actor Explicit author, or current session user.
     * @return bool
     * @throws \coding_exception
     * @throws \invalid_parameter_exception
     */
    public function change_priority($newpriority, ?int $actor = null) {
        global $USER;
        $validpriorities = [self::PRIORITY_LOW, self::PRIORITY_MEDIUM, self::PRIORITY_HIGH, self::PRIORITY_URGENT];
        if (!in_array($newpriority, $validpriorities, true)) {
            throw new \invalid_parameter_exception("Invalid ticket priority");
        }

        if ($this->get_priority() === $newpriority) {
            return false;
        }

        $this->set_priority($newpriority);
        $this->set_updatedat(time());
        $this->save();

        $priority = self::priority_translated($newpriority);
        $savestatus = get_string("lognewpriority", "local_helpdesk", $priority);
        (new response([
            "ticketid" => $this->get_id(), "userid" => $actor ?? (int)($USER->id ?? 0),
            "type" => response::TYPE_STATUS, "message" => $savestatus, "createdat" => time(),
        ]))->save($this);
        return true;
    }

    /**
     * set_updatedat
     *
     * @param $updatedat
     * @return void
     */
    public function set_updatedat($updatedat) {
        $this->updatedat = $updatedat;
    }

    /**
     * set_answeredat
     *
     * @param $answeredat
     * @return void
     */
    public function set_answeredat($answeredat) {
        $this->answeredat = $answeredat;
    }

    /**
     * set_resolvedat
     *
     * @param $resolvedat
     * @return void
     */
    public function set_resolvedat($resolvedat) {
        $this->resolvedat = $resolvedat;
    }

    /**
     * set_closedat
     *
     * @param $closedat
     * @return void
     */
    public function set_closedat($closedat) {
        $this->closedat = $closedat;
    }

    /**
     * set_remindedat
     *
     * @param $remindedat
     * @return void
     */
    public function set_remindedat($remindedat) {
        $this->remindedat = $remindedat;
    }
}
