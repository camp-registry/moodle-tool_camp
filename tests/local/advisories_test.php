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
     * Only the first word of a release string is kept, and a plugin without one is left out.
     */
    public function test_installed_releases(): void {
        $this->resetAfterTest();
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $this->assertSame($plugininfo->release, advisories::installed_releases()['tool_camp']);

        $plugininfo->release = ' 1.1.0 (Build: 2025070116)';
        $this->assertSame('1.1.0', advisories::installed_releases()['tool_camp']);

        $plugininfo->release = null;
        $this->assertArrayNotHasKey('tool_camp', advisories::installed_releases());
    }

    /**
     * The advisories for an installed plugin whose range includes its release are returned.
     */
    public function test_affecting_installed(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        $matches = advisories::affecting_installed();

        $this->assertSame(
            ['EXAMPLE-2026-0001', 'EXAMPLE-2026-0002', 'EXAMPLE-2026-0003'],
            array_column(array_column($matches, 'advisory'), 'advisoryId')
        );
        foreach ($matches as $match) {
            $this->assertSame('tool_camp', $match['component']);
            $this->assertSame(advisories::installed_releases()['tool_camp'], $match['release']);
            $this->assertSame(fixture_registry::NAME, $match['repo']);
        }
    }

    /**
     * An advisory that two repositories publish is returned once, and one that only the second has is added.
     */
    public function test_affecting_installed_two_repositories(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $feed = fixture_registry::advisories();
        $extra = $feed['fernhollow/moodle-tool_camp'][0];
        $extra['advisoryId'] = 'EXAMPLE-2026-0099';
        $feed['fernhollow/moodle-tool_camp'][] = $extra;
        $registry->add_repository('second', 'https://second.example', '', [], $feed);

        $found = [];
        foreach (advisories::affecting_installed() as $match) {
            $found[$match['advisory']['advisoryId']] = $match['repo'];
        }
        $this->assertSame([
            'EXAMPLE-2026-0001' => fixture_registry::NAME,
            'EXAMPLE-2026-0002' => fixture_registry::NAME,
            'EXAMPLE-2026-0003' => fixture_registry::NAME,
            'EXAMPLE-2026-0099' => 'second',
        ], $found);
    }

    /**
     * A repository that is down does not hide the advisories of another.
     */
    public function test_affecting_installed_unavailable_repository(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('second', 'https://second.example');
        $registry->set_response(fixture_registry::URL . '/security-advisories.json', '', 503);

        $matches = advisories::affecting_installed();

        $this->assertSame(['second', 'second', 'second'], array_column($matches, 'repo'));
        $this->assertDebuggingCalledCount(2);
    }

    /**
     * A feed that is not an advisory feed is refused.
     */
    public function test_fetch_malformed(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_json(fixture_registry::URL . '/security-advisories.json', ['packages' => []]);

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorbadmetadata', 'tool_camp'));
        advisories::fetch(repository::get_repos()[fixture_registry::NAME]);
    }
}
