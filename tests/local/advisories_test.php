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

use tool_camp\tests\fixture_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(advisories::class)]
/**
 * Tests for the advisory matcher and the comparison with the installed plugins.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\advisories
 */
final class advisories_test extends \advanced_testcase {
    /**
     * The matcher gives the expected answer for every vector in the shared file.
     *
     * @dataProvider vector_provider
     * @param string $version
     * @param string $constraint
     * @param bool $matches
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('vector_provider')]
    public function test_version_matches(string $version, string $constraint, bool $matches): void {
        $this->assertSame($matches, advisories::version_matches($version, $constraint));
    }

    /**
     * The vectors in tests/fixtures/matcher-vectors.json.
     *
     * camp-tools holds the same file as tests/fixtures/advisory-matcher-vectors.json,
     * so both matchers are held to the same cases.
     *
     * @return array
     */
    public static function vector_provider(): array {
        $vectors = json_decode(file_get_contents(__DIR__ . '/../fixtures/matcher-vectors.json'), true, 512, JSON_THROW_ON_ERROR);
        $cases = [];
        foreach ($vectors as $vector) {
            $cases[$vector['version'] . ' against ' . $vector['constraint']] = [
                $vector['version'],
                $vector['constraint'],
                $vector['matches'],
            ];
        }
        return $cases;
    }

    /**
     * A clause that cannot be read counts as satisfied, and the other clauses still decide.
     */
    public function test_version_matches_unreadable_clause(): void {
        $this->assertTrue(advisories::version_matches('1.0.0', '^1.0'));
        $this->assertDebuggingCalled('tool_camp: unparseable advisory constraint clause: ^1.0');
        $this->assertFalse(advisories::version_matches('1.0.0', '^1.0,<1.0.0'));
        $this->assertDebuggingCalled('tool_camp: unparseable advisory constraint clause: ^1.0');
    }

    /**
     * The component in a package name.
     *
     * @dataProvider component_from_package_provider
     * @param string $package
     * @param string|null $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('component_from_package_provider')]
    public function test_component_from_package(string $package, ?string $expected): void {
        $this->assertSame($expected, advisories::component_from_package($package));
    }

    /**
     * Package names.
     *
     * @return array
     */
    public static function component_from_package_provider(): array {
        return [
            'Plugin' => ['fernhollow/moodle-local_pebblecount', 'local_pebblecount'],
            'Vendor with the prefix' => ['moodle-vendor/moodle-mod_lanternquiz', 'mod_lanternquiz'],
            'No vendor' => ['moodle-local_pebblecount', null],
            'No prefix' => ['fernhollow/local_pebblecount', null],
            'Prefix elsewhere' => ['fernhollow/my-moodle-local_pebblecount', null],
        ];
    }

    /**
     * What match() says about an advisory and an installed plugin.
     *
     * @dataProvider match_provider
     * @param string $expected
     * @param string $release
     * @param string $version
     * @param string $composerrange affectedVersions of the record
     * @param array|null $camp the record's camp object, null for none
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('match_provider')]
    public function test_match(string $expected, string $release, string $version, string $composerrange, ?array $camp): void {
        $record = ['advisoryId' => 'EXAMPLE-1', 'affectedVersions' => $composerrange];
        if ($camp !== null) {
            $record['camp'] = $camp;
        }
        $advisory = advisories::normalise('fernhollow/moodle-mod_lanternquiz', $record);
        $this->assertSame($expected, advisories::match($advisory, ['release' => $release, 'version' => $version]));
    }

    /**
     * Installed plugins and advisories.
     *
     * @return array
     */
    public static function match_provider(): array {
        $rn = ['affected-versions' => '=v5.2-r1', 'affected-moodle-versions' => [2026033101]];
        $numbers = ['affected-versions' => '<1.0.0', 'affected-moodle-versions' => [2026010100, 2026122309.10]];
        $r10 = ['affected-versions' => '<v5.3-r10', 'affected-moodle-versions' => []];
        return [
            'Number listed, no release' => [advisories::AFFECTED, '', '2026010100', '<1.0.0', $numbers],
            'Number listed, release outside the range' => [advisories::AFFECTED, '2.0.0', '2026010100', '<1.0.0', $numbers],
            'Number listed, release not a version' => [advisories::AFFECTED, 'Release', '2026010100', '<1.0.0', $numbers],
            'Number with a decimal' => [advisories::AFFECTED, '', '2026122309.1', '<1.0.0', $numbers],
            'Number with a decimal and a zero' => [advisories::AFFECTED, '', '2026122309.10', '<1.0.0', $numbers],
            'Another decimal' => [advisories::UNCHECKED, '', '2026122309.2', '<1.0.0', $numbers],
            'Number not listed, no release' => [advisories::UNCHECKED, '', '2026010101', '<1.0.0', $numbers],
            'No number and no release' => [advisories::UNCHECKED, '', '', '<1.0.0', $numbers],
            'Number not listed, release in the range' => [advisories::AFFECTED, '0.9.0', '2026010101', '<1.0.0', $numbers],
            'Number not listed, release outside' => [advisories::NOT_AFFECTED, '1.0.0', '2026010101', '<1.0.0', $numbers],
            'Release not a version' => [advisories::UNCHECKED, 'Release', '2026010101', '<1.0.0', $numbers],
            'Release with two letters' => [advisories::UNCHECKED, 'vv0.9.0', '2026010101', '<1.0.0', $numbers],
            'Release with a capital V' => [advisories::AFFECTED, 'V0.9.0', '2026010101', '<1.0.0', $numbers],
            'Range as written' => [advisories::AFFECTED, 'v5.2-r1', '1', '=v5.2-patch1', $rn],
            'Range as written, next release' => [advisories::NOT_AFFECTED, 'v5.2-r2', '1', '=v5.2-patch1', $rn],
            'No camp object, Composer range' => [advisories::NOT_AFFECTED, 'v5.2-r1', '2026033101', '=v5.2-patch1', null],
            'No camp object, in the range' => [advisories::AFFECTED, '0.9.0', '1', '<1.0.0', null],
            'No range' => [advisories::UNCHECKED, '1.0.0', '2026010100', '', null],
            'No range and an empty camp object' => [advisories::UNCHECKED, '1.0.0', '2026010100', '', []],
            'Range too long' => [advisories::UNCHECKED, '0.9.0', '1', '<1.0.0,<' . str_repeat('1', 500), null],
            'r9 before r10' => [advisories::AFFECTED, 'v5.3-r9', '1', '<v5.3-patch10', $r10],
            'r10 before r10' => [advisories::NOT_AFFECTED, 'v5.3-r10', '1', '<v5.3-patch10', $r10],
        ];
    }

    /**
     * A plugin that is not installed is not affected.
     */
    public function test_match_not_installed(): void {
        $advisory = advisories::normalise('fernhollow/moodle-mod_lanternquiz', ['advisoryId' => 'EXAMPLE-1']);
        $this->assertSame(advisories::NOT_AFFECTED, advisories::match($advisory, null));
    }

    /**
     * The three comparisons of issue 45: a run of digits in a suffix is a number.
     */
    public function test_version_matches_suffix_number(): void {
        $this->assertTrue(advisories::version_matches('v5.3-r10', '>v5.3-r9'));
        $this->assertFalse(advisories::version_matches('v5.3-r10', '<v5.3-r9'));
        $this->assertTrue(advisories::version_matches('v5.3-r9', '<v5.3-r10'));
        // Leading zeros do not count, and a number can be longer than an integer.
        $this->assertTrue(advisories::version_matches('1.0-r09', '=1.0-r9'));
        $this->assertTrue(advisories::version_matches('1.0-r99999999999999999999', '<1.0-r100000000000000000000'));
    }

    /**
     * A suffix that names a pre-release puts a release below the same numbers without a suffix.
     * Any other suffix puts it above.
     */
    public function test_version_matches_prerelease(): void {
        $cases = [
            ['1.2.0-beta1', '<1.2.0', true],
            ['1.2.0-beta1', '>=1.2.0', false],
            ['1.2.0-beta1', '>1.1.9', true],
            ['1.2.0', '>1.2.0-rc1', true],
            ['1.2.0', '<=1.2.0-rc9', false],
            // Alpha is below beta, and beta below rc, whatever their numbers.
            ['1.2.0-alpha10', '<1.2.0-beta1', true],
            ['1.2.0-rc1', '>1.2.0-beta9', true],
            // Case and punctuation are not compared.
            ['1.2.0-RC1', '=1.2.0rc1', true],
            ['1.2.0-rc.1', '=1.2.0_rc1', true],
            ['v5.3-rc1', '<v5.3', true],
            // The number: leading zeros do not count, none is below any, and it can be longer than an integer.
            ['1.2.0-beta01', '=1.2.0-beta1', true],
            ['1.2.0-beta', '<1.2.0-beta0', true],
            ['1.2.0-beta', '>1.2.0-alpha9', true],
            ['1.2.0-beta99999999999999999999', '<1.2.0-beta100000000000000000000', true],
            // What follows the number is compared as before.
            ['1.2.0-beta1-r2', '>1.2.0-beta1', true],
            ['1.2.0-beta1-r2', '<1.2.0-beta2', true],
            ['1.2.0-beta1-r10', '>1.2.0-beta1-r9', true],
            // Any other suffix is above the plain version, also one that only starts like a pre-release.
            ['1.2.0-r1', '>1.2.0', true],
            ['v5.3-r1', '>v5.3-rc2', true],
            ['1.2.0a', '>1.2.0', true],
            ['1.2.0-rcx', '>1.2.0', true],
            ['1.2.0-alphabet', '>1.2.0', true],
            ['1.2.0-r2-beta1', '>1.2.0', true],
        ];
        foreach ($cases as [$version, $constraint, $matches]) {
            $this->assertSame($matches, advisories::version_matches($version, $constraint), "$version $constraint");
        }
    }

    /**
     * A record as camp-registry.org publishes it.
     *
     * @return array the record of CAMP-2026-0004
     */
    protected function live_record(): array {
        return json_decode('{
            "advisoryId": "CAMP-2026-0004",
            "affectedVersions": "=v5.2-patch1",
            "camp": {
                "affected-moodle-versions": [2026033101],
                "affected-versions": "=v5.2-r1",
                "fixed-in": "v5.2-r2",
                "fixed-moodle-version": 2026072500,
                "kind": "withdrawal",
                "revoked": true
            },
            "cve": null,
            "link": "https://camp-registry.org/advisories/CAMP-2026-0004.html",
            "packageName": "lucaboesch/moodle-quizaccess_campla",
            "reportedAt": "2026-07-27T00:00:00Z",
            "severity": "low",
            "sources": [{"name": "camp", "remoteId": "CAMP-2026-0004"}],
            "title": "Defective publication record, withdrawn (not a security issue)"
        }', true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * A published record is normalised completely, with and without its camp object.
     */
    public function test_normalise(): void {
        $record = $this->live_record();
        $expected = [
            'id' => 'CAMP-2026-0004',
            'component' => 'quizaccess_campla',
            'package' => 'lucaboesch/moodle-quizaccess_campla',
            'title' => 'Defective publication record, withdrawn (not a security issue)',
            'severity' => 'low',
            'kind' => 'withdrawal',
            'link' => 'https://camp-registry.org/advisories/CAMP-2026-0004.html',
            'reported' => gmmktime(0, 0, 0, 7, 27, 2026),
            'range' => '=v5.2-r1',
            'versions' => ['2026033101'],
            'fixedin' => 'v5.2-r2',
            'revoked' => true,
        ];
        $this->assertSame($expected, advisories::normalise('lucaboesch/moodle-quizaccess_campla', $record));

        unset($record['camp']);
        $expected = array_merge($expected, [
            'kind' => 'security',
            'range' => '=v5.2-patch1',
            'versions' => [],
            'fixedin' => '',
            'revoked' => false,
        ]);
        $this->assertSame($expected, advisories::normalise('lucaboesch/moodle-quizaccess_campla', $record));
    }

    /**
     * An advisory for a plugin the registry does not list is under the vendor "camp".
     */
    public function test_normalise_unlisted_plugin(): void {
        $package = 'camp/moodle-block_saltmarsh';
        $advisory = advisories::normalise($package, fixture_registry::advisories()[$package][0]);
        $this->assertSame('block_saltmarsh', $advisory['component']);
        $this->assertSame($package, $advisory['package']);
        $this->assertSame('critical', $advisory['severity']);
        $this->assertSame('<=3.7', $advisory['range']);
        $this->assertSame([], $advisory['versions']);
        $this->assertSame('', $advisory['fixedin']);
    }

    /**
     * The title stands in for a missing id, and a record with neither is not used.
     */
    public function test_normalise_id(): void {
        $package = 'fernhollow/moodle-mod_lanternquiz';
        $title = str_repeat('t', 150);
        $this->assertSame(str_repeat('t', 100), advisories::normalise($package, ['title' => $title])['id']);
        $this->assertSame('A title', advisories::normalise($package, ['advisoryId' => '', 'title' => 'A title'])['id']);
        $this->assertSame('', advisories::normalise($package, ['advisoryId' => 'EXAMPLE-1'])['title']);
        $this->assertNull(advisories::normalise($package, []));
        $this->assertNull(advisories::normalise($package, ['advisoryId' => ' ', 'title' => '', 'severity' => 'high']));
    }

    /**
     * A record under a package name that gives no valid component is not used.
     *
     * @dataProvider normalise_invalid_package_provider
     * @param string $package
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('normalise_invalid_package_provider')]
    public function test_normalise_invalid_package(string $package): void {
        $this->assertNull(advisories::normalise($package, $this->live_record()));
    }

    /**
     * Package names without a valid component.
     *
     * @return array
     */
    public static function normalise_invalid_package_provider(): array {
        return [
            'Empty' => [''],
            'No vendor' => ['moodle-local_pebblecount'],
            'No prefix' => ['fernhollow/local_pebblecount'],
            'No component' => ['fernhollow/moodle-'],
            'Capitals' => ['fernhollow/moodle-Local_pebblecount'],
            'Path' => ['fernhollow/moodle-../../config'],
            'Markup' => ['fernhollow/moodle-<b>local_pebblecount</b>'],
            'Line break at the end' => ["fernhollow/moodle-local_pebblecount\n"],
            'Too long' => ['fernhollow/moodle-local_' . str_repeat('a', 100)],
        ];
    }

    /**
     * Values outside what the feed defines become the default.
     *
     * @dataProvider normalise_value_provider
     * @param array $change keys to change in the live record, those of its camp object under "camp"
     * @param string $key key of the normalised record
     * @param mixed $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('normalise_value_provider')]
    public function test_normalise_value(array $change, string $key, mixed $expected): void {
        $record = array_replace_recursive($this->live_record(), $change);
        $this->assertSame($expected, advisories::normalise('lucaboesch/moodle-quizaccess_campla', $record)[$key]);
    }

    /**
     * Changes to a record and what they give.
     *
     * @return array
     */
    public static function normalise_value_provider(): array {
        return [
            'Unknown severity' => [['severity' => 'catastrophic'], 'severity', 'unknown'],
            'Severity null' => [['severity' => null], 'severity', 'unknown'],
            'Known severity' => [['severity' => 'critical'], 'severity', 'critical'],
            'Severity with a capital' => [['severity' => 'High'], 'severity', 'high'],
            'Unknown kind' => [['camp' => ['kind' => 'other']], 'kind', 'security'],
            'Date unreadable' => [['reportedAt' => 'not a date'], 'reported', 0],
            'Date in words' => [['reportedAt' => 'tomorrow'], 'reported', 0],
            'Date that does not exist' => [['reportedAt' => '2026-99-99T00:00:00Z'], 'reported', 0],
            'Date before 1970' => [['reportedAt' => '1960-01-01T00:00:00Z'], 'reported', 0],
            'Date null' => [['reportedAt' => null], 'reported', 0],
            'Revoked as text' => [['camp' => ['revoked' => 'false']], 'revoked', false],
            'Range null' => [['camp' => ['affected-versions' => null]], 'range', '=v5.2-patch1'],
            'Numbers' => [
                ['camp' => ['affected-moodle-versions' => [
                    2026033101, '2026033102', 2026122309.1, 'x', '', null, true, [2026033103], '2026<b>', str_repeat('1', 21),
                ]]],
                'versions',
                ['2026033101', '2026033102', '2026122309.1'],
            ],
            'Numbers not a list' => [['camp' => ['affected-moodle-versions' => 2026033101]], 'versions', []],
            'Long title' => [['title' => str_repeat('é', 600)], 'title', str_repeat('é', 500)],
            'Long id' => [['advisoryId' => str_repeat('x', 200)], 'id', str_repeat('x', 100)],
            'Long link' => [['link' => str_repeat('x', 2000)], 'link', str_repeat('x', 1000)],
            'Longest range' => [['camp' => ['affected-versions' => str_repeat('1', 500)]], 'range', str_repeat('1', 500)],
            'Range too long' => [['camp' => ['affected-versions' => str_repeat('1', 501)]], 'range', ''],
            'Composer range too long' => [
                ['camp' => ['affected-versions' => null], 'affectedVersions' => str_repeat('1', 501)],
                'range',
                '',
            ],
            'Null character' => [['title' => "a\0b"], 'title', 'ab'],
            'Long fixed version' => [['camp' => ['fixed-in' => str_repeat('1', 200)]], 'fixedin', str_repeat('1', 100)],
        ];
    }

    /**
     * A long package name is shortened when its component is valid.
     */
    public function test_normalise_long_package(): void {
        $advisory = advisories::normalise(str_repeat('v', 300) . '/moodle-local_pebblecount', $this->live_record());
        $this->assertSame('local_pebblecount', $advisory['component']);
        $this->assertSame(str_repeat('v', 255), $advisory['package']);
    }

    /**
     * No type of value in any key of a record raises an error, and the result keeps its shape.
     */
    public function test_normalise_hostile_types(): void {
        $package = 'lucaboesch/moodle-quizaccess_campla';
        $types = array_map('gettype', advisories::normalise($package, $this->live_record()));
        $installed = ['release' => 'v5.2-r1', 'version' => '2026033101'];
        foreach ([null, true, false, 7, 1.5, '', 'text', [], [[]], ['a' => ['b' => null]]] as $value) {
            foreach (array_keys($this->live_record()) as $key) {
                $advisory = advisories::normalise($package, array_merge($this->live_record(), [$key => $value]));
                $this->assertSame($types, array_map('gettype', $advisory));
                advisories::match($advisory, $installed);
            }
            foreach (array_keys($this->live_record()['camp']) as $key) {
                $record = $this->live_record();
                $record['camp'][$key] = $value;
                $advisory = advisories::normalise($package, $record);
                $this->assertSame($types, array_map('gettype', $advisory));
                advisories::match($advisory, $installed);
            }
            $everything = array_fill_keys(array_keys($this->live_record()), $value);
            $everything['title'] = 'A title';
            $this->assertSame($types, array_map('gettype', advisories::normalise($package, $everything)));
        }
        // A range such as "text" cannot be read, which version_matches() reports to developers.
        $this->resetDebugging();
    }

    /**
     * Every installed plugin is listed with its release and version, also one without a release.
     */
    public function test_installed_plugins(): void {
        $this->resetAfterTest();
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $this->assertSame(
            ['release' => $plugininfo->release, 'version' => (string) $plugininfo->versiondisk],
            advisories::installed_plugins()['tool_camp']
        );
        $this->assertNotSame('', advisories::installed_plugins()['tool_camp']['version']);

        $plugininfo->release = " 1.1.0\t(Build: 2025070116)";
        $plugininfo->versiondisk = 2026122309.10;
        $this->assertSame(
            ['release' => '1.1.0', 'version' => '2026122309.1'],
            advisories::installed_plugins()['tool_camp']
        );

        $plugininfo->release = null;
        $plugininfo->versiondisk = null;
        $plugininfo->versiondb = null;
        $this->assertSame(['release' => '', 'version' => ''], advisories::installed_plugins()['tool_camp']);
    }

    /**
     * A plugin that is missing from disk is left out, and one that is not in the database yet is listed.
     */
    public function test_installed_plugins_missing_from_disk(): void {
        $this->resetAfterTest();
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');

        $versiondisk = $plugininfo->versiondisk;
        $plugininfo->versiondisk = null;
        $this->assertSame(\core_plugin_manager::PLUGIN_STATUS_MISSING, $plugininfo->get_status());
        $this->assertArrayNotHasKey('tool_camp', advisories::installed_plugins());

        $plugininfo->versiondisk = $versiondisk;
        $plugininfo->versiondb = null;
        $this->assertSame(\core_plugin_manager::PLUGIN_STATUS_NEW, $plugininfo->get_status());
        $this->assertSame((string) $versiondisk, advisories::installed_plugins()['tool_camp']['version']);
    }

    /**
     * What a feed that cannot be used is refused with.
     *
     * @dataProvider fetch_failure_provider
     * @param string $body
     * @param int $status HTTP status, 0 for a cURL error
     * @param string $reason
     * @param string $detail
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fetch_failure_provider')]
    public function test_fetch_failure(string $body, int $status, string $reason, string $detail): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $url = fixture_registry::URL . '/security-advisories.json';
        if ($status === 0) {
            $registry->set_curl_error($url, 6, $body);
        } else {
            $registry->set_response($url, $body, $status);
        }

        try {
            advisories::fetch(repository::get_repos()[fixture_registry::NAME]);
            $this->fail('The feed was not refused.');
        } catch (feed_exception $e) {
            $this->assertSame($reason, $e->reason);
            $this->assertSame($detail, $e->detail);
            $message = $status === 200
                ? get_string('errorbadmetadata', 'tool_camp')
                : get_string('errornorepo', 'tool_camp', fixture_registry::URL);
            $this->assertStringContainsString($message, $e->getMessage());
            $this->assertStringNotContainsString('[[', feed_exception::describe($e->reason, $e->detail));
        }
        $this->assertDebuggingCalledCount($status === 200 ? 0 : 1);
    }

    /**
     * Responses that are not an advisory feed.
     *
     * @return array
     */
    public static function fetch_failure_provider(): array {
        return [
            'Host not found' => ['Could not resolve host', 0, 'curl', '6: Could not resolve host'],
            'Not found' => ['', 404, 'status', '404'],
            'Page' => ['<html></html>', 200, 'notjson', ''],
            'Empty' => ['', 200, 'notjson', ''],
            'Another document' => ['{"packages": {}}', 200, 'nofeed', ''],
            'Advisories is text' => ['{"advisories": "none"}', 200, 'nofeed', ''],
            'Null' => ['null', 200, 'nofeed', ''],
        ];
    }
}
