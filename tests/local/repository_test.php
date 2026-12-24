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

#[\PHPUnit\Framework\Attributes\CoversClass(repository::class)]
/**
 * Tests for the repository settings, the policy filter and the choice between repositories.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\repository
 */
final class repository_test extends \advanced_testcase {
    /**
     * Every field of a repository line is read, and blank lines and comments are not repositories.
     */
    public function test_get_repos(): void {
        $this->resetAfterTest();
        set_config('repos', "# A comment\r\n\r\n"
            . "  main | https://registry.example/ \r\n"
            . "partner|https://partner.example/feed|token=a=b|mintier=3|minstability=Beta\n"
            . "main|https://other.example\n"
            . "odd|https://odd.example|minstability=nightly|unknown=1", 'tool_camp');

        $this->assertSame([
            'main' => ['name' => 'main', 'url' => 'https://registry.example', 'token' => '',
                'mintier' => 0, 'minstability' => ''],
            'partner' => ['name' => 'partner', 'url' => 'https://partner.example/feed', 'token' => 'a=b',
                'mintier' => 3, 'minstability' => 'beta'],
            'odd' => ['name' => 'odd', 'url' => 'https://odd.example', 'token' => '',
                'mintier' => 0, 'minstability' => ''],
        ], repository::get_repos());
    }

    /**
     * An empty setting means no repositories.
     */
    public function test_get_repos_empty(): void {
        $this->resetAfterTest();
        unset_config('repos', 'tool_camp');
        $this->assertSame([], repository::get_repos());
        set_config('repos', '', 'tool_camp');
        $this->assertSame([], repository::get_repos());
    }

    /**
     * A new installation has one repository, the CAMP registry.
     */
    public function test_default_repos(): void {
        $this->resetAfterTest();
        set_config('repos', repository::DEFAULT_REPOS, 'tool_camp');
        $this->assertSame([
            'camp' => ['name' => 'camp', 'url' => 'https://camp-registry.org', 'token' => '',
                'mintier' => 0, 'minstability' => ''],
        ], repository::get_repos());
    }

    /**
     * A malformed line is skipped with a debugging note, and the lines after it are read.
     *
     * @dataProvider malformed_line_provider
     * @param string $line
     * @param string $message
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('malformed_line_provider')]
    public function test_get_repos_malformed(string $line, string $message): void {
        $this->resetAfterTest();
        set_config('repos', $line . "\nmain|https://registry.example", 'tool_camp');

        $this->assertSame(['main'], array_keys(repository::get_repos()));
        $this->assertDebuggingCalled('tool_camp: ignoring ' . $message . ' repository line: ' . $line);
    }

    /**
     * has_repos() says whether a line can be used, and makes no debugging note about one that cannot.
     */
    public function test_has_repos(): void {
        $this->resetAfterTest();
        foreach (array_column(self::malformed_line_provider(), 0) as $line) {
            set_config('repos', $line, 'tool_camp');
            $this->assertFalse(repository::has_repos(), $line);

            set_config('repos', $line . "\nmain|https://registry.example", 'tool_camp');
            $this->assertTrue(repository::has_repos(), $line);
        }
        set_config('repos', '', 'tool_camp');
        $this->assertFalse(repository::has_repos());
        $this->assertDebuggingNotCalled();
    }

    /**
     * Lines that are not repositories.
     *
     * @return array
     */
    public static function malformed_line_provider(): array {
        return [
            'No name' => ['https://registry.example', 'malformed'],
            'Name with a space' => ['my repo|https://registry.example', 'malformed'],
            'Empty name' => ['|https://registry.example', 'malformed'],
            'Other scheme' => ['files|ftp://registry.example', 'non-https'],
            'No scheme' => ['bare|registry.example', 'non-https'],
        ];
    }

    /**
     * A plain http address is accepted only on a site that is set to developer debugging.
     *
     * Moodle raises the level in force for the run of a scheduled task that failed last time.
     * That does not bring the line into use.
     */
    public function test_get_repos_plain_http(): void {
        global $CFG;
        $this->resetAfterTest();
        set_config('repos', 'local|http://registry.example', 'tool_camp');

        // PHPUnit sets developer debugging the way a config.php does.
        $this->assertSame(['local'], array_keys(repository::get_repos()));

        $CFG->config_php_settings['debug'] = DEBUG_NORMAL;
        $this->assertTrue(debugging('', DEBUG_DEVELOPER));
        $this->assertSame([], repository::get_repos());
        $this->assertDebuggingCalled('tool_camp: ignoring non-https repository line: local|http://registry.example');

        unset($CFG->config_php_settings['debug']);
        set_config('debug', DEBUG_NORMAL);
        $this->assertSame([], repository::get_repos());
        $this->resetDebugging();
        set_config('debug', DEBUG_DEVELOPER);
        $this->assertSame(['local'], array_keys(repository::get_repos()));
    }

    /**
     * The debugging note about a line that is ignored has neither its access token nor a password in its address.
     */
    public function test_get_repos_note_without_secrets(): void {
        $this->resetAfterTest();
        set_config('repos', "my repo|https://user:pass@registry.example|token=s3cret|mintier=3\n"
            . 'files|ftp://registry.example|TOKEN=s3cret', 'tool_camp');

        $this->assertSame([], repository::get_repos());
        $this->assertDebuggingCalledCount(2, [
            'tool_camp: ignoring malformed repository line: my repo|https://registry.example|token=(not shown)|mintier=3',
            'tool_camp: ignoring non-https repository line: files|ftp://registry.example|token=(not shown)',
        ]);
    }

    /**
     * The feed is fetched once and then read from the cache.
     */
    public function test_get_packages_is_cached(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $repo = repository::get_repos()[fixture_registry::NAME];

        $this->assertSame(fixture_registry::packages(), repository::get_packages($repo));
        $this->assertSame(fixture_registry::packages(), repository::get_packages($repo));
        $this->assertCount(1, $registry->get_requests());
    }

    /**
     * The access token of a repository is sent with the request for its feed.
     */
    public function test_get_packages_sends_token(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('partner', 'https://partner.example', 'token=abc');

        repository::get_installable();

        $header = 'Authorization: Bearer abc';
        $this->assertContains($header, $registry->get_requests('https://partner.example/packages.json')[0]['headers']);
        $this->assertNotContains($header, $registry->get_requests(fixture_registry::URL . '/packages.json')[0]['headers']);
    }

    /**
     * A feed that is not a packages.json is refused.
     */
    public function test_get_packages_malformed(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response(fixture_registry::URL . '/packages.json', '<html></html>');

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorbadmetadata', 'tool_camp'));
        repository::get_packages(repository::get_repos()[fixture_registry::NAME]);
    }

    /**
     * The version offered for each package under a policy.
     *
     * @dataProvider policy_provider
     * @param array $settings plugin settings, by name
     * @param array $expected component => version offered, null for not offered
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('policy_provider')]
    public function test_get_installable_policy(array $settings, array $expected): void {
        $this->resetAfterTest();
        fixture_registry::install();
        foreach ($settings as $name => $value) {
            set_config($name, $value, 'tool_camp');
        }

        $installable = repository::get_installable();
        foreach ($expected as $component => $version) {
            $this->assertSame($version, $installable['fernhollow/moodle-' . $component]['version'] ?? null, $component);
        }
    }

    /**
     * Policies, and what the fixture registry offers under them.
     *
     * @return array
     */
    public static function policy_provider(): array {
        return [
            'Defaults' => [[], [
                'local_pebblecount' => '1.2.0',
                'mod_lanternquiz' => 'v5.3-patch2',
                'block_tidetable' => '1.9.0',
                'tool_mossgarden' => null,
                'qtype_stepstone' => '1.0.0',
                'theme_birchbark' => '1.0.0',
                'local_quietharbour' => null,
                'report_oldmill' => null,
                'local_foggyglen' => '1.0.0',
                'local_driftwood' => '1.1.0',
            ]],
            'Tier below the floor' => [['mintier' => 1], [
                'local_pebblecount' => '1.2.0',
                'local_quietharbour' => null,
            ]],
            'Tier 3 only' => [['mintier' => 3], [
                'local_pebblecount' => null,
                'theme_birchbark' => '1.0.0',
                'local_quietharbour' => null,
            ]],
            'Release candidates' => [['minstability' => 'rc'], [
                'qtype_stepstone' => '1.1.0-RC1',
                'tool_mossgarden' => null,
            ]],
            'Betas' => [['minstability' => 'beta'], [
                'qtype_stepstone' => '1.2.0-beta1',
                'tool_mossgarden' => null,
            ]],
            'Alphas' => [['minstability' => 'alpha'], [
                'qtype_stepstone' => '1.2.0-beta1',
                'tool_mossgarden' => '0.5.1-alpha1',
            ]],
            'Unknown maturity means stable only' => [['minstability' => 'nightly'], [
                'qtype_stepstone' => '1.0.0',
                'tool_mossgarden' => null,
            ]],
            'Cooldown' => [['cooldown' => 1], [
                'local_pebblecount' => '1.2.0',
                'local_driftwood' => '1.0.0',
            ]],
        ];
    }

    /**
     * The cooldown counts from the publication date to now.
     */
    public function test_get_installable_cooldown_length(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $package = fixture_registry::ZIP_PACKAGE;
        $packages = [$package => fixture_registry::packages()[$package]];
        $packages[$package]['1.2.0']['extra']['camp']['published'] = gmdate('Y-m-d\TH:i:s\Z', time() - 2 * DAYSECS);
        $registry->set_json(fixture_registry::URL . '/packages.json', ['packages' => $packages]);

        set_config('cooldown', DAYSECS, 'tool_camp');
        $this->assertSame('1.2.0', repository::get_package($package)['version']);
        set_config('cooldown', 3 * DAYSECS, 'tool_camp');
        $this->assertSame('1.1.0', repository::get_package($package)['version']);
    }

    /**
     * Only versions that support this site's branch are offered.
     */
    public function test_get_installable_branch(): void {
        global $CFG;
        $this->resetAfterTest();
        fixture_registry::install();

        $CFG->branch = '311';
        $this->assertSame(['fernhollow/moodle-report_oldmill'], array_keys(repository::get_installable()));
    }

    /**
     * The branch number in the notation of the feed.
     *
     * @dataProvider current_branch_provider
     * @param string $branch
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('current_branch_provider')]
    public function test_current_branch(string $branch, string $expected): void {
        global $CFG;
        $this->resetAfterTest();
        $CFG->branch = $branch;
        $this->assertSame($expected, repository::current_branch());
    }

    /**
     * Branch numbers.
     *
     * @return array
     */
    public static function current_branch_provider(): array {
        return [
            '3.11' => ['311', '3.11'],
            '4.5' => ['405', '4.5'],
            '5.0' => ['500', '5.0'],
            '5.3' => ['503', '5.3'],
        ];
    }

    /**
     * A package that the policy excludes cannot be looked up.
     */
    public function test_get_package_excluded(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage(get_string('errorunknownpackage', 'tool_camp', 'fernhollow/moodle-local_quietharbour'));
        repository::get_package('fernhollow/moodle-local_quietharbour');
    }

    /**
     * Which of two versions is newer.
     *
     * @dataProvider is_newer_provider
     * @param array $newer version string and $plugin->version, null for none
     * @param array $older version string and $plugin->version, null for none
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('is_newer_provider')]
    public function test_is_newer(array $newer, array $older): void {
        $newer = ['version' => $newer[0], 'extra' => ['camp' => ['moodle-version' => $newer[1]]]];
        $older = ['version' => $older[0], 'extra' => ['camp' => ['moodle-version' => $older[1]]]];
        $this->assertTrue(repository::is_newer($newer, $older));
        $this->assertFalse(repository::is_newer($older, $newer));
        $this->assertFalse(repository::is_newer($newer, $newer));
    }

    /**
     * Pairs of versions, the newer one first.
     *
     * @return array
     */
    public static function is_newer_provider(): array {
        return [
            'Higher number and string' => [['1.1.0', 2026020100], ['1.0.0', 2026010100]],
            'The number decides over the string' => [['1.0.0', 2026020100], ['2.0.0', 2026010100]],
            'The number decides after the decimal point too' => [['1.9.0', 2026122309.20], ['1.10.0', 2026122309.10]],
            'Same decimal number, the string decides' => [['1.10.0', 2026122309.10], ['1.9.0', 2026122309.10]],
            'Same number, the string decides' => [['1.10.0', 2026010100], ['1.9.0', 2026010100]],
            'Same number, prefix on the newer' => [['v0.6.1', 2026010100], ['0.5.0-alpha1', 2026010100]],
            'Same number, prefix on the older' => [['0.6.1', 2026010100], ['v0.5.0', 2026010100]],
            'No number on one side' => [['1.1.0', null], ['1.0.0', 2026010100]],
            'No numbers' => [['1.1.0', null], ['v1.0.0', null]],
        ];
    }

    /**
     * The version shown is the author's, and the Composer version stays the one that is looked up.
     *
     * @dataProvider display_version_provider
     * @param string $component
     * @param string $composer the Composer version
     * @param string $release the release as the author wrote it
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('display_version_provider')]
    public function test_display_version(string $component, string $composer, string $release): void {
        $this->resetAfterTest();
        fixture_registry::install();
        set_config('minstability', 'alpha', 'tool_camp');

        $definition = repository::get_package('fernhollow/moodle-' . $component);
        $this->assertSame($composer, $definition['version']);
        $this->assertSame($release, repository::display_version($definition));
    }

    /**
     * Packages of the fixture registry, with both forms of the version offered.
     *
     * @return array
     */
    public static function display_version_provider(): array {
        return [
            'Same in both' => ['local_pebblecount', '1.2.0', '1.2.0'],
            'Release with -rN' => ['mod_lanternquiz', 'v5.3-patch2', 'v5.3-r2'],
            'Pre-release' => ['tool_mossgarden', '0.5.1-alpha1', '0.5.1'],
        ];
    }

    /**
     * Without the author's version, the Composer version is shown.
     */
    public function test_display_version_fallback(): void {
        $definition = ['version' => 'v5.3-patch2', 'extra' => ['camp' => ['component' => 'mod_lanternquiz']]];
        $this->assertSame('v5.3-patch2', repository::display_version($definition));
    }

    /**
     * Which maturities a floor lets through.
     */
    public function test_maturity_allowed(): void {
        $order = ['alpha', 'beta', 'rc', 'stable'];
        foreach ($order as $floorrank => $floor) {
            foreach ($order as $rank => $maturity) {
                $this->assertSame($rank >= $floorrank, repository::maturity_allowed($maturity, $floor), "$maturity, $floor");
            }
        }
        $this->assertTrue(repository::maturity_allowed('RC', 'rc'));
        $this->assertTrue(repository::maturity_allowed('unknown', 'stable'));
        $this->assertFalse(repository::maturity_allowed('rc', 'unknown'));
    }

    /**
     * Two repositories, the second with a newer version of a plugin that both have and one plugin of its own.
     *
     * @param string $options further fields of the second repository's settings line
     * @return fixture_registry
     */
    protected function install_two_repositories(string $options = ''): fixture_registry {
        $registry = fixture_registry::install();
        $package = fixture_registry::ZIP_PACKAGE;
        $definition = fixture_registry::packages()[$package]['1.2.0'];
        $definition['version'] = '9.0.0';
        $definition['extra']['camp']['version'] = '9.0.0';
        $definition['extra']['camp']['moodle-version'] = 2026120100;
        $own = $definition;
        $own['extra']['camp']['component'] = 'local_secondonly';
        $registry->add_repository('second', 'https://second.example', $options, [
            $package => ['9.0.0' => $definition],
            'fernhollow/moodle-local_secondonly' => ['9.0.0' => $own],
        ]);
        return $registry;
    }

    /**
     * The first repository in the list supplies a plugin that both have, and the other is reported.
     */
    public function test_priority(): void {
        $this->resetAfterTest();
        $this->install_two_repositories();

        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);
        $this->assertSame('1.2.0', $definition['version']);
        $this->assertSame(fixture_registry::NAME, $definition['_camprepo']);
        $this->assertSame(['second'], $definition['_campshadowed']);

        $definition = repository::get_package('fernhollow/moodle-local_secondonly');
        $this->assertSame('second', $definition['_camprepo']);
        $this->assertSame([], $definition['_campshadowed']);
    }

    /**
     * The second repository supplies a plugin when the policy excludes everything the first has.
     */
    public function test_priority_falls_through(): void {
        $this->resetAfterTest();
        $this->install_two_repositories('mintier=2');
        set_config('mintier', 3, 'tool_camp');

        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);
        $this->assertSame('second', $definition['_camprepo']);
        $this->assertSame([fixture_registry::NAME], $definition['_campshadowed']);
    }

    /**
     * A repository's own maturity floor replaces the site's.
     */
    public function test_repository_minstability(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('staging', 'https://staging.example', 'minstability=alpha');

        $definition = repository::get_package('fernhollow/moodle-tool_mossgarden');
        $this->assertSame('staging', $definition['_camprepo']);
        $this->assertSame('1.0.0', repository::get_package('fernhollow/moodle-qtype_stepstone')['version']);
    }

    /**
     * A plugin bound to a repository is offered from that repository only.
     */
    public function test_binding(): void {
        $this->resetAfterTest();
        $registry = $this->install_two_repositories();
        $this->assertSame([], repository::get_bindings());

        repository::bind('local_pebblecount', 'second');
        $this->assertSame(['local_pebblecount' => 'second'], repository::get_bindings());
        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);
        $this->assertSame('9.0.0', $definition['version']);
        $this->assertSame('second', $definition['_camprepo']);
        $this->assertSame([fixture_registry::NAME], $definition['_campshadowed']);

        repository::bind('local_pebblecount', fixture_registry::NAME);
        $this->assertSame('1.2.0', repository::get_package(fixture_registry::ZIP_PACKAGE)['version']);

        // The other repository does not step in when the bound one is down.
        $registry->set_curl_error(fixture_registry::URL . '/packages.json');
        $installable = repository::get_installable();
        $this->assertArrayNotHasKey(fixture_registry::ZIP_PACKAGE, $installable);
        $this->assertArrayHasKey('fernhollow/moodle-local_secondonly', $installable);
        $this->assertDebuggingCalledCount(2);
    }

    /**
     * Without a binding, a repository that is down leaves its plugins to the next one.
     */
    public function test_unavailable_repository(): void {
        $this->resetAfterTest();
        $registry = $this->install_two_repositories();
        $registry->set_response(fixture_registry::URL . '/packages.json', '', 503);

        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);
        $this->assertSame('second', $definition['_camprepo']);
        $this->assertDebuggingCalledCount(2);
    }
}
