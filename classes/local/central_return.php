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
 * Safe navigation back to the ticket central.
 *
 * @package   local_helpdesk
 * @copyright 2026 Eduardo Kraus {@link https://eduardokraus.com}
 * @license   http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_helpdesk\local;

use moodle_url;

/**
 * Carry normalised filters, never a caller-supplied destination URL.
 */
final class central_return {
    /**
     * Encode the current central state.
     *
     * @param array $filters Normalised filters.
     * @param int $page Central page.
     * @return string
     */
    public static function encode(array $filters, int $page): string {
        $json = json_encode(["filters" => ticket_filters::normalise($filters, true), "page" => max(0, $page)]);
        if (!$json || strlen($json) > 8192) {
            return "";
        }
        return rtrim(strtr(base64_encode($json), "+/", "-_"), "=");
    }

    /**
     * Decode only bounded, normalised filter data.
     *
     * @param string $token Encoded state.
     * @return array
     */
    public static function decode(string $token): array {
        if ($token === "" || strlen($token) > 11000 || !preg_match("/^[A-Za-z0-9_-]+$/D", $token)) {
            return [];
        }
        $json = base64_decode(strtr($token, "-_", "+/"), true);
        $data = $json === false ? null : json_decode($json, true, 8);
        if (!is_array($data) || !is_array($data["filters"] ?? null)) {
            return [];
        }
        $page = is_scalar($data["page"] ?? null) ? max(0, (int)$data["page"]) : 0;
        return ["filters" => ticket_filters::normalise($data["filters"], true), "page" => $page];
    }

    /**
     * Read and canonicalise the state carried by a ticket or workflow link.
     *
     * @return string
     */
    public static function request(): string {
        $state = self::decode(optional_param("central", "", PARAM_RAW_TRIMMED));
        return $state ? self::encode($state["filters"], $state["page"]) : "";
    }

    /**
     * Build a fixed local destination; the central rechecks all current permissions.
     *
     * @param string $token Encoded state.
     * @return moodle_url
     */
    public static function url(string $token): moodle_url {
        $data = self::decode($token);
        $params = $data ? self::parameters($data["filters"]) + ["page" => $data["page"]] : [];
        return new moodle_url("/local/helpdesk/index.php", $params);
    }

    /**
     * Flatten normalised filters for the central's forms and URLs.
     *
     * @param array $filters Filters.
     * @return array
     */
    public static function parameters(array $filters): array {
        $params = ["filterapplied" => 1];
        foreach (ticket_filters::normalise($filters, true) as $key => $value) {
            if ($key === "profile_filter") {
                foreach ($value as $id => $hash) {
                    $params["profile_filter[{$id}]"] = $hash;
                }
            } else if (in_array($key, ["createdfrom", "createdto", "updatedfrom", "updatedto"], true)) {
                $params[$key] = $value ? (new \DateTimeImmutable("@" . $value))
                    ->setTimezone(\core_date::get_user_timezone_object())->format("Y-m-d") : "";
            } else {
                $params[$key] = $value;
            }
        }
        return $params;
    }

    /**
     * Carry only the public ticket identifier and normalised navigation state.
     *
     * @param int $idkey Public ticket identifier.
     * @param string $token Encoded central state.
     * @param array $extra Trusted additional page parameters.
     * @return moodle_url
     */
    public static function ticket_url(int $idkey, string $token, array $extra = []): moodle_url {
        $params = ["id" => $idkey];
        if ($token !== "") {
            $params["central"] = $token;
        }
        return new moodle_url("/local/helpdesk/ticket.php", $params + $extra);
    }
}
