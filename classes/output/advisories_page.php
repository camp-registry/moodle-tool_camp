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

namespace tool_camp\output;

use core\output\notification;
use tool_camp\local\advisories;
use tool_camp\local\advisory_store;
use tool_camp\local\feed_exception;
use tool_camp\local\repository;

/**
 * What the advisories page shows, gathered from what the last check stored.
 *
 * Nothing is fetched. The values that come from a feed or from the settings
 * are escaped here, so every string and table this class returns is HTML.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisories_page {
    /** @var int greatest number of recent advisories shown */
    public const RECENT_LIMIT = 25;

    /** @var string[] severities, the highest first */
    protected const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    /** @var array the open entries in the order they are shown, see {@see advisory_store} */
    protected array $open;

    /** @var array every entry, the last reported first */
    protected array $entries;

    /** @var array the last run, see {@see advisory_store::check_state} */
    protected array $state;

    /** @var bool the repository list has at least one line that can be used */
    protected bool $hasrepositories;

    /**
     * Read the stored state.
     */
    public function __construct() {
        $this->open = self::sort_open(advisory_store::open());
        $this->entries = advisory_store::entries();
        $this->state = advisory_store::check_state();
        $this->hasrepositories = (bool) repository::get_repos();
    }

    /**
     * What keeps the site from being checked.
     *
     * @return string[]
     */
    public function warnings(): array {
        $warnings = [];
        if (!$this->hasrepositories) {
            $warnings[] = self::no_repository_message();
        }
        if (advisory_store::is_stale()) {
            $warnings[] = self::stale_message();
        }
        return $warnings;
    }

    /**
     * The advisories open on this site.
     *
     * @return \html_table|null null when there are none
     */
    public function open_table(): ?\html_table {
        $rows = [];
        foreach ($this->open as $entry) {
            $advisory = $entry['advisory'];
            $rows[] = [
                self::row_header(self::plugin($entry['component'])),
                self::installed_version($entry),
                get_string('result_' . $entry['result'], 'tool_camp'),
                get_string('severity_' . $advisory['severity'], 'tool_camp'),
                get_string('kind_' . $advisory['kind'], 'tool_camp'),
                self::advisory($advisory),
                self::fixed_in($advisory),
                $entry['firstseen'] ? userdate($entry['firstseen']) : get_string('firstseennotrecorded', 'tool_camp'),
            ];
        }
        return self::table('captionopen', [
            'colplugin', 'colinstalled', 'colonthissite', 'colseverity', 'colkind', 'coladvisory', 'colfixedin', 'colfirstseen',
        ], $rows);
    }

    /**
     * What to say when no advisory is open.
     *
     * @return string
     */
    public function nothing_open_message(): string {
        return get_string(advisory_store::last_complete() ? 'advisoriesopennone' : 'lastcompletechecknever', 'tool_camp');
    }

    /**
     * The advisories reported last, for any plugin.
     *
     * @return \html_table|null null when none are stored
     */
    public function recent_table(): ?\html_table {
        $rows = [];
        foreach (array_slice($this->entries, 0, self::RECENT_LIMIT) as $entry) {
            $advisory = $entry['advisory'];
            // In UTC, as the feed has it, so that the day is the one the repository states.
            $published = $advisory['reported']
                ? userdate($advisory['reported'], get_string('strftimedate', 'langconfig'), 'UTC')
                : get_string('notstated', 'tool_camp');
            $rows[] = [
                self::row_header($published),
                s($entry['component']),
                get_string('severity_' . $advisory['severity'], 'tool_camp'),
                get_string('kind_' . $advisory['kind'], 'tool_camp'),
                self::advisory($advisory),
                get_string($entry['installed'] ? 'result_' . $entry['result'] : 'result_notinstalled', 'tool_camp'),
            ];
        }
        return self::table('captionrecent', [
            'colpublished', 'colplugin', 'colseverity', 'colkind', 'coladvisory', 'colonthissite',
        ], $rows);
    }

    /**
     * How many of the stored advisories the recent table shows.
     *
     * @return string '' when it shows all of them
     */
    public function recent_shown_message(): string {
        $total = count($this->entries);
        if ($total <= self::RECENT_LIMIT) {
            return '';
        }
        return get_string('advisoriesrecentshown', 'tool_camp', (object) ['shown' => self::RECENT_LIMIT, 'total' => $total]);
    }

    /**
     * When the last complete check and the last run were.
     *
     * @return string[]
     */
    public function state_lines(): array {
        $complete = advisory_store::last_complete();
        $lines = [
            $complete
                ? get_string('lastcompletecheck', 'tool_camp', userdate($complete))
                : get_string('lastcompletechecknever', 'tool_camp'),
        ];
        if ($this->state['time']) {
            $lines[] = get_string('lastcheckrun', 'tool_camp', userdate($this->state['time']));
        }
        return $lines;
    }

    /**
     * What the last run found out about each repository.
     *
     * @return \html_table|null null when there was no run, or no repository in it
     */
    public function repositories_table(): ?\html_table {
        $rows = [];
        foreach ($this->state['repos'] as $repo) {
            $rows[] = [
                self::row_header(s($repo['name'])),
                s($repo['url']),
                $repo['ok']
                    ? get_string('feedfetched', 'tool_camp', $repo['advisories'])
                    : get_string('feedfailed', 'tool_camp', s(feed_exception::describe($repo['reason'], $repo['detail']))),
            ];
        }
        return self::table('captionrepos', ['colrepository', 'coladdress', 'colfeed'], $rows);
    }

    /**
     * What to say after a run that was started from the page.
     *
     * @param array $result see {@see \tool_camp\local\advisory_check::run}
     * @return string[] the message and its notification type. The message is '' when no repository
     *                  is in use, because the page itself has the warning about that.
     */
    public static function run_message(array $result): array {
        if ($result['norepos']) {
            return ['', notification::NOTIFY_WARNING];
        }
        if (!$result['complete']) {
            $failed = count(array_filter($result['repos'], fn(array $repo): bool => !$repo['ok']));
            return [
                get_string('checkincomplete', 'tool_camp', $failed . ' of ' . count($result['repos'])),
                notification::NOTIFY_WARNING,
            ];
        }
        return [get_string('checknowdone', 'tool_camp', count($result['open'])), notification::NOTIFY_SUCCESS];
    }

    /**
     * The warning that no repository is in use, with a link to the settings.
     *
     * @return string
     */
    public static function no_repository_message(): string {
        $settings = new \moodle_url('/admin/settings.php', ['section' => 'toolcampsettings']);
        return get_string('norepositories', 'tool_camp', $settings->out());
    }

    /**
     * The statement that no check has completed since the day the counting started.
     *
     * @return string
     */
    public static function stale_message(): string {
        $since = max(advisory_store::last_complete(), advisory_store::checks_since());
        return get_string('checkstale', 'tool_camp', userdate($since));
    }

    /**
     * Sort open entries: affected before unchecked, then by severity. Within these the order is kept.
     *
     * @param array $entries from {@see advisory_store::open}, which has the last reported first
     * @return array
     */
    public static function sort_open(array $entries): array {
        $key = fn(array $entry): array => [
            $entry['result'] === advisories::AFFECTED ? 0 : 1,
            array_search($entry['advisory']['severity'], self::SEVERITIES, true),
        ];
        usort($entries, fn(array $a, array $b): int => $key($a) <=> $key($b));
        return $entries;
    }

    /**
     * The installed release of an entry's plugin, or its $plugin->version when it has none.
     *
     * @param array $entry see {@see advisory_store}
     * @return string
     */
    public static function installed_version(array $entry): string {
        if ($entry['release'] !== '') {
            return s($entry['release']);
        }
        return $entry['version'] !== ''
            ? get_string('versionnumber', 'tool_camp', s($entry['version']))
            : get_string('notstated', 'tool_camp');
    }

    /**
     * The title of an advisory, and its id as a link to its page when it has a web address.
     *
     * @param array $advisory see {@see advisories::normalise}
     * @param string $separator HTML between the two
     * @return string
     */
    public static function advisory(array $advisory, string $separator = '<br>'): string {
        $id = s($advisory['id']);
        if (preg_match('~^https?://[^ ]+$~i', $advisory['link'])) {
            // Without a referrer, so that the repository does not learn this site's address.
            $id = \html_writer::link($advisory['link'], $id, ['rel' => 'noreferrer']);
        }
        // An advisory without an id has its title as the id.
        $hastitle = $advisory['title'] !== '' && $advisory['title'] !== $advisory['id'];
        return $hastitle ? s($advisory['title']) . $separator . $id : $id;
    }

    /**
     * The release with the fix.
     *
     * @param array $advisory see {@see advisories::normalise}
     * @return string
     */
    public static function fixed_in(array $advisory): string {
        return $advisory['fixedin'] !== '' ? s($advisory['fixedin']) : get_string('fixedinnone', 'tool_camp');
    }

    /**
     * The name of an installed plugin and its component.
     *
     * @param string $component
     * @return string
     */
    protected static function plugin(string $component): string {
        $name = (string) \core_plugin_manager::instance()->get_plugin_info($component)?->displayname;
        return $name !== '' ? s($name) . '<br>' . \html_writer::tag('small', s($component)) : s($component);
    }

    /**
     * A cell that is the header of its row.
     *
     * @param string $html
     * @return \html_table_cell
     */
    protected static function row_header(string $html): \html_table_cell {
        $cell = new \html_table_cell($html);
        $cell->header = true;
        $cell->scope = 'row';
        return $cell;
    }

    /**
     * A table with a caption for screen readers.
     *
     * @param string $caption key of the caption in the language file
     * @param string[] $columns keys of the column names in the language file
     * @param array $rows
     * @return \html_table|null null when there are no rows
     */
    protected static function table(string $caption, array $columns, array $rows): ?\html_table {
        if (!$rows) {
            return null;
        }
        $table = new \html_table();
        $table->caption = get_string($caption, 'tool_camp');
        $table->captionhide = true;
        $table->head = array_map(fn(string $column): string => get_string($column, 'tool_camp'), $columns);
        $table->data = $rows;
        return $table;
    }
}
