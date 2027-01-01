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
use tool_camp\local\advisory_check;
use tool_camp\local\advisory_store;
use tool_camp\tests\fixture_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(advisories::class)]
#[\PHPUnit\Framework\Attributes\CoversFunction('tool_camp_security_checks')]
/**
 * Tests for the check in Reports > Security checks.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\check\advisories
 * @covers ::tool_camp_security_checks
 */
final class advisories_test extends \advanced_testcase {
    /** @var string address of the fixture's feed */
    protected const FEED = fixture_registry::URL . '/security-advisories.json';

    /**
     * Days without a complete check count from what each test stores, not from the day the PHPUnit site was installed.
     */
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        unset_config('checkssince', 'tool_camp');
    }

    /**
     * Moodle finds the check, and it links to the advisories page.
     */
    public function test_registration(): void {
        global $CFG;
        require_once($CFG->dirroot . '/admin/tool/camp/lib.php');

        $checks = tool_camp_security_checks();
        $this->assertCount(1, $checks);
        $this->assertInstanceOf(advisories::class, $checks[0]);
        $this->assertSame('tool_camp_advisories', $checks[0]->get_ref());
        $this->assertSame('CAMP advisories', $checks[0]->get_name());
        $this->assertSame(
            (new \moodle_url('/admin/tool/camp/advisories.php'))->out(),
            $checks[0]->get_action_link()->url->out()
        );
    }

    /**
     * The status follows the highest severity among the affected entries.
     *
     * @dataProvider severity_provider
     * @param string[] $severities of advisories that affect the plugin
     * @param string $status
     * @param string $highest
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('severity_provider')]
    public function test_affected(array $severities, string $status, string $highest): void {
        $this->resetAfterTest();
        $records = [];
        foreach ($severities as $i => $severity) {
            $records[] = ['advisoryId' => 'E-' . $i, 'severity' => $severity, 'affectedVersions' => '<99.0.0'];
        }
        // One that does not affect the plugin does not count.
        $records[] = ['advisoryId' => 'E-other', 'severity' => 'critical', 'affectedVersions' => '>=99.0.0'];
        $registry = fixture_registry::install();
        $this->check($registry, $records);

        $result = (new advisories())->get_result();
        $this->assertSame($status, $result->get_status());
        $this->assertSame(
            'Advisories open for installed plugins: ' . count($severities) . ". Plugins they cover: 1. Highest severity: $highest.",
            $result->get_summary()
        );
        $this->assertSame(count($severities), substr_count($result->get_details(), '<li>'));
        $this->assertStringNotContainsString('E-other', $result->get_details());
        $this->assertCount(1, $registry->get_requests());
    }

    /**
     * Severities, and the status they give.
     *
     * @return array
     */
    public static function severity_provider(): array {
        return [
            'Critical' => [['low', 'critical', 'high'], result::CRITICAL, 'Critical'],
            'High' => [['medium', 'high'], result::ERROR, 'High'],
            'Medium' => [['low', 'medium'], result::WARNING, 'Medium'],
            'Low' => [['low'], result::WARNING, 'Low'],
            'Not stated' => [['other'], result::WARNING, 'Not stated'],
        ];
    }

    /**
     * Without a repository the check warns, also when the last check was complete.
     */
    public function test_no_repository(): void {
        $this->resetAfterTest();
        $this->check(fixture_registry::install(), []);
        set_config('repos', '# nothing', 'tool_camp');
        $this->assert_result(result::WARNING, get_string('checknorepos', 'tool_camp'));
    }

    /**
     * A list whose lines cannot be used is the same, and the check makes no debugging note:
     * the note would be printed on the security report.
     */
    public function test_no_usable_repository(): void {
        $this->resetAfterTest();
        $this->check(fixture_registry::install(), []);
        set_config('repos', "not a repository\nplain|http:registry.example", 'tool_camp');
        $this->assert_result(result::WARNING, get_string('checknorepos', 'tool_camp'));
        $this->assertDebuggingNotCalled();
    }

    /**
     * The check warns until a check has completed.
     */
    public function test_never(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen();
        set_config('checkssince', $clock->time(), 'tool_camp');
        $registry = fixture_registry::install();
        $this->assert_result(result::WARNING, get_string('checknever', 'tool_camp'));

        // A run that was not complete does not count, and neither does the time since the installation.
        $registry->set_response(self::FEED, 'x');
        advisory_check::run();
        $this->assert_result(result::WARNING, get_string('checknever', 'tool_camp'));
        $clock->bump(WEEKSECS);
        $this->assert_result(result::WARNING, get_string('checknever', 'tool_camp'));
    }

    /**
     * With nothing open the check is OK until the last complete check is too long ago.
     */
    public function test_ok_and_stale(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $this->check(fixture_registry::install(), []);
        $this->assert_result(result::OK, get_string('checkok', 'tool_camp', userdate(1800000000)));

        $clock->bump(3 * DAYSECS);
        $this->assertSame(result::OK, (new advisories())->get_result()->get_status());
        $clock->bump(1);
        $this->assert_result(result::WARNING, get_string('checkstale', 'tool_camp', userdate(1800000000)));
    }

    /**
     * Entries that could not be checked give a warning, whatever their severity, and are listed.
     */
    public function test_unchecked(): void {
        $this->resetAfterTest();
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $plugininfo->release = null;
        $plugininfo->versiondisk = 2026010100;
        $this->check(fixture_registry::install(), [
            ['advisoryId' => 'E-1', 'severity' => 'critical', 'affectedVersions' => '<99.0.0'],
            ['advisoryId' => 'E-2', 'severity' => 'low', 'affectedVersions' => '<99.0.0'],
        ]);

        $result = (new advisories())->get_result();
        $this->assertSame(result::WARNING, $result->get_status());
        $this->assertSame(get_string('checkunchecked', 'tool_camp', 1), $result->get_summary());
        $this->assertStringContainsString(
            '<li>tool_camp, installed: version 2026010100. Could not be checked. Severity: Critical. Type: Security. E-1. '
                . 'Fixed in: None.</li>',
            $result->get_details()
        );
    }

    /**
     * With an affected plugin, the details also have everything else that needs attention.
     */
    public function test_details(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = '1.0.0';
        \core_plugin_manager::instance()->get_plugin_info('mod_forum')->release = null;
        $registry = fixture_registry::install();
        $registry->set_json(self::FEED, ['advisories' => [
            'fernhollow/moodle-tool_camp' => [[
                'advisoryId' => 'E-1', 'title' => '<b>Title</b> & more', 'severity' => 'high',
                'link' => 'https://registry.example/1.html?a=1&b=2',
                'camp' => ['affected-versions' => '<2.0.0', 'fixed-in' => '2.0.0<i>'],
            ]],
            'fernhollow/moodle-mod_forum' => [['advisoryId' => 'E-2', 'affectedVersions' => '<1', 'link' => 'javascript:x']],
        ]]);
        $this->redirectEmails();
        advisory_check::run();
        $clock->bump(WEEKSECS);
        set_config('repos', '', 'tool_camp');

        $result = (new advisories())->get_result();
        $this->assertSame(result::ERROR, $result->get_status());
        $details = $result->get_details();
        $this->assertStringContainsString($result->get_summary(), $details);
        $this->assertStringContainsString(get_string('checknorepos', 'tool_camp'), $details);
        $this->assertStringContainsString(get_string('checkstale', 'tool_camp', userdate(1800000000)), $details);
        $this->assertStringContainsString(get_string('checkunchecked', 'tool_camp', 1), $details);
        $this->assertStringContainsString('<li>tool_camp, installed: 1.0.0. Affected. Severity: High. Type: Security. '
            . '&lt;b&gt;Title&lt;/b&gt; &amp; more '
            . '<a rel="noreferrer" href="https://registry.example/1.html?a=1&amp;b=2">E-1</a>. '
            . 'Fixed in: 2.0.0&lt;i&gt;.</li>', $details);
        $this->assertStringContainsString('. E-2. Fixed in: None.</li>', $details);
        $this->assertStringNotContainsString('javascript', $details);
        $this->assertSame(1, substr_count($details, '<a '));
    }

    /**
     * Store records for tool_camp with a complete check.
     *
     * @param fixture_registry $registry
     * @param array $records
     */
    protected function check(fixture_registry $registry, array $records): void {
        $registry->set_json(self::FEED, ['advisories' => ['fernhollow/moodle-tool_camp' => $records]]);
        $sink = $this->redirectEmails();
        $this->assertTrue(advisory_check::run()['complete']);
        $sink->close();
        $this->assertCount(count($records), advisory_store::entries());
    }

    /**
     * Compare the result of the check, which has the summary in its details too.
     *
     * @param string $status
     * @param string $summary
     */
    protected function assert_result(string $status, string $summary): void {
        $result = (new advisories())->get_result();
        $this->assertSame([$status, $summary], [$result->get_status(), $result->get_summary()]);
        $this->assertStringContainsString($summary, $result->get_details());
    }
}
