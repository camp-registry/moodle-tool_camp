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
use tool_camp\local\advisory_check;
use tool_camp\tests\fixture_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(advisories_page::class)]
/**
 * Tests for what the advisories page shows.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\output\advisories_page
 */
final class advisories_page_test extends \advanced_testcase {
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
     * Before the first check the page says that there was none.
     */
    public function test_never_checked(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        $page = new advisories_page();
        $this->assertSame([], $page->warnings());
        $this->assertNull($page->open_table());
        $this->assertSame('No check has completed yet.', $page->nothing_open_message());
        $this->assertNull($page->recent_table());
        $this->assertSame('', $page->recent_shown_message());
        $this->assertSame(['No check has completed yet.'], $page->state_lines());
        $this->assertNull($page->repositories_table());
    }

    /**
     * After a complete check of the fixture, the three tables have what it stored. The page fetches nothing.
     */
    public function test_after_check(): void {
        $this->resetAfterTest();
        $this->mock_clock_with_frozen(1800000000);
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = '1.0.0 (Build: 1)';
        $registry = fixture_registry::install();
        $this->run_check();
        $requests = count($registry->get_requests());

        $page = new advisories_page();
        $this->assertSame([], $page->warnings());
        $date = userdate(1800000000);
        $link = fn(int $number): string => '<a rel="noreferrer" href="https://registry.example/advisories/EXAMPLE-2026-000'
            . $number . '.html">EXAMPLE-2026-000' . $number . '</a>';
        $plugin = 'CAMP plugin repository<br><small>tool_camp</small>';
        $this->assertSame([
            [$plugin, '1.0.0', 'Affected', 'High', 'Security',
                'Affects every release before 99.0.0<br>' . $link(1), '99.0.0', $date],
            [$plugin, '1.0.0', 'Affected', 'Medium', 'Security',
                'Affects every release from 0.1.0 up to 99.0.0<br>' . $link(2), '99.0.0', $date],
            [$plugin, '1.0.0', 'Affected', 'Low', 'Security',
                'Affects every release from 0.1.0 on<br>' . $link(3), 'None', $date],
        ], $this->rows($page->open_table()));

        $recent = $this->rows($page->recent_table());
        $this->assertCount(7, $recent);
        $this->assertSame('', $page->recent_shown_message());
        $this->assertSame(['7 March 2026', 'block_saltmarsh', 'Critical', 'Security',
            'Affects a plugin the registry does not list, no fixed version<br>' . $link(7), 'Not installed'], $recent[0]);
        $this->assertSame('Withdrawal', $recent[1][3]);
        $this->assertSame(
            ['Not installed', 'Not installed', 'Not installed', 'Installed, not affected', 'Affected', 'Affected', 'Affected'],
            array_column($recent, 5)
        );

        $this->assertSame(["Last complete check: $date", "Last run: $date"], $page->state_lines());
        $this->assertSame(
            [['example', 'https://registry.example', 'Fetched, advisories in the feed: 7']],
            $this->rows($page->repositories_table())
        );
        $this->assertCount($requests, $registry->get_requests());
    }

    /**
     * Open entries: affected before unchecked, then the highest severity, then the last reported.
     */
    public function test_open_order(): void {
        $this->resetAfterTest();
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = '1.0.0';
        $forum = \core_plugin_manager::instance()->get_plugin_info('mod_forum');
        $forum->release = null;
        $forum->versiondisk = 2026010100;
        $record = fn(string $id, string $severity, int $day): array => [
            'advisoryId' => $id, 'severity' => $severity, 'affectedVersions' => '<2.0.0', 'reportedAt' => "2026-01-0$day",
        ];
        $registry = fixture_registry::install();
        $registry->set_json(self::FEED, ['advisories' => [
            'fernhollow/moodle-mod_forum' => [$record('U-low', 'low', 9), $record('U-critical', 'critical', 1)],
            'fernhollow/moodle-tool_camp' => [
                $record('A-unknown', 'x', 9), $record('A-low', 'low', 8), $record('A-high-old', 'high', 1),
                $record('A-high-new', 'high', 2), $record('A-medium', 'medium', 7), $record('A-critical', 'critical', 1),
            ],
        ]]);
        $this->run_check();

        $rows = $this->rows((new advisories_page())->open_table());
        $this->assertSame(
            ['A-critical', 'A-high-new', 'A-high-old', 'A-medium', 'A-low', 'A-unknown', 'U-critical', 'U-low'],
            array_column($rows, 5)
        );
        $this->assertSame('Not stated', $rows[5][3]);
        $this->assertSame(['version 2026010100', 'Could not be checked'], array_slice($rows[6], 1, 2));
        $this->assertStringContainsString('<small>mod_forum</small>', $rows[6][0]);
    }

    /**
     * The recent list has the newest 25 and says how many there are.
     */
    public function test_recent_limit(): void {
        $this->resetAfterTest();
        $records = [];
        foreach (range(1, 26) as $number) {
            $records[] = ['advisoryId' => "E-$number", 'reportedAt' => sprintf('2026-01-%02dT00:00:00Z', $number)];
        }
        $registry = fixture_registry::install();
        $registry->set_json(self::FEED, ['advisories' => ['fernhollow/moodle-local_other' => $records]]);
        $this->run_check();

        // The date is the one the feed states, west of Greenwich too.
        $this->setTimezone('America/New_York');
        $page = new advisories_page();
        $rows = $this->rows($page->recent_table());
        $this->assertSame(array_map(fn(int $number): string => "E-$number", range(26, 2)), array_column($rows, 4));
        $this->assertSame('26 January 2026', $rows[0][0]);
        $this->assertSame('The newest 25 of 26 advisories are shown.', $page->recent_shown_message());
        $this->assertNull($page->open_table());
        $this->assertSame('No stored advisory covers a plugin installed on this site.', $page->nothing_open_message());

        array_pop($records);
        unset($records[0]['reportedAt']);
        $registry->set_json(self::FEED, ['advisories' => ['fernhollow/moodle-local_other' => $records]]);
        $this->run_check();
        $page = new advisories_page();
        $this->assertSame('', $page->recent_shown_message());
        $this->assertSame('Not stated', $this->rows($page->recent_table())[24][0]);
    }

    /**
     * A repository that could not be read is in the state with the reason.
     */
    public function test_failed_repository(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $registry = fixture_registry::install();
        $registry->add_repository('second', 'https://second.example', '', [], []);
        $this->run_check();
        $clock->bump(4 * DAYSECS);
        $registry->set_curl_error(self::FEED, 6, 'No host <b>');
        $this->run_check();
        $this->assertDebuggingCalled();

        $page = new advisories_page();
        $this->assertSame([
            'Last complete check: ' . userdate(1800000000),
            'Last run: ' . userdate($clock->time()),
        ], $page->state_lines());
        $this->assertSame([
            ['example', 'https://registry.example', 'Failed: cURL error 6: No host &lt;b&gt;'],
            ['second', 'https://second.example', 'Fetched, advisories in the feed: 0'],
        ], $this->rows($page->repositories_table()));
        $this->assertSame(['No advisory check has completed since ' . userdate(1800000000) . '.'], $page->warnings());
    }

    /**
     * Without a usable repository there is a warning with a link to the settings, and no debugging
     * note about a line that cannot be used: a note would be printed on the page.
     */
    public function test_no_repository(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        foreach (['', '# nothing', 'not a repository'] as $repos) {
            set_config('repos', $repos, 'tool_camp');
            $warnings = (new advisories_page())->warnings();
            $this->assertDebuggingNotCalled();
            $this->assertSame([advisories_page::no_repository_message()], $warnings);
            $this->assertStringContainsString('/admin/settings.php?section=toolcampsettings"', $warnings[0]);
        }
    }

    /**
     * No value of a feed is markup, and only a web address is a link.
     *
     * @dataProvider hostile_link_provider
     * @param string $link
     * @param string $expected HTML of the id
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('hostile_link_provider')]
    public function test_hostile_values(string $link, string $expected): void {
        $this->resetAfterTest();
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = '1.0.0';
        $registry = fixture_registry::install();
        $registry->set_json(self::FEED, ['advisories' => ['fernhollow/moodle-tool_camp' => [[
            'advisoryId' => 'E<i>',
            'title' => '<script>alert("title")</script> {$a}',
            'severity' => '<u>high</u>',
            'link' => $link,
            'camp' => ['affected-versions' => '<2.0.0', 'fixed-in' => '<img src=x>', 'kind' => '<s>'],
        ]]]]);
        $this->run_check();

        $page = new advisories_page();
        $advisory = '&lt;script&gt;alert(&quot;title&quot;)&lt;/script&gt; {$a}<br>' . $expected;
        $this->assertSame(
            ['Not stated', 'Security', $advisory, '&lt;img src=x&gt;'],
            array_slice($this->rows($page->open_table())[0], 3, 4)
        );
        $this->assertSame($advisory, $this->rows($page->recent_table())[0][4]);
    }

    /**
     * Links, and the id with them.
     *
     * @return array
     */
    public static function hostile_link_provider(): array {
        return [
            'Script' => ['javascript:alert(1)', 'E&lt;i&gt;'],
            'With a space' => ['https://x.example/ onclick=alert(1)', 'E&lt;i&gt;'],
            'None' => ['', 'E&lt;i&gt;'],
            'Quote' => [
                'https://x.example/"onclick="alert(1)',
                '<a rel="noreferrer" href="https://x.example/&quot;onclick=&quot;alert(1)">E&lt;i&gt;</a>',
            ],
            'Address that Moodle cannot parse' => [
                'https://:80',
                '<a rel="noreferrer" href="https://:80">E&lt;i&gt;</a>',
            ],
        ];
    }

    /**
     * An advisory without an id is shown by its title, once.
     */
    public function test_advisory_without_id(): void {
        $advisory = \tool_camp\local\advisories::normalise('fernhollow/moodle-tool_camp', ['title' => 'A title']);
        $this->assertSame('A title', advisories_page::advisory($advisory));
    }

    /**
     * A row converted from 0.5.x has no time at which it was first seen.
     */
    public function test_converted_row(): void {
        global $CFG;
        require_once($CFG->dirroot . '/admin/tool/camp/db/upgradelib.php');
        $this->resetAfterTest();
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = '1.0.0';
        fixture_registry::install();
        set_config('notifiedadvisories', '["example|EXAMPLE-2026-0001|tool_camp"]', 'tool_camp');
        tool_camp_upgrade_convert_notified();

        // The row has no record until a check fills it.
        $this->assertNull((new advisories_page())->open_table());
        $this->run_check();
        $rows = $this->rows((new advisories_page())->open_table());
        $this->assertSame('Not recorded', $rows[0][7]);
        $this->assertNotSame('Not recorded', $rows[1][7]);
    }

    /**
     * A table has a caption, column headers and row headers.
     */
    public function test_table_markup(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        $this->run_check();
        $page = new advisories_page();
        foreach ([$page->open_table(), $page->recent_table(), $page->repositories_table()] as $table) {
            $columns = count($table->head);
            $rows = count($table->data);
            foreach ($table->data as $row) {
                $this->assertCount($columns, $row);
            }
            $html = \html_writer::table($table);
            $this->assertMatchesRegularExpression('~<caption[^>]*>[^<]+</caption>~', $html);
            $this->assertSame($columns, preg_match_all('~<th [^>]*scope="col"~', $html));
            $this->assertSame($rows, preg_match_all('~<th [^>]*scope="row"~', $html));
        }
    }

    /**
     * What the button's run is answered with.
     */
    public function test_run_message(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('second', 'https://second.example');
        $this->assertSame(
            ['The check completed. Advisories open on this site: 3.', notification::NOTIFY_SUCCESS],
            advisories_page::run_message($this->run_check())
        );

        $registry->set_response(self::FEED, 'x');
        $this->assertSame(
            [get_string('checkincomplete', 'tool_camp', '1 of 2'), notification::NOTIFY_WARNING],
            advisories_page::run_message($this->run_check())
        );

        // The page has the warning about this itself.
        set_config('repos', '', 'tool_camp');
        $this->assertSame('', advisories_page::run_message($this->run_check())[0]);
    }

    /**
     * Run the check without sending emails.
     *
     * @return array its result
     */
    protected function run_check(): array {
        $sink = $this->redirectEmails();
        $result = advisory_check::run();
        $sink->close();
        return $result;
    }

    /**
     * The HTML of the cells of a table.
     *
     * @param \html_table $table
     * @return array rows of strings
     */
    protected function rows(\html_table $table): array {
        return array_map(
            fn(array $row): array => array_map(
                fn(mixed $cell): string => $cell instanceof \html_table_cell ? $cell->text : $cell,
                $row
            ),
            $table->data
        );
    }
}
