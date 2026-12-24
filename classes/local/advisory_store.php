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

namespace tool_camp\local;

/**
 * The stored advisories and the state of the check.
 *
 * Everything that reads or writes the table tool_camp_advisory, or the plugin
 * settings lastcheck, lastcompletecheck, checkssince and stalenotified, does
 * it through this class. The upgrade step is the exception.
 *
 * The rest of the plugin gets a row as an entry, an array with these keys:
 *
 *  - id (int): row id
 *  - advisory (array): the record as {@see advisories::normalise} returned it
 *  - component (string)
 *  - repo (string): name of the repository line the record was last read from
 *  - result (string): AFFECTED, UNCHECKED or NOT_AFFECTED of {@see advisories},
 *    compared with what is installed now
 *  - installed (bool): the component is installed
 *  - release (string): first word of the installed release, '' when there is
 *    none or the component is not installed
 *  - version (string): the installed $plugin->version, '' when there is none
 *    or the component is not installed
 *  - firstseen (int): when a check first found the pair open, as stored. 0
 *    when it is not open, or when the time was not recorded
 *  - notified (int): when a notice was accepted, as stored. 0 when none was
 *
 * An entry is open when its result is AFFECTED or UNCHECKED. The values come
 * from a feed and are plain text, not markup.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisory_store {
    /** @var string the table */
    protected const TABLE = 'tool_camp_advisory';

    /** @var int days without a complete check when the setting is not stored */
    protected const DEFAULT_STALE_DAYS = 3;

    /** @var array the keys of a normalised record and their types */
    protected const RECORD_TYPES = [
        'id' => 'string',
        'component' => 'string',
        'package' => 'string',
        'title' => 'string',
        'severity' => 'string',
        'kind' => 'string',
        'link' => 'string',
        'reported' => 'integer',
        'range' => 'string',
        'versions' => 'array',
        'fixedin' => 'string',
        'revoked' => 'boolean',
    ];

    /**
     * Store the advisories of one fetched feed.
     *
     * Only what the feed says is written here. The status and the times of a
     * row are left to {@see compare}.
     *
     * @param string $reponame name of the repository
     * @param array $feed what {@see advisories::fetch} returned for it
     * @param array $seen "id|component" => true for every pair stored in this run; a pair in it is passed over
     * @return int number of advisories taken from this feed
     */
    public static function save_feed(string $reponame, array $feed, array &$seen): int {
        global $DB;

        $rows = [];
        foreach ($DB->get_records(self::TABLE) as $row) {
            $rows[self::key($row->advisoryid, $row->component)] = $row;
        }

        $taken = 0;
        foreach ($feed as $package => $records) {
            foreach (is_array($records) ? $records : [] as $record) {
                $advisory = is_array($record) ? advisories::normalise((string) $package, $record) : null;
                if ($advisory === null) {
                    continue;
                }
                $key = self::key($advisory['id'], $advisory['component']);
                if (isset($seen[$key])) {
                    continue;
                }
                $row = $rows[$key] ?? null;
                if ($row === null) {
                    // Some databases compare without regard to case or accents, and their unique index does too.
                    $row = $DB->get_record(self::TABLE, [
                        'advisoryid' => $advisory['id'],
                        'component' => $advisory['component'],
                    ]) ?: null;
                    if ($row !== null && isset($seen[self::key($row->advisoryid, $row->component)])) {
                        continue;
                    }
                    if ($row !== null) {
                        // It gets this advisory's spelling, so it is no longer the row of the other one.
                        unset($rows[self::key($row->advisoryid, $row->component)]);
                    }
                }
                $seen[$key] = true;
                $taken++;
                self::save_record($row, $advisory, $reponame);
            }
        }
        return $taken;
    }

    /**
     * Delete the rows that no feed of this run carried. For a complete run only.
     *
     * @param array $seen as filled by {@see save_feed}
     * @return int number of rows deleted
     */
    public static function delete_unseen(array $seen): int {
        global $DB;

        $ids = [];
        foreach ($DB->get_records(self::TABLE, null, '', 'id, advisoryid, component') as $row) {
            if (!isset($seen[self::key($row->advisoryid, $row->component)])) {
                $ids[] = $row->id;
            }
        }
        $DB->delete_records_list(self::TABLE, 'id', $ids);
        return count($ids);
    }

    /**
     * Compare every row that has a record with what is installed now, and store what changed.
     *
     * A changed result clears the time of the notice, so the pair is notified
     * again if it is open.
     *
     * @return array the open entries, in the order their rows were made
     */
    public static function compare(): array {
        global $DB;

        $now = self::now();
        $open = [];
        foreach (self::read('id ASC', true) as [$row, $entry]) {
            $isopen = self::is_open($entry['result']);
            if ($entry['result'] !== $row->status) {
                if (!$isopen) {
                    $entry['firstseen'] = 0;
                } else if (!self::is_open($row->status)) {
                    $entry['firstseen'] = $now;
                }
                $entry['notified'] = 0;
                $DB->update_record(self::TABLE, (object) [
                    'id' => $row->id,
                    'status' => $entry['result'],
                    'timefirstseen' => $entry['firstseen'],
                    'timenotified' => 0,
                    'timemodified' => $now,
                ]);
            }
            if ($isopen) {
                $open[] = $entry;
            }
        }
        return $open;
    }

    /**
     * Every stored advisory that has a record, compared with what is installed now. Writes nothing.
     *
     * This is what the pages read. It makes no debugging note about a range that cannot be
     * read; {@see compare} makes it when the check runs.
     *
     * @return array entries, the last reported first
     */
    public static function entries(): array {
        return array_column(self::read('reportedat DESC, id ASC'), 1);
    }

    /**
     * The entries of {@see entries} that are open. Writes nothing.
     *
     * @return array
     */
    public static function open(): array {
        return array_values(array_filter(self::entries(), fn(array $entry): bool => self::is_open($entry['result'])));
    }

    /**
     * Store that a notice was accepted for these rows.
     *
     * @param array $rowids
     */
    public static function mark_notified(array $rowids): void {
        global $DB;

        $now = self::now();
        foreach ($rowids as $id) {
            $DB->update_record(self::TABLE, (object) ['id' => $id, 'timenotified' => $now, 'timemodified' => $now]);
        }
    }

    /**
     * What the last check found out about the repositories.
     *
     * @return array of 'time' (int, 0 when there was no check), 'complete' (bool), 'norepos' (bool) and
     *               'repos', a list of ['name', 'url', 'ok' => bool, 'reason', 'detail', 'advisories' => int]
     */
    public static function check_state(): array {
        $default = ['time' => 0, 'complete' => false, 'norepos' => false, 'repos' => []];
        $state = json_decode((string) get_config('tool_camp', 'lastcheck'), true);
        return is_array($state) ? array_merge($default, array_intersect_key($state, $default)) : $default;
    }

    /**
     * Store the state of a check. A complete one is also the last complete one, and ends a gap.
     *
     * @param array $state see {@see check_state}
     */
    public static function save_check_state(array $state): void {
        set_config('lastcheck', self::encode($state), 'tool_camp');
        if ($state['complete']) {
            set_config('lastcompletecheck', $state['time'], 'tool_camp');
            unset_config('stalenotified', 'tool_camp');
        }
    }

    /**
     * When the last complete check was made.
     *
     * @return int Unix time, 0 when there was none
     */
    public static function last_complete(): int {
        return (int) get_config('tool_camp', 'lastcompletecheck');
    }

    /**
     * When this site began to count the days without a complete check.
     *
     * @return int Unix time of the installation or of the upgrade to 0.6.0
     */
    public static function checks_since(): int {
        return (int) get_config('tool_camp', 'checkssince');
    }

    /**
     * Whether there was no complete check for more than the number of days the site allows.
     *
     * @return bool
     */
    public static function is_stale(): bool {
        $since = max(self::last_complete(), self::checks_since());
        $days = (int) get_config('tool_camp', 'staledays') ?: self::DEFAULT_STALE_DAYS;
        return $since > 0 && self::now() - $since > $days * DAYSECS;
    }

    /**
     * Whether administrators have to be told that the site is not being checked: once in each gap.
     *
     * @return bool
     */
    public static function is_stale_notice_due(): bool {
        return self::is_stale() && !get_config('tool_camp', 'stalenotified');
    }

    /**
     * Store that administrators were told that the site is not being checked.
     */
    public static function mark_stale_notified(): void {
        set_config('stalenotified', self::now(), 'tool_camp');
    }

    /**
     * Insert or update the row of one advisory, if it is new or changed.
     *
     * @param \stdClass|null $row the stored row, null when there is none
     * @param array $advisory from {@see advisories::normalise}
     * @param string $reponame
     */
    protected static function save_record(?\stdClass $row, array $advisory, string $reponame): void {
        global $DB;

        $values = [
            'advisoryid' => $advisory['id'],
            'component' => $advisory['component'],
            'repo' => \core_text::substr($reponame, 0, 100),
            'reportedat' => $advisory['reported'],
            'record' => self::encode($advisory),
        ];
        if ($row === null) {
            $DB->insert_record(self::TABLE, (object) ($values + [
                'status' => advisories::NOT_AFFECTED,
                'timefirstseen' => 0,
                'timenotified' => 0,
                'timemodified' => self::now(),
            ]));
            return;
        }
        foreach ($values as $field => $value) {
            if ((string) $row->$field !== (string) $value) {
                $DB->update_record(self::TABLE, (object) ($values + ['id' => $row->id, 'timemodified' => self::now()]));
                return;
            }
        }
    }

    /**
     * Every row that has a record, with its entry.
     *
     * @param string $sort
     * @param bool $notes make the debugging note about a range that cannot be read
     * @return array of [row, entry]
     */
    protected static function read(string $sort, bool $notes = false): array {
        global $DB;

        $installed = advisories::installed_plugins();
        $read = [];
        foreach ($DB->get_records_select(self::TABLE, 'record IS NOT NULL', null, $sort) as $row) {
            $advisory = self::decode_record($row->record);
            if ($advisory === null) {
                continue;
            }
            $plugin = $installed[$row->component] ?? null;
            $read[] = [$row, [
                'id' => (int) $row->id,
                'advisory' => $advisory,
                'component' => $row->component,
                'repo' => $row->repo,
                'result' => advisories::match($advisory, $plugin, $notes),
                'installed' => $plugin !== null,
                'release' => $plugin['release'] ?? '',
                'version' => $plugin['version'] ?? '',
                'firstseen' => (int) $row->timefirstseen,
                'notified' => (int) $row->timenotified,
            ]];
        }
        return $read;
    }

    /**
     * Read a stored record.
     *
     * @param string $json
     * @return array|null null when it does not have the shape {@see advisories::normalise} gives
     */
    protected static function decode_record(string $json): ?array {
        $record = json_decode($json, true);
        if (!is_array($record) || array_map('gettype', $record) != self::RECORD_TYPES) {
            return null;
        }
        return array_filter($record['versions'], 'is_string') === $record['versions'] ? $record : null;
    }

    /**
     * A value as the JSON this class stores.
     *
     * @param array $value
     * @return string
     */
    protected static function encode(array $value): string {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * What identifies an advisory for a component within one run.
     *
     * @param string $advisoryid
     * @param string $component
     * @return string
     */
    protected static function key(string $advisoryid, string $component): string {
        return $advisoryid . '|' . $component;
    }

    /**
     * Whether a result needs attention.
     *
     * @param string $result
     * @return bool
     */
    protected static function is_open(string $result): bool {
        return in_array($result, [advisories::AFFECTED, advisories::UNCHECKED], true);
    }

    /**
     * The current time.
     *
     * @return int
     */
    protected static function now(): int {
        return \core\di::get(\core\clock::class)->time();
    }
}
