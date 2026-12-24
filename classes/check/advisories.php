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

namespace tool_camp\check;

use core\check\result;
use tool_camp\local\advisories as matcher;
use tool_camp\local\advisory_store;
use tool_camp\local\repository;
use tool_camp\output\advisories_page;

/**
 * Security check: whether an advisory is open for an installed plugin, and whether the site is being checked.
 *
 * It reads what the last advisory check stored and fetches nothing.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisories extends \core\check\check {
    /**
     * Name of the check.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('checkname', 'tool_camp');
    }

    /**
     * Link to the advisories page.
     *
     * @return \action_link|null
     */
    public function get_action_link(): ?\action_link {
        return new \action_link(
            new \moodle_url('/admin/tool/camp/advisories.php'),
            get_string('advisoriestitle', 'tool_camp')
        );
    }

    /**
     * The result, from the stored advisories and what is installed now.
     *
     * Everything that needs attention is in the details. The first of it is
     * the status and the summary.
     *
     * @return result
     */
    public function get_result(): result {
        $open = advisories_page::sort_open(advisory_store::open());
        $affected = array_filter($open, fn(array $entry): bool => $entry['result'] === matcher::AFFECTED);
        $unchecked = array_filter($open, fn(array $entry): bool => $entry['result'] === matcher::UNCHECKED);

        $found = [];
        if ($affected) {
            // The entries are sorted by severity.
            $severity = reset($affected)['advisory']['severity'];
            $status = match ($severity) {
                'critical' => result::CRITICAL,
                'high' => result::ERROR,
                default => result::WARNING,
            };
            $found[] = [$status, get_string('checkopen', 'tool_camp', (object) [
                'advisories' => count($affected),
                'plugins' => self::count_plugins($affected),
                'severity' => get_string('severity_' . $severity, 'tool_camp'),
            ])];
        }
        if (!repository::has_repos()) {
            $found[] = [result::WARNING, get_string('checknorepos', 'tool_camp')];
        }
        if (advisory_store::last_complete() === 0) {
            $found[] = [result::WARNING, get_string('checknever', 'tool_camp')];
        } else if (advisory_store::is_stale()) {
            $found[] = [result::WARNING, advisories_page::stale_message()];
        }
        if ($unchecked) {
            $found[] = [result::WARNING, get_string('checkunchecked', 'tool_camp', self::count_plugins($unchecked))];
        }
        if (!$found) {
            $found[] = [result::OK, get_string('checkok', 'tool_camp', userdate(advisory_store::last_complete()))];
        }

        $details = '';
        foreach ($found as [, $text]) {
            $details .= \html_writer::tag('p', $text);
        }
        if ($open) {
            $details .= \html_writer::alist(array_map([self::class, 'describe'], $open));
        }
        return new result($found[0][0], $found[0][1], $details);
    }

    /**
     * One open entry as a line of the details.
     *
     * @param array $entry see {@see advisory_store}
     * @return string HTML
     */
    protected static function describe(array $entry): string {
        return get_string('checkdetail', 'tool_camp', (object) [
            'component' => s($entry['component']),
            'installed' => advisories_page::installed_version($entry),
            'result' => get_string('result_' . $entry['result'], 'tool_camp'),
            'severity' => get_string('severity_' . $entry['advisory']['severity'], 'tool_camp'),
            'kind' => get_string('kind_' . $entry['advisory']['kind'], 'tool_camp'),
            'advisory' => advisories_page::advisory($entry['advisory'], ' '),
            'fixedin' => advisories_page::fixed_in($entry['advisory']),
        ]);
    }

    /**
     * The number of plugins that entries are for.
     *
     * @param array $entries
     * @return int
     */
    protected static function count_plugins(array $entries): int {
        return count(array_unique(array_column($entries, 'component')));
    }
}
