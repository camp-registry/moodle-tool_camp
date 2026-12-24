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
 * Functions the upgrade steps of the camp client call.
 *
 * They use no class of the plugin, because a class can change after the step is released.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Turn the notifiedadvisories setting of 0.5.x into rows of tool_camp_advisory, and remove it.
 *
 * The setting is a JSON list of "<repository name>|<advisory id>|<component>",
 * the pairs administrators had been emailed about. A row says that the pair
 * was affected and that its notice was sent, so it is not sent again. The
 * record is left empty for the next check to fill. A pair that was stored
 * under several repository names becomes one row.
 *
 * @return int number of rows written
 */
function tool_camp_upgrade_convert_notified(): int {
    global $DB;

    $keys = json_decode((string) get_config('tool_camp', 'notifiedadvisories'), true);
    $now = time();
    $written = 0;
    foreach (is_array($keys) ? $keys : [] as $key) {
        $parts = is_string($key) ? explode('|', $key) : [];
        if (count($parts) < 3) {
            continue;
        }
        // A repository name and a component cannot contain the separator, an id can.
        array_shift($parts);
        $component = array_pop($parts);
        // Shaped as the check shapes an id, so that the check finds the row.
        $advisoryid = core_text::substr(trim(str_replace("\0", '', implode('|', $parts))), 0, 100);
        if ($advisoryid === '' || $component === '' || core_text::strlen($component) > 100) {
            continue;
        }
        // Asked of the database, because some databases compare without regard to case.
        if ($DB->record_exists('tool_camp_advisory', ['advisoryid' => $advisoryid, 'component' => $component])) {
            continue;
        }
        $DB->insert_record('tool_camp_advisory', (object) [
            'advisoryid' => $advisoryid,
            'component' => $component,
            'repo' => '',
            'reportedat' => 0,
            'record' => null,
            'status' => 'affected',
            'timefirstseen' => 0,
            'timenotified' => $now,
            'timemodified' => $now,
        ]);
        $written++;
    }
    unset_config('notifiedadvisories', 'tool_camp');
    return $written;
}

/**
 * Store an empty repository list on a site that never stored one, so that a new default is not applied to it.
 */
function tool_camp_upgrade_keep_repos(): void {
    if (get_config('tool_camp', 'repos') === false) {
        set_config('repos', '', 'tool_camp');
    }
}
