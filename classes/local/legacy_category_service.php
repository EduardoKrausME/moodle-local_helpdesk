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
 * Legacy category recipient maintenance.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use context_system;
use core\lock\lock_config;
use local_helpdesk\access;
use moodle_exception;

/**
 * Preserve existing category relationships without implicitly granting global roles.
 */
final class legacy_category_service {
    /**
     * Change selected category recipients under the common organisational lock.
     *
     * @param int $categoryid Category ID.
     * @param array $userids User IDs.
     * @param bool $add Add or remove.
     * @return void
     */
    public static function change(int $categoryid, array $userids, bool $add): void {
        global $DB;
        $context = context_system::instance();
        require_capability("local/helpdesk:categorymanage", $context);
        $lock = lock_config::get_lock_factory("local_helpdesk_department")->get_lock("management", 10);
        if (!$lock) {
            throw new moodle_exception("departmentbusy", "local_helpdesk");
        }
        try {
            $transaction = $DB->start_delegated_transaction();
            try {
                $DB->get_record("local_helpdesk_category", ["id" => $categoryid], "id", MUST_EXIST);
                $roleid = $DB->get_field("role", "id", ["shortname" => "helpdesk"]);
                foreach (array_unique($userids) as $userid) {
                    $userid = (int)$userid;
                    $params = ["categoryid" => $categoryid, "userid" => $userid];
                    if ($add) {
                        if (!access::eligible($userid)) {
                            throw new moodle_exception("teaminvaliduser", "local_helpdesk");
                        }
                        if (!$DB->record_exists("local_helpdesk_category_user", $params)) {
                            $DB->insert_record("local_helpdesk_category_user", (object)($params + ["createdat" => time()]));
                        }
                    } else {
                        $DB->delete_records("local_helpdesk_category_user", $params);
                        if ($roleid && !$DB->record_exists("local_helpdesk_category_user", ["userid" => $userid])) {
                            role_unassign($roleid, $userid, $context->id, "local_helpdesk", 0);
                        }
                    }
                }
                $transaction->allow_commit();
            } catch (\Throwable $exception) {
                $transaction->rollback($exception);
            }
        } finally {
            $lock->release();
        }
    }
}
