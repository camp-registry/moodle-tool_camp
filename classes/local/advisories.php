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
 * Security advisory feed: fetch, version matching, local comparison.
 *
 * Implements the client half of RFC §5.3: the site downloads the complete
 * signed advisory feed (security-advisories.json, Packagist-compatible
 * shape) and compares it locally against its own installed plugins. The
 * repository never learns what this site runs (RFC §4.6) — the fetch is
 * the same anonymous static file for every site, and all matching happens
 * here.
 *
 * An advisory is compared with an installed plugin in two ways. The first
 * is the plugin's $plugin->version, when the feed lists that number as
 * affected. The second is its release string against the affected range, as
 * the advisory wrote it, or in its Composer form when the feed has no other.
 * A plugin that neither way can decide on is reported as unchecked.
 *
 * Version matching mirrors camp/advisory.py in camp-tools: a comma-separated
 * AND of >=, <=, >, <, = clauses against dotted numeric versions. What
 * follows the numbers is compared in runs of text and runs of digits, a run
 * of digits as a number, so "-r10" is above "-r9". A suffix that names a
 * pre-release (alpha, beta, rc) puts a version below the same numbers
 * without a suffix; any other suffix puts it above.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisories {
    /** @var string the advisory covers the installed plugin */
    public const AFFECTED = 'affected';

    /** @var string the advisory does not cover the installed plugin, or the plugin is not installed */
    public const NOT_AFFECTED = 'notaffected';

    /** @var string the plugin is installed and there is nothing to compare it by */
    public const UNCHECKED = 'unchecked';

    /** @var string[] severities an advisory can have; any other value is read as 'unknown' */
    protected const SEVERITIES = ['critical', 'high', 'medium', 'low'];

    /** @var string[] the words that make what follows a version's numbers a pre-release, the lowest first */
    protected const PRERELEASES = ['alpha', 'beta', 'rc'];

    /**
     * Fetch one repository's advisory feed.
     *
     * @param array $repo one entry from {@see repository::get_repos}
     * @return array advisory records keyed by Composer package name
     * @throws feed_exception when the feed cannot be fetched or is not an advisory feed
     */
    public static function fetch(array $repo): array {
        $http = \core\di::get(http::class);
        $json = $http->get(
            $repo['url'] . '/security-advisories.json',
            repository::request_headers($repo)
        );
        if ($json === false) {
            $error = $http->last_error();
            throw new feed_exception('errornorepo', $error['code'], $error['detail'], $repo['url']);
        }
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new feed_exception('errorbadmetadata', 'notjson');
        }
        if (!is_array($decoded) || !isset($decoded['advisories']) || !is_array($decoded['advisories'])) {
            throw new feed_exception('errorbadmetadata', 'nofeed');
        }
        return $decoded['advisories'];
    }

    /**
     * What every installed plugin can be compared by, keyed by component.
     *
     * The release is the first word of $plugin->release, or '' when the
     * plugin declares none. The version is $plugin->version as it is on disk,
     * or '' when there is none.
     *
     * A plugin that is in the database but missing from disk is left out: there
     * is no code to be affected. One that is on disk and not installed yet is
     * listed.
     *
     * @return array component => ['release' => string, 'version' => string]
     */
    public static function installed_plugins(): array {
        // The second status is what a missing plugin has when it was once part of Moodle.
        $missing = [\core_plugin_manager::PLUGIN_STATUS_MISSING, \core_plugin_manager::PLUGIN_STATUS_DELETE];
        $installed = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $plugins) {
            foreach ($plugins as $plugininfo) {
                if (in_array($plugininfo->get_status(), $missing, true)) {
                    continue;
                }
                $installed[$plugininfo->component] = [
                    'release' => preg_split('/\s+/', trim((string) $plugininfo->release))[0],
                    'version' => (string) $plugininfo->versiondisk,
                ];
            }
        }
        return $installed;
    }

    /**
     * One feed record in the plugin's own shape.
     *
     * The feed is untrusted: any key can be missing or hold a value of
     * another type, which is then read as if it was missing. The values are
     * plain text, not markup.
     *
     *  - id: the advisory id, or the title when there is none
     *  - component, package: what the advisory is for
     *  - title: '' when there is none
     *  - severity: critical, high, medium, low or unknown
     *  - kind: security or withdrawal
     *  - link: as published, not checked to be a web address
     *  - reported: Unix time, 0 when it cannot be read
     *  - range: the affected versions as the advisory wrote them, or in
     *    Composer's form when the feed has no other, '' when there are none or
     *    they are longer than 500 characters
     *  - versions: the affected $plugin->version numbers, as strings
     *  - fixedin: the release with the fix, '' when there is none
     *  - revoked: true when the registry withdrew the affected releases
     *
     * @param string $package Composer package name the record is listed under
     * @param array $record one record of the feed
     * @return array|null null if the record has no id and no title, or the package name has no valid component
     */
    public static function normalise(string $package, array $record): ?array {
        $component = self::component_from_package($package);
        // The pattern behind PARAM_COMPONENT accepts a line break at the end, so that is checked here.
        // A name too long for a component field is refused, because a shortened one is another plugin's.
        if (
            $component === null || $component === '' || strlen($component) > 100 || trim($component) !== $component
            || clean_param($component, PARAM_COMPONENT) !== $component
        ) {
            return null;
        }

        $title = self::text($record['title'] ?? null, 500);
        $id = self::text($record['advisoryId'] ?? null, 100);
        if ($id === '') {
            $id = self::text($title, 100);
        }
        if ($id === '') {
            return null;
        }

        $camp = is_array($record['camp'] ?? null) ? $record['camp'] : [];
        $severity = \core_text::strtolower(self::text($record['severity'] ?? null, 20));
        // One character more than is accepted: a range that is cut would be another range.
        $range = self::text($camp['affected-versions'] ?? null, 501);
        if ($range === '') {
            $range = self::text($record['affectedVersions'] ?? null, 501);
        }
        if (\core_text::strlen($range) > 500) {
            $range = '';
        }
        return [
            'id' => $id,
            'component' => $component,
            'package' => \core_text::substr($package, 0, 255),
            'title' => $title,
            'severity' => in_array($severity, self::SEVERITIES, true) ? $severity : 'unknown',
            'kind' => ($camp['kind'] ?? null) === 'withdrawal' ? 'withdrawal' : 'security',
            'link' => self::text($record['link'] ?? null, 1000),
            'reported' => self::timestamp($record['reportedAt'] ?? null),
            'range' => $range,
            'versions' => self::version_numbers($camp['affected-moodle-versions'] ?? null),
            'fixedin' => self::text($camp['fixed-in'] ?? null, 100),
            'revoked' => ($camp['revoked'] ?? null) === true,
        ];
    }

    /**
     * Compare one advisory with the installed plugin it names.
     *
     * The list of $plugin->version numbers can only say that a plugin is
     * affected: it holds the releases the registry published and no others.
     *
     * @param array $advisory from {@see normalise}
     * @param array|null $plugin entry of {@see installed_plugins}, null when the component is not installed
     * @param bool $notes make the debugging note about a range that cannot be read, see {@see version_matches}
     * @return string one of AFFECTED, NOT_AFFECTED and UNCHECKED
     */
    public static function match(array $advisory, ?array $plugin, bool $notes = true): string {
        if ($plugin === null) {
            return self::NOT_AFFECTED;
        }
        if (is_numeric($plugin['version'])) {
            foreach ($advisory['versions'] as $version) {
                if ((float) $version === (float) $plugin['version']) {
                    return self::AFFECTED;
                }
            }
        }
        if ($advisory['range'] === '' || !preg_match('/^[vV]?[0-9]/', $plugin['release'])) {
            return self::UNCHECKED;
        }
        return self::version_matches($plugin['release'], $advisory['range'], $notes) ? self::AFFECTED : self::NOT_AFFECTED;
    }

    /**
     * A feed value as text of limited length.
     *
     * @param mixed $value
     * @param int $length greatest number of characters
     * @return string '' for anything but a string or a number
     */
    protected static function text(mixed $value, int $length): string {
        if (!is_string($value) && !is_int($value) && !is_float($value)) {
            return '';
        }
        // PostgreSQL cannot store a null character.
        return \core_text::substr(trim(str_replace("\0", '', (string) $value)), 0, $length);
    }

    /**
     * A date of the feed as a Unix time.
     *
     * @param mixed $value
     * @return int 0 when it is not a date that starts with year, month and day
     */
    protected static function timestamp(mixed $value): int {
        // Without the pattern strtotime() would also read words such as "tomorrow".
        if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]|$)/', $value)) {
            return 0;
        }
        return max(0, (int) strtotime($value));
    }

    /**
     * The numbers in a feed's list of $plugin->version values.
     *
     * @param mixed $values
     * @return string[]
     */
    protected static function version_numbers(mixed $values): array {
        $numbers = [];
        foreach (is_array($values) ? $values : [] as $value) {
            // One character more than is accepted, so that a longer value is dropped and not cut to another number.
            $number = self::text($value, 21);
            if (is_numeric($number) && strlen($number) <= 20) {
                $numbers[] = $number;
            }
        }
        return $numbers;
    }

    /**
     * Frankenstyle component from a Composer package name.
     *
     * The repository names packages "<vendor>/moodle-<component>" (RFC §6.1).
     *
     * @param string $package Composer package name
     * @return string|null component, or null if the name has another shape
     */
    public static function component_from_package(string $package): ?string {
        $slash = strpos($package, '/');
        if ($slash === false) {
            return null;
        }
        $name = substr($package, $slash + 1);
        if (strpos($name, 'moodle-') !== 0) {
            return null;
        }
        return substr($name, strlen('moodle-'));
    }

    /**
     * True if $version satisfies the AND of all comparator clauses.
     *
     * An unparseable clause is treated as satisfied: the feed is validated
     * before publication, so a clause this code cannot read means the
     * matcher is out of date — for a security warning, over-warning beats
     * silence.
     *
     * The debugging note about such a clause can be left out. A page that shows
     * stored advisories does that: the clause is text from a feed, and the note
     * would be printed on the page, or end it where Moodle shows debugging notes
     * as errors.
     *
     * @param string $version release string, e.g. "1.2.0"
     * @param string $constraint e.g. ">=1.0, <1.2"
     * @param bool $notes make the debugging note about a clause that cannot be read
     * @return bool
     */
    public static function version_matches(string $version, string $constraint, bool $notes = true): bool {
        $key = self::version_key($version);
        foreach (explode(',', $constraint) as $clause) {
            if (!preg_match('/^(>=|<=|>|<|=)(.+)$/', trim($clause), $m)) {
                if ($notes) {
                    // Moodle prints a debugging note as HTML, and the clause is text from a feed.
                    debugging('tool_camp: unparseable advisory constraint clause: ' . s($clause), DEBUG_DEVELOPER);
                }
                continue;
            }
            $cmp = self::compare_keys($key, self::version_key(trim($m[2])));
            $ok = match ($m[1]) {
                '>=' => $cmp >= 0,
                '<=' => $cmp <= 0,
                '>' => $cmp > 0,
                '<' => $cmp < 0,
                '=' => $cmp === 0,
            };
            if (!$ok) {
                return false;
            }
        }
        return true;
    }

    /**
     * Sortable key: numeric dotted prefix, then what follows it.
     *
     * @param string $version
     * @return array [string[] numbers, array key of the suffix, see {@see suffix_key}]
     */
    protected static function version_key(string $version): array {
        $version = ltrim($version, 'vV');
        $numbers = [];
        $suffix = $version;
        if (preg_match('/^(\d+(?:\.\d+)*)(.*)$/', $version, $m)) {
            $numbers = explode('.', $m[1]);
            $suffix = $m[2];
        }
        return [$numbers, self::suffix_key($suffix)];
    }

    /**
     * Key of what follows the numbers of a version. There are three classes, in this order:
     *
     * - a pre-release: the first letters of the suffix are alpha, beta or rc, in any case. It
     *   sorts below the same numbers without a suffix, alpha below beta below rc, then by the
     *   number after the word (none is below any number), then by what follows. Punctuation
     *   before the word and between the word and its number is not compared, so 1.1.0-RC1,
     *   1.1.0rc1 and 1.1.0-rc.1 are one version;
     * - no suffix;
     * - any other suffix. This is where -r2 is: a later release of the same numbers.
     *
     * Only the three whole words name a pre-release. A single letter does not: 1.2.0a stays
     * above 1.2.0.
     *
     * What is left is split into runs of text and runs of digits: "-r10" is "-r" and "10". It
     * never starts with a digit, so two keys of one class always hold the same kind of run at
     * the same place.
     *
     * This is the rule of the registry's matcher, _suffix_key() in camp-tools' camp/advisory.py.
     *
     * @param string $suffix
     * @return array [int class, string|null number of a pre-release, string[] runs]
     */
    protected static function suffix_key(string $suffix): array {
        if ($suffix === '') {
            return [0, null, []];
        }
        if (preg_match('/^[^0-9A-Za-z]*([A-Za-z]+)(?:[^0-9A-Za-z]*([0-9]+))?/', $suffix, $m)) {
            $rank = array_search(strtolower($m[1]), self::PRERELEASES, true);
            if ($rank !== false) {
                preg_match_all('/\d+|\D+/', substr($suffix, strlen($m[0])), $runs);
                return [$rank - count(self::PRERELEASES), $m[2] ?? null, $runs[0]];
            }
        }
        preg_match_all('/\d+|\D+/', $suffix, $runs);
        return [1, null, $runs[0]];
    }

    /**
     * Lexicographic comparison of two version keys (like Python tuples:
     * element by element, a shorter prefix sorts first, suffix breaks ties).
     *
     * @param array $a from {@see version_key}
     * @param array $b from {@see version_key}
     * @return int negative, zero or positive
     */
    protected static function compare_keys(array $a, array $b): int {
        [$classa, $numbera, $runsa] = $a[1];
        [$classb, $numberb, $runsb] = $b[1];
        return self::compare_runs($a[0], $b[0])
            ?: $classa <=> $classb
            ?: self::compare_numbers($numbera, $numberb)
            ?: self::compare_runs($runsa, $runsb);
    }

    /**
     * Compare the numbers of two pre-releases. No number is below any number.
     *
     * @param string|null $a
     * @param string|null $b
     * @return int negative, zero or positive
     */
    protected static function compare_numbers(?string $a, ?string $b): int {
        if ($a === null || $b === null) {
            return ($a !== null) <=> ($b !== null);
        }
        return self::compare_digits($a, $b);
    }

    /**
     * Compare two lists of runs, element by element. A list that ends first sorts first.
     *
     * @param string[] $a
     * @param string[] $b
     * @return int negative, zero or positive
     */
    protected static function compare_runs(array $a, array $b): int {
        foreach ($a as $i => $run) {
            if (!isset($b[$i])) {
                return 1;
            }
            $cmp = ctype_digit($run) && ctype_digit($b[$i])
                ? self::compare_digits($run, $b[$i])
                : strcmp($run, $b[$i]);
            if ($cmp !== 0) {
                return $cmp;
            }
        }
        return count($a) <=> count($b);
    }

    /**
     * Compare two runs of digits as numbers, whatever their length.
     *
     * @param string $a
     * @param string $b
     * @return int negative, zero or positive
     */
    protected static function compare_digits(string $a, string $b): int {
        $a = ltrim($a, '0');
        $b = ltrim($b, '0');
        // Without leading zeros the longer number is the greater one.
        return strlen($a) <=> strlen($b) ?: strcmp($a, $b);
    }
}
