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
 * Confirmable write tools for Helpdesk.
 *
 * @package local_helpdesk
 * @copyright 2026 Eduardo Kraus
 * @license http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\mcp;

use context;
use context_course;
use context_system;
use local_helpdesk\access;
use local_helpdesk\mail\ticket_mail;
use local_helpdesk\local\ticket_assignment;
use local_helpdesk\local\ticket_lock;
use local_helpdesk\local\ticket_workflow;
use local_helpdesk\model\ticket;
use local_mcp\exception\api_exception;
use local_mcp\security\authenticated_identity;
use local_mcp\write\tool\base_tool;

/**
 * Discrete operations with independent MCP schemas, permissions and confirmations.
 */
final class write_tool extends base_tool {
    /** @var string */
    private string $operation;

    /**
     * Construct the tool.
     *
     * @param string $operation Parameter value.
     */
    public function __construct(string $operation) {
        $this->operation = $operation;
    }

    /**
     * Return the MCP tool name.
     *
     * @return string Result.
     */
    public function get_name(): string {
        return 'helpdesk_' . $this->operation;
    }

    /**
     * Return the tool title.
     *
     * @return string Result.
     */
    public function get_title(): string {
        $names = [
            'create_ticket' => 'Create Helpdesk ticket',
            'reply_ticket' => 'Reply to Helpdesk ticket',
            'update_ticket' => 'Change Helpdesk ticket status, priority or category',
        ];
        return $names[$this->operation];
    }

    /**
     * Explain the MCP operation.
     *
     * @return string Result.
     */
    public function get_description(): string {
        $descriptions = [
            'create_ticket' => 'Open a Helpdesk ticket as the connected user, with optional course ID. '
                . 'Triggers the same notification emails as the Helpdesk form.',
            'reply_ticket' => 'Add a message as the connected user to an open ticket that they own or manage. '
                . 'Automatically advances the first support reply to in progress and sends emails.',
            'update_ticket' => 'Support users can change status, priority or category. '
                . 'Status and priority updates use Helpdesk model audit history.',
        ];
        return $descriptions[$this->operation];
    }

    /**
     * Return the required Moodle capability.
     *
     * @return string Result.
     */
    public function get_required_capability(): string {
        switch ($this->operation) {
            case 'create_ticket':
            case 'reply_ticket':
                return 'local/helpdesk:view';
            case 'update_ticket':
                // The exact write authority is enforced against the target and destination in validate_input().
                return "local/helpdesk:view";
        }
        throw new \coding_exception('Unknown Helpdesk MCP tool.');
    }

    /**
     * Resolve the Moodle permission context.
     *
     * @param array $arguments Validated input arguments.
     * @return context Result.
     */
    public function resolve_context(array $arguments): context {
        return context_system::instance();
    }

    /**
     * Return the input JSON schema.
     *
     * @return array Result.
     */
    public function get_input_schema(): array {
        switch ($this->operation) {
            case 'create_ticket':
                return $this->object_schema([
                    'categoryid' => ['type' => 'integer', 'minimum' => 1],
                    'courseid' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Optional related course.'],
                    'subject' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 255],
                    'description' => ['type' => 'string', 'minLength' => 1,
                        'description' => 'Ticket description; sanitized HTML is allowed.'],
                    'priority' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'urgent']],
                ], ['categoryid', 'subject', 'description']);
            case 'reply_ticket':
                return $this->object_schema([
                    'ticketid' => ['type' => 'integer', 'minimum' => 1],
                    'message' => ['type' => 'string', 'minLength' => 1,
                        'description' => 'Response text; sanitized HTML is allowed.'],
                ], ['ticketid', 'message']);
            case 'update_ticket':
                return $this->object_schema([
                    'ticketid' => ['type' => 'integer', 'minimum' => 1],
                    'status' => ['type' => 'string', 'enum' => ticket::statuses()],
                    'priority' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'urgent']],
                    'categoryid' => ['type' => 'integer', 'minimum' => 1],
                    "reason" => ["type" => "string", "maxLength" => 1000, "description" => "Required when reopening."],
                ], ['ticketid']);
        }
        throw new \coding_exception('Unknown Helpdesk MCP tool.');
    }

    /**
     * Whether previews are supported.
     *
     * @return bool Result.
     */
    public function supports_dry_run(): bool {
        return true;
    }

    /**
     * Preview the requested write operation without changes.
     *
     * @param array $arguments Validated input arguments.
     * @param authenticated_identity $identity Authenticated MCP user.
     * @return array Result.
     */
    public function preview(array $arguments, authenticated_identity $identity): array {
        $this->validate_input($arguments, $identity);
        $result = ['operation' => $this->get_name(), 'requires_confirmation' => true];
        foreach (["ticketid", "categoryid", "courseid", "status", "priority", "subject", "reason"] as $field) {
            if (isset($arguments[$field])) {
                $result[$field] = $arguments[$field];
            }
        }
        $result['will_send_notifications'] = in_array($this->operation,
            ['create_ticket', 'reply_ticket'], true);
        return $result;
    }

    /**
     * Run the authenticated MCP operation.
     *
     * @param array $arguments Validated input arguments.
     * @param authenticated_identity $identity Authenticated MCP user.
     * @return array Result.
     */
    public function execute(array $arguments, authenticated_identity $identity): array {
        $this->validate_input($arguments, $identity);
        switch ($this->operation) {
            case 'create_ticket':
                return $this->create_ticket($arguments, $identity);
            case 'reply_ticket':
                return $this->reply_ticket($arguments, $identity);
            case 'update_ticket':
                return $this->update_ticket($arguments, $identity);
        }
        throw new \coding_exception('Unknown Helpdesk MCP tool.');
    }

    /**
     * Verify inputs and enforce additional permissions.
     *
     * @param array $arguments Validated input arguments.
     * @param authenticated_identity $identity Authenticated MCP user.
     * @return void Result.
     */
    private function validate_input(array $arguments, authenticated_identity $identity): void {
        global $DB;

        if (!access::eligible($identity->userid)
                || !has_capability("local/helpdesk:view", context_system::instance(), $identity->userid)) {
            throw new api_exception("permission_denied", 403);
        }
        // The inherited "view" permission must not let read-only staff mutate tickets through MCP.
        if ($this->operation === 'create_ticket'
                && !access::can_create(context_system::instance(), $identity->userid)) {
            throw new api_exception('permission_denied', 403);
        }

        if ($this->operation === 'create_ticket') {
            $categoryid = (int)($arguments['categoryid'] ?? 0);
            if (!$categoryid || !$DB->record_exists('local_helpdesk_category', ['id' => $categoryid])) {
                throw new api_exception('invalid_category', 400);
            }
            $title = trim(clean_param((string)($arguments['subject'] ?? ''), PARAM_TEXT));
            if ($title === '' || strlen($title) > 255) {
                throw new api_exception('invalid_title', 400);
            }
            if (trim(strip_tags((string)($arguments['description'] ?? ''))) === '') {
                throw new api_exception('invalid_description', 400);
            }
        }

        if ($this->operation === 'create_ticket') {
            self::assert_priority($arguments['priority'] ?? 'medium');
            $courseid = (int)($arguments['courseid'] ?? 0);
            if ($courseid) {
                $coursecontext = context_course::instance($courseid, MUST_EXIST);
                if (!access::can_create($coursecontext, $identity->userid)
                        || !can_access_course(get_course($courseid), $identity->userid, "", true)) {
                    throw new api_exception('permission_denied', 403);
                }
            }
        }

        if (in_array($this->operation, ['reply_ticket', 'update_ticket'], true)) {
            $item = self::require_ticket((int)($arguments['ticketid'] ?? 0));
            if ($this->operation === 'reply_ticket') {
                read_tool::assert_ticket_access(
                    (int)$item->get_userid(), $identity, (int)$item->get_courseid(), (int)$item->get_categoryid()
                );
                $ticketcontext = $item->get_courseid()
                    ? context_course::instance((int)$item->get_courseid(), MUST_EXIST)
                    : context_system::instance();
                if (!access::can_reply($item, $ticketcontext, $identity->userid)) {
                    throw new api_exception('permission_denied', 403);
                }
                if ($item->get_status() === ticket::STATUS_CLOSED) {
                    throw new api_exception('ticket_closed', 409);
                }
                if (trim(strip_tags((string)($arguments['message'] ?? ''))) === '') {
                    throw new api_exception('invalid_message', 400);
                }
            } else {
                $actual = access::ticket_context($item);
                if (!$actual || !access::can_manage_ticket($item, $actual, $identity->userid)
                        || (isset($arguments["categoryid"])
                            && !access::can_manage_category((int)$arguments["categoryid"], $actual, $identity->userid))) {
                    throw new api_exception("permission_denied", 403);
                }
                if (!isset($arguments['status']) && !isset($arguments['priority']) &&
                        !isset($arguments['categoryid'])) {
                    throw new api_exception('no_changes', 400);
                }
                if (isset($arguments['status']) && !in_array($arguments['status'],
                        ticket::statuses(), true)) {
                    throw new api_exception('invalid_status', 400);
                }
                if ($item->has_closed() && isset($arguments["categoryid"])
                        && (int)$arguments["categoryid"] !== (int)$item->get_categoryid()
                        && ($arguments["status"] ?? "") !== ticket::STATUS_PROGRESS) {
                    throw new api_exception("ticket_closed", 409);
                }
                if (isset($arguments["status"])) {
                    try {
                        ticket_workflow::validate($item, $arguments["status"], $identity->userid, $arguments["reason"] ?? "");
                    } catch (\moodle_exception $exception) {
                        throw new api_exception("invalid_transition", 409);
                    }
                }
                if (isset($arguments['priority'])) {
                    self::assert_priority($arguments['priority']);
                }
                if (isset($arguments['categoryid']) &&
                        !$DB->record_exists('local_helpdesk_category',
                        ['id' => (int)$arguments['categoryid']])) {
                    throw new api_exception('invalid_category', 400);
                }
            }
        }
    }

    /**
     * Fetch an existing ticket.
     *
     * @param int $ticketid Parameter value.
     * @return ticket Result.
     */
    private static function require_ticket(int $ticketid): ticket {
        $item = $ticketid > 0 ? ticket::get_by_id($ticketid) : null;
        if (!$item) {
            throw new api_exception('ticket_not_found', 404);
        }
        return $item;
    }

    /**
     * Validate the ticket priority.
     *
     * @param string $priority Parameter value.
     * @return void Result.
     */
    private static function assert_priority(string $priority): void {
        if (!in_array($priority, ['low', 'medium', 'high', 'urgent'], true)) {
            throw new api_exception('invalid_priority', 400);
        }
    }

    /**
     * Create a new ticket and send notifications.
     *
     * @param array $arguments Validated input arguments.
     * @param authenticated_identity $identity Authenticated MCP user.
     * @return array Result.
     */
    private function create_ticket(array $arguments, authenticated_identity $identity): array {
        $now = time();
        $item = new ticket([
            'userid' => $identity->userid,
            'courseid' => (int)($arguments['courseid'] ?? 0),
            'categoryid' => (int)$arguments['categoryid'],
            'subject' => trim(clean_param($arguments['subject'], PARAM_TEXT)),
            'description' => clean_param($arguments['description'], PARAM_CLEANHTML),
            'status' => ticket::STATUS_OPEN,
            'priority' => $arguments['priority'] ?? ticket::PRIORITY_MEDIUM,
            'createdat' => $now,
            'updatedat' => $now,
        ]);
        \local_helpdesk\local\ticket_assignment::create($item, (int)$identity->userid);
        (new ticket_mail())->send_ticket($item);
        return ['id' => (int)$item->get_id(), 'idkey' => (int)$item->get_idkey(),
            'status' => $item->get_status(), 'created' => true];
    }

    /**
     * Add a reply with the normal ticket lifecycle.
     *
     * @param array $arguments Validated input arguments.
     * @param authenticated_identity $identity Authenticated MCP user.
     * @return array Result.
     */
    private function reply_ticket(array $arguments, authenticated_identity $identity): array {
        $item = self::require_ticket((int)$arguments["ticketid"]);
        [$item, $reply] = ticket_lock::run((int)$item->get_id(),
            static function(ticket $fresh) use ($arguments, $identity): array {
                $context = access::ticket_context($fresh);
                if (!$context || !access::can_reply($fresh, $context, $identity->userid)) {
                    throw new api_exception("permission_denied", 403);
                }
                if ($fresh->has_closed()) {
                    throw new api_exception("ticket_closed", 409);
                }
                $reply = ticket_workflow::reply($fresh, $identity->userid, clean_param($arguments["message"], PARAM_CLEANHTML));
                return [$fresh, $reply];
            });
        (new ticket_mail())->send_response($item, $reply);
        return ["id" => (int)$reply->get_id(), "ticketid" => (int)$item->get_id(),
            "status" => $item->get_status(), "created" => true];
    }

    /**
     * Apply ticket changes with audit history.
     *
     * @param array $arguments Validated input arguments.
     * @param authenticated_identity $identity Authenticated MCP user.
     * @return array Result.
     */
    private function update_ticket(array $arguments, authenticated_identity $identity): array {
        $item = self::require_ticket((int)$arguments["ticketid"]);
        return ticket_lock::run((int)$item->get_id(), static function(ticket $fresh) use ($arguments, $identity): array {
            $actor = $identity->userid;
            $actual = access::ticket_context($fresh);
            if (!$actual || !access::can_manage_ticket($fresh, $actual, $actor)
                    || (isset($arguments["categoryid"])
                        && !access::can_manage_category((int)$arguments["categoryid"], $actual, $actor))) {
                throw new api_exception("permission_denied", 403);
            }
            $changed = [];
            $transfer = isset($arguments["categoryid"]) && (int)$fresh->get_categoryid() !== (int)$arguments["categoryid"];
            $transferfirst = $transfer && ($arguments["status"] ?? "") === ticket::STATUS_CLOSED && !$fresh->has_closed();
            // A combined update must transfer before closing; reopening a closed ticket must precede transfer.
            if ($transferfirst) {
                ticket_assignment::apply($fresh, (int)$arguments["categoryid"], 0, 0, $actor, $arguments["reason"] ?? "");
            }
            if (isset($arguments["status"])) {
                try {
                    if (ticket_workflow::apply($fresh, $arguments["status"], $actor, $arguments["reason"] ?? "")) {
                        $changed[] = "status";
                    }
                } catch (\moodle_exception $exception) {
                    throw new api_exception("invalid_transition", 409);
                }
            }
            if (isset($arguments["priority"]) && $fresh->change_priority($arguments["priority"], $actor)) {
                $changed[] = "priority";
            }
            if ($transfer) {
                if (!$transferfirst) {
                    ticket_assignment::apply($fresh, (int)$arguments["categoryid"], 0, 0, $actor, $arguments["reason"] ?? "");
                }
                $changed[] = "categoryid";
            }
            return ["id" => (int)$fresh->get_id(), "idkey" => (int)$fresh->get_idkey(),
                "status" => $fresh->get_status(), "priority" => $fresh->get_priority(),
                "categoryid" => (int)$fresh->get_categoryid(), "changed" => $changed];
        }, isset($arguments["categoryid"]));
    }
}
