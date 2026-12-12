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
 * Structured automation rule configuration.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use core\lock\lock_config;
use local_helpdesk\access;
use local_helpdesk\model\ticket;

/**
 * Manage explicit, disabled-by-default rules with a real accountable executor.
 */
final class automation_rules {
    /** @var int Maximum active rules per event. */
    const MAX_RULES = 100;

    /**
     * Check the native management capability and global ticket management.
     *
     * @param int $userid Executor.
     * @return bool
     */
    public static function allowed(int $userid): bool {
        $context = context_system::instance();
        return access::can_manage_all($context, $userid)
            && has_capability("local/helpdesk:automationmanage", $context, $userid);
    }

    /**
     * Require rule management.
     *
     * @return void
     */
    public static function require_manage(): void {
        global $USER;
        if (!self::allowed((int)$USER->id)) {
            throw new \required_capability_exception(context_system::instance(),
                "local/helpdesk:automationmanage", "nopermissions", "");
        }
    }

    /**
     * Serialize rule edits, execution and privacy erasure.
     *
     * @return \core\lock\lock
     */
    public static function lock(): \core\lock\lock {
        $lock = lock_config::get_lock_factory("local_helpdesk_automation")->get_lock("rules", 10);
        if (!$lock) {
            throw new \moodle_exception("workflowbusy", "local_helpdesk");
        }
        return $lock;
    }

    /**
     * Read both global settings from the same database snapshot, bypassing per-request config caches.
     *
     * @return array
     */
    public static function state(): array {
        global $DB;
        $settings = $DB->get_records_select("config_plugins",
            "plugin = :plugin AND name IN (:enabled, :generation)",
            ["plugin" => "local_helpdesk", "enabled" => "automationenabled", "generation" => "automationgeneration"],
            "", "name, value");
        return ["enabled" => !empty($settings["automationenabled"]->value),
            "generation" => (int)($settings["automationgeneration"]->value ?? 0)];
    }

    /**
     * Supported event types.
     *
     * @return array
     */
    public static function events(): array {
        return ["created", "reply", "transition"];
    }

    /**
     * Validate structured conditions and a single allowlisted action.
     *
     * @param array $data Input values.
     * @return array
     */
    public static function normalise(array $data): array {
        global $DB;
        $name = \core_text::substr(trim(clean_param($data["name"], PARAM_TEXT)), 0, 100);
        $categoryid = (int)$data["categoryid"];
        $event = $data["eventtype"];
        $status = $data["matchstatus"];
        $priority = $data["matchpriority"];
        $previous = $data["previousstatus"];
        $unassigned = (int)$data["unassigned"];
        $order = (int)$data["sortorder"];
        $action = $data["actiontype"];
        $value = (string)$data["actionvalue"];
        if ($name === "" || !in_array($event, self::events(), true)
                || !$DB->record_exists("local_helpdesk_category", ["id" => $categoryid])
                || ($status !== "" && !in_array($status, ticket::statuses(), true))
                || ($previous !== "" && ($event !== "transition" || !in_array($previous, ticket::statuses(), true)))
                || ($priority !== "" && !in_array($priority, ["low", "medium", "high", "urgent"], true))
                || !in_array($unassigned, [0, 1], true) || $order < 0 || $order > 10000) {
            throw new \moodle_exception("automationinvalid", "local_helpdesk");
        }
        if ($action === "distribute") {
            $value = "";
        } else {
            if (!in_array($action, ["status", "priority", "category", "team", "agent"], true)) {
                throw new \moodle_exception("automationinvalid", "local_helpdesk");
            }
            $plan = bulk_operations::normalise($action, $value, 0, "automation");
            $value = in_array($action, ["category", "team", "agent"], true) ? (string)(int)$plan["value"] : $plan["value"];
            if (($action === "category" && !$DB->record_exists("local_helpdesk_category", ["id" => (int)$value]))
                    || ($action === "team" && (int)$value && !$DB->record_exists("local_helpdesk_team",
                        ["id" => (int)$value, "active" => 1]))
                    || ($action === "agent" && (int)$value && !access::eligible((int)$value))) {
                throw new \moodle_exception("automationinvalid", "local_helpdesk");
            }
        }
        return ["name" => $name, "categoryid" => $categoryid, "eventtype" => $event, "matchstatus" => $status,
            "matchpriority" => $priority, "previousstatus" => $previous, "unassigned" => $unassigned,
            "sortorder" => $order, "actiontype" => $action, "actionvalue" => $value];
    }

    /**
     * Get a rule visible to its manager or the site administrator.
     *
     * @param int $id Rule.
     * @return \stdClass
     */
    public static function get(int $id): \stdClass {
        global $DB, $USER;
        self::require_manage();
        $rule = $DB->get_record("local_helpdesk_auto_rule", ["id" => $id], "*", MUST_EXIST);
        if ((int)$rule->userid !== (int)$USER->id && !is_siteadmin()) {
            throw new \moodle_exception("automationinvalid", "local_helpdesk");
        }
        return $rule;
    }

    /**
     * Save a rule with optimistic confirmation; edits invalidate queued work.
     *
     * @param int $id Rule or zero.
     * @param array $data Structured values.
     * @param bool $enabled Explicit activation.
     * @param int $revision Expected revision.
     * @return int
     */
    public static function save(int $id, array $data, bool $enabled, int $revision = 0): int {
        global $DB, $USER;
        self::require_manage();
        $data = self::normalise($data);
        $lock = self::lock();
        try {
            self::require_manage();
            $old = $id ? self::get($id) : null;
            if ($old && (int)$old->revision !== $revision) {
                throw new \moodle_exception("workflowstale", "local_helpdesk");
            }
            if ($enabled && (!$old || !$old->enabled || $old->eventtype !== $data["eventtype"])
                    && $DB->count_records("local_helpdesk_auto_rule",
                        ["eventtype" => $data["eventtype"], "enabled" => 1]) >= self::MAX_RULES) {
                throw new \moodle_exception("automationinvalid", "local_helpdesk");
            }
            $record = (object)($data + ["userid" => $USER->id, "enabled" => (int)$enabled,
                "revision" => $old ? (int)$old->revision + 1 : 1, "timemodified" => time()]);
            if ($old) {
                $record->id = $id;
                $DB->update_record("local_helpdesk_auto_rule", $record);
                return $id;
            }
            $record->timecreated = time();
            return (int)$DB->insert_record("local_helpdesk_auto_rule", $record);
        } finally {
            $lock->release();
        }
    }

    /**
     * Remove a rule after explicit confirmation.
     *
     * @param int $id Rule.
     * @param int $revision Expected revision.
     * @return void
     */
    public static function delete(int $id, int $revision): void {
        global $DB;
        $lock = self::lock();
        try {
            $rule = self::get($id);
            if ((int)$rule->revision !== $revision) {
                throw new \moodle_exception("workflowstale", "local_helpdesk");
            }
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->delete_records("local_helpdesk_auto_rule", ["id" => $id]);
                $DB->execute("UPDATE {local_helpdesk_auto_job} SET outcome = :cancelled, timemodified = :now
                    WHERE ruleid = :rule AND outcome = :pending",
                    ["cancelled" => "cancelled", "now" => time(), "rule" => $id, "pending" => "pending"]);
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Toggle global automation, invalidating queued rules on a stop.
     *
     * @param bool $enabled New state.
     * @return void
     */
    public static function toggle(bool $enabled): void {
        global $DB;
        self::require_manage();
        if (!is_siteadmin()) {
            throw new \required_capability_exception(context_system::instance(), "moodle/site:config", "nopermissions", "");
        }
        $lock = self::lock();
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                if (!$enabled) {
                    $generation = self::state()["generation"] + 1;
                    set_config("automationgeneration", $generation, "local_helpdesk");
                    $DB->execute("UPDATE {local_helpdesk_auto_rule} SET revision = revision + 1");
                    $DB->execute("UPDATE {local_helpdesk_auto_job} SET outcome = :cancelled, timemodified = :now
                        WHERE outcome = :pending", ["cancelled" => "cancelled", "now" => time(), "pending" => "pending"]);
                }
                set_config("automationenabled", (int)$enabled, "local_helpdesk");
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Erase authored rules and rules targeting the approved user, including queued executions.
     *
     * @param int $userid Approved user.
     * @return void
     */
    public static function delete_user(int $userid): void {
        global $DB;
        $lock = self::lock();
        try {
            $rules = $DB->get_records_select("local_helpdesk_auto_rule",
                "userid = :owner OR (actiontype = :type AND actionvalue = :target)",
                ["owner" => $userid, "type" => "agent", "target" => (string)$userid], "id", "id");
            if ($rules) {
                $DB->delete_records_list("local_helpdesk_auto_job", "ruleid", array_keys($rules));
                $DB->delete_records_list("local_helpdesk_auto_rule", "id", array_keys($rules));
            }
            $DB->delete_records("local_helpdesk_auto_job", ["userid" => $userid]);
        } finally {
            $lock->release();
        }
    }
}
