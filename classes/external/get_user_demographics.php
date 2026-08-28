<?php
// This file is part of Moodle - https://moodle.org/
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
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * External function: get_user_demographics (DEC-056).
 *
 * Returns a whitelisted, PII-free demographic pre-fill payload for a single
 * enrolled user, identified by the same salted SHA-256 pseudo id used by the
 * launch flow and get_enrolled_hashed_users. SRL Advisor calls this at the
 * /demographics onboarding page to pre-fill fields Moodle already knows, which
 * the student then confirms, edits, or declines.
 *
 * WHITELIST (never a blacklist): only Moodle core `country` and `lang`, plus
 * any custom profile fields explicitly mapped by the site admin via the
 * `local_srl_advisor/custom_field_map` setting, are ever returned. Names,
 * email, city, department, id number, etc. are never read.
 *
 * Trust model mirrors enrolled_users (DEC-017): the call is authenticated by
 * the organisation web-service token and gated on moodle/course:viewparticipants
 * in the course context — NOT run as the student. This matches how SRL Advisor
 * already enumerates participants for sync.
 *
 * @package    local_srl_advisor
 * @copyright  2026 Andrew Schwabe
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_srl_advisor\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use context_course;

/**
 * External function returning a whitelisted demographic pre-fill payload.
 *
 * @package    local_srl_advisor
 * @copyright  2026 Andrew Schwabe
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class get_user_demographics extends external_api {
    /**
     * Declare parameters for the get_user_demographics external function.
     *
     * @return external_function_parameters
     */
    public static function get_user_demographics_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Moodle course id', VALUE_REQUIRED),
            'pseudoid' => new external_value(
                PARAM_ALPHANUM,
                'SHA-256 hex of user.id . siteidentifier (same scheme as launch)',
                VALUE_REQUIRED
            ),
        ]);
    }

    /**
     * Return the whitelisted demographic pre-fill for the matching enrolled user.
     *
     * Resolves $pseudoid to a Moodle user id by hashing each active enrolment
     * the same way the launch flow does, then reads ONLY country, lang, and any
     * admin-mapped custom profile fields. Returns empty values when the user is
     * not found or a field is unset — the student then self-reports.
     *
     * @param int $courseid Moodle course id.
     * @param string $pseudoid Salted SHA-256 hash identifying the enrolled user.
     * @return array ['country' => string, 'lang' => string, 'custom_fields' => array].
     */
    public static function get_user_demographics(int $courseid, string $pseudoid): array {
        global $CFG, $DB;

        $params = self::validate_parameters(
            self::get_user_demographics_parameters(),
            ['courseid' => $courseid, 'pseudoid' => $pseudoid]
        );

        $context = context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('moodle/course:viewparticipants', $context);

        // Resolve pseudo id -> user id by hashing each active enrolment (u.id only).
        $users = get_enrolled_users($context, '', 0, 'u.id', null, 0, 0, true);
        $matchedid = null;
        foreach ($users as $u) {
            if (hash('sha256', $u->id . $CFG->siteidentifier) === $params['pseudoid']) {
                $matchedid = (int) $u->id;
                break;
            }
        }

        $empty = ['country' => '', 'lang' => '', 'custom_fields' => []];
        if ($matchedid === null) {
            return $empty;
        }

        // Core fields — read ONLY country and lang from the user record.
        $user = $DB->get_record('user', ['id' => $matchedid], 'id, country, lang', IGNORE_MISSING);
        if (!$user) {
            return $empty;
        }

        $out = [
            'country' => (string) ($user->country ?? ''),
            'lang'    => (string) ($user->lang ?? ''),
            'custom_fields' => [],
        ];

        // Custom profile fields — ONLY those explicitly mapped by the admin.
        // Map is a JSON object {srl_field: moodle_custom_field_shortname}. Ships
        // EMPTY by default (DEC-056 #7); unmapped => omitted => student self-reports.
        $rawmap = get_config('local_srl_advisor', 'custom_field_map');
        $map = $rawmap ? json_decode($rawmap, true) : null;
        if (is_array($map) && $map) {
            require_once($CFG->dirroot . '/user/profile/lib.php');
            $profile = profile_user_record($matchedid); // Object of shortname => value.
            foreach ($map as $srlfield => $shortname) {
                if (!is_string($srlfield) || !is_string($shortname)) {
                    continue;
                }
                if (isset($profile->{$shortname}) && $profile->{$shortname} !== '') {
                    $out['custom_fields'][] = [
                        'srl_field' => clean_param($srlfield, PARAM_ALPHANUMEXT),
                        'value'     => clean_param((string) $profile->{$shortname}, PARAM_TEXT),
                    ];
                }
            }
        }

        return $out;
    }

    /**
     * Describe the return value of get_user_demographics.
     *
     * @return external_single_structure
     */
    public static function get_user_demographics_returns(): external_single_structure {
        return new external_single_structure([
            'country' => new external_value(PARAM_TEXT, 'ISO 3166-1 alpha-2 country code, or empty', VALUE_OPTIONAL),
            'lang'    => new external_value(PARAM_TEXT, 'Moodle language code (ISO 639-1-ish), or empty', VALUE_OPTIONAL),
            'custom_fields' => new external_multiple_structure(
                new external_single_structure([
                    'srl_field' => new external_value(PARAM_ALPHANUMEXT, 'SRL Advisor field key this maps to'),
                    'value'     => new external_value(PARAM_TEXT, 'Mapped custom profile field value'),
                ]),
                'Admin-mapped custom profile fields (empty unless custom_field_map is configured)',
                VALUE_OPTIONAL
            ),
        ]);
    }
}
