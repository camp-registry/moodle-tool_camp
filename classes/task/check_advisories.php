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

namespace tool_camp\task;

use tool_camp\local\advisories;
use tool_camp\local\advisory_check;
use tool_camp\local\feed_exception;

/**
 * Scheduled advisory check (RFC §5.3): warn administrators when a
 * published security advisory affects a plugin installed on this site.
 *
 * The work is done by {@see advisory_check}. The task prints its result, and
 * fails when a repository could not be read, so that Moodle records it and
 * tries again. The feeds that were read have been used by then. It also fails
 * when another check, started from the advisories page, does not end in time.
 *
 * There is one notice for an advisory and a plugin. It is sent again only
 * when the plugin stopped being affected and is affected again later.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_advisories extends \core\task\scheduled_task {
    /**
     * Task name shown in the scheduled task list.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskcheckadvisories', 'tool_camp');
    }

    /**
     * Run the check and print its result.
     *
     * @throws \moodle_exception when the check was not complete, or another one is running
     */
    public function execute(): void {
        $result = advisory_check::run();
        if ($result['norepos']) {
            mtrace('tool_camp: the advisory check did not run: the repository list is empty or none of its lines can be used.');
            self::print_stale($result);
            return;
        }

        $failed = 0;
        foreach ($result['repos'] as $repo) {
            $line = 'tool_camp: repository "' . $repo['name'] . '" (' . $repo['url'] . '): ';
            if ($repo['ok']) {
                mtrace($line . 'fetched, advisories in the feed: ' . $repo['advisories'] . '.');
            } else {
                $failed++;
                mtrace($line . 'FAILED, ' . feed_exception::describe($repo['reason'], $repo['detail']) . '.');
            }
        }

        $unchecked = array_filter($result['open'], fn(array $entry): bool => $entry['result'] === advisories::UNCHECKED);
        $affected = count($result['open']) - count($unchecked);
        $new = count($result['pending']);
        mtrace("tool_camp: advisories that affect installed plugins: $affected; could not be checked: "
            . count($unchecked) . "; new: $new.");
        foreach ($unchecked as $entry) {
            $release = $entry['release'] !== '' ? $entry['release'] : $entry['version'];
            // The id is from the feed, so its control characters are not printed.
            $id = preg_replace('/[\x00-\x20\x7F]+/', ' ', $entry['advisory']['id']);
            mtrace("tool_camp: could not be checked: {$entry['component']} $release ($id).");
        }
        if ($new > 0) {
            mtrace("tool_camp: notices accepted for {$result['notified']} of $new.");
        }
        self::print_stale($result);

        if (!$result['complete']) {
            throw new \moodle_exception('checkincomplete', 'tool_camp', '', $failed . ' of ' . count($result['repos']));
        }
    }

    /**
     * Print that administrators were told that the site is not being checked, if they were.
     *
     * @param array $result see {@see advisory_check::run}
     */
    protected static function print_stale(array $result): void {
        if ($result['stale']) {
            mtrace('tool_camp: administrators were told that advisories are not being checked.');
        }
    }
}
