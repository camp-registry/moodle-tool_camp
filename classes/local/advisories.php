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
 * of digits as a number, so "-r10" is above "-r9".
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

    /**
     * Fetch one repository's advisory feed.
     *
     * @param array $repo one entry from {@see repository::get_repos}
     * @return array advisory records keyed by Composer package name
     */
    public static function fetch(array $repo): array {
        $json = \core\di::get(http::class)->get(
            $repo['url'] . '/security-advisories.json',
            repository::request_headers($repo)
        );
        if ($json === false) {
            throw new \moodle_exception('errornorepo', 'tool_camp', '', $repo['url']);
        }
        $decoded = json_decode($json, true);
        if (!is_array($decoded) || !isset($decoded['advisories']) || !is_array($decoded['advisories'])) {
            throw new \moodle_exception('errorbadmetadata', 'tool_camp');
        }
        return $decoded['advisories'];
    }

    /**
     * Advisories from every configured repository that affect a plugin
     * installed on this site.
     *
     * Feeds union across repositories (RFC §6.3): a warning should not
     * depend on which repository a plugin came through, so every feed is
     * matched against every installed plugin. An unreachable repository is
     * skipped so one storefront being down cannot suppress another's
     * warnings.
     *
     * Only the pairs {@see match} finds affected are returned. Those that
     * could not be checked are not.
     *
     * The check that stores its results replaces this method in the next
     * phase of 0.6.0. Until then the scheduled task calls it.
     *
     * @return array of ['component', 'release', 'repo', 'advisory' => feed record]
     */
    public static function affecting_installed(): array {
        $installed = self::installed_plugins();

        $matches = [];
        $seen = [];
        foreach (repository::get_repos() as $repo) {
            try {
                $feed = self::fetch($repo);
            } catch (\moodle_exception $e) {
                debugging('tool_camp: advisory feed for repository ' . $repo['name']
                    . ' unavailable: ' . $e->getMessage(), DEBUG_DEVELOPER);
                continue;
            }
            foreach ($feed as $package => $records) {
                $component = self::component_from_package((string) $package);
                if ($component === null || !isset($installed[$component]) || !is_array($records)) {
                    continue;
                }
                foreach ($records as $record) {
                    $advisory = is_array($record) ? self::normalise((string) $package, $record) : null;
                    if ($advisory === null) {
                        continue;
                    }
                    // The same advisory served by several repositories
                    // (e.g. a mirror) is one warning, attributed to the
                    // highest-priority repository that carries it.
                    $key = $advisory['id'] . '|' . $component;
                    if (isset($seen[$key]) || self::match($advisory, $installed[$component]) !== self::AFFECTED) {
                        continue;
                    }
                    $seen[$key] = true;
                    $matches[] = [
                        'component' => $component,
                        'release' => $installed[$component]['release'],
                        'repo' => $repo['name'],
                        'advisory' => $record,
                    ];
                }
            }
        }
        return $matches;
    }

    /**
     * What every installed plugin can be compared by, keyed by component.
     *
     * The release is the first word of $plugin->release, or '' when the
     * plugin declares none. The version is $plugin->version as it is on disk,
     * or '' when there is none.
     *
     * @return array component => ['release' => string, 'version' => string]
     */
    public static function installed_plugins(): array {
        $installed = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $plugins) {
            foreach ($plugins as $plugininfo) {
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
     *    Composer's form when the feed has no other, '' when there are none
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
        $severity = $record['severity'] ?? null;
        $range = self::text($camp['affected-versions'] ?? null, 500);
        if ($range === '') {
            $range = self::text($record['affectedVersions'] ?? null, 500);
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
     * @return string one of AFFECTED, NOT_AFFECTED and UNCHECKED
     */
    public static function match(array $advisory, ?array $plugin): string {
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
        return self::version_matches($plugin['release'], $advisory['range']) ? self::AFFECTED : self::NOT_AFFECTED;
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
        return \core_text::substr(trim((string) $value), 0, $length);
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
     * Release strings of every installed plugin, keyed by component.
     *
     * The registry's release ledger records versions from $plugin->release,
     * so that is the value advisories constrain against. Only the first
     * whitespace-separated token is kept — the common Moodle convention
     * "1.1.0 (Build: 2025070116)" must match a "<=1.1.0" constraint, and
     * the registry's Composer projection applies the same split.
     *
     * @return array component => release
     */
    public static function installed_releases(): array {
        $releases = [];
        foreach (\core_plugin_manager::instance()->get_plugins() as $plugins) {
            foreach ($plugins as $plugininfo) {
                $release = explode(' ', trim((string) $plugininfo->release))[0];
                if ($release !== '') {
                    $releases[$plugininfo->component] = $release;
                }
            }
        }
        return $releases;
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
     * @param string $version release string, e.g. "1.2.0"
     * @param string $constraint e.g. ">=1.0, <1.2"
     * @return bool
     */
    public static function version_matches(string $version, string $constraint): bool {
        $key = self::version_key($version);
        foreach (explode(',', $constraint) as $clause) {
            if (!preg_match('/^(>=|<=|>|<|=)(.+)$/', trim($clause), $m)) {
                debugging('tool_camp: unparseable advisory constraint clause: ' . $clause, DEBUG_DEVELOPER);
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
     * Sortable key: numeric dotted prefix, then any remaining suffix.
     *
     * The suffix is split into runs of text and runs of digits: "-r10" is
     * "-r" and "10". It never starts with a digit, so two suffixes always
     * hold the same kind of run at the same place.
     *
     * @param string $version
     * @return array [string[] numbers, string[] runs of the suffix]
     */
    protected static function version_key(string $version): array {
        $version = ltrim($version, 'vV');
        $numbers = [];
        $suffix = $version;
        if (preg_match('/^(\d+(?:\.\d+)*)(.*)$/', $version, $m)) {
            $numbers = explode('.', $m[1]);
            $suffix = $m[2];
        }
        preg_match_all('/\d+|\D+/', $suffix, $runs);
        return [$numbers, $runs[0]];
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
        return self::compare_runs($a[0], $b[0]) ?: self::compare_runs($a[1], $b[1]);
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
