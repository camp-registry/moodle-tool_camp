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

#[\PHPUnit\Framework\Attributes\CoversClass(advisory_check::class)]
/**
 * Tests for a run of the advisory check.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\advisory_check
 */
final class advisory_check_test extends \advanced_testcase {
    /** @var string address of the fixture's feed */
    protected const FEED = fixture_registry::URL . '/security-advisories.json';

    /** @var string[] the advisories of the fixture that affect tool_camp */
    protected const AFFECTING = ['EXAMPLE-2026-0001', 'EXAMPLE-2026-0002', 'EXAMPLE-2026-0003'];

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
     * A run that read every feed is complete, at the clock's time.
     */
    public function test_complete(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        $clock = $this->mock_clock_with_frozen(1800000000);
        set_config('stalenotified', 1, 'tool_camp');

        [$result, $notices] = $this->run_check();

        $this->assertFalse($result['norepos']);
        $this->assertTrue($result['complete']);
        $this->assertSame([[
            'name' => fixture_registry::NAME,
            'url' => fixture_registry::URL,
            'ok' => true,
            'reason' => '',
            'detail' => '',
            'advisories' => 7,
        ]], $result['repos']);
        $this->assertSame(self::AFFECTING, $this->ids($result['pending']));
        $this->assertSame(array_reverse(self::AFFECTING), $this->ids($result['open']));
        $this->assertSame([$clock->time()], array_values(array_unique(array_column($result['open'], 'notified'))));
        $this->assertSame(3, $result['notified']);
        $this->assertFalse($result['stale']);
        $this->assertCount(1, $notices);

        $this->assertSame($clock->time(), advisory_store::last_complete());
        $this->assertFalse(get_config('tool_camp', 'stalenotified'));
        $this->assertSame(
            ['time' => $clock->time(), 'complete' => true, 'norepos' => false, 'repos' => $result['repos']],
            advisory_store::check_state()
        );
    }

    /**
     * A feed that cannot be read makes the run incomplete and is recorded with its reason.
     *
     * @dataProvider failing_feed_provider
     * @param string $body
     * @param int $status HTTP status, 0 for a cURL error
     * @param string $reason
     * @param string $detail
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failing_feed_provider')]
    public function test_failing_feed(string $body, int $status, string $reason, string $detail): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $this->fail_feed($registry, $body, $status);

        [$result, $notices] = $this->run_check();

        $this->assertDebuggingCalledCount($status === 200 ? 0 : 1);
        $this->assertFalse($result['complete']);
        $this->assertSame([[
            'name' => fixture_registry::NAME,
            'url' => fixture_registry::URL,
            'ok' => false,
            'reason' => $reason,
            'detail' => $detail,
            'advisories' => 0,
        ]], $result['repos']);
        $this->assertSame($result['repos'], advisory_store::check_state()['repos']);
        $this->assertFalse(advisory_store::check_state()['complete']);
        $this->assertFalse(get_config('tool_camp', 'lastcompletecheck'));
        $this->assertSame([], $result['open']);
        $this->assertCount(0, $notices);
    }

    /**
     * Feeds that cannot be read.
     *
     * @return array
     */
    public static function failing_feed_provider(): array {
        return [
            'Unreachable' => ['', 0, 'curl', '7: Could not connect'],
            'Not found' => ['', 404, 'status', '404'],
            'Not JSON' => ['<html></html>', 200, 'notjson', ''],
            'No advisories' => ['{"packages": {}}', 200, 'nofeed', ''],
        ];
    }

    /**
     * The advisories of a repository are used when the one before it is down.
     */
    public function test_one_of_two_repositories_down(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('second', 'https://second.example');
        $this->fail_feed($registry, '', 503);

        [$result, $notices] = $this->run_check();

        $this->assertDebuggingCalledCount(1);
        $this->assertFalse($result['complete']);
        $this->assertSame([false, true], array_column($result['repos'], 'ok'));
        $this->assertSame(self::AFFECTING, $this->ids($result['pending']));
        $this->assertSame(['second', 'second', 'second'], array_column($result['open'], 'repo'));
        $this->assertSame(3, $result['notified']);
        $this->assertCount(1, $notices);
        $this->assertSame(0, advisory_store::last_complete());
    }

    /**
     * An advisory in two repositories is one row of the first, and one that only the second has is added.
     */
    public function test_two_repositories(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $feed = fixture_registry::advisories();
        $extra = $feed['fernhollow/moodle-tool_camp'][0];
        $extra['advisoryId'] = 'EXAMPLE-2026-0099';
        $feed['fernhollow/moodle-tool_camp'][0]['title'] = 'Another title';
        $feed['fernhollow/moodle-tool_camp'][] = $extra;
        $registry->add_repository('second', 'https://second.example', '', [], $feed);

        [$result] = $this->run_check();

        $this->assertSame([7, 1], array_column($result['repos'], 'advisories'));
        $found = array_combine($this->ids($result['pending']), array_column($result['pending'], 'repo'));
        $this->assertSame([
            'EXAMPLE-2026-0001' => fixture_registry::NAME,
            'EXAMPLE-2026-0002' => fixture_registry::NAME,
            'EXAMPLE-2026-0003' => fixture_registry::NAME,
            'EXAMPLE-2026-0099' => 'second',
        ], $found);
        $this->assertSame('Affects every release before 99.0.0', $result['pending'][0]['advisory']['title']);
        $this->assertCount(8, advisory_store::entries());
    }

    /**
     * Without a repository nothing is fetched or compared, and the run is stored as not complete.
     */
    public function test_no_repository(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        set_config('repos', '', 'tool_camp');
        $clock = $this->mock_clock_with_frozen();

        [$result, $notices] = $this->run_check();

        $this->assertSame([
            'norepos' => true,
            'complete' => false,
            'repos' => [],
            'open' => [],
            'pending' => [],
            'notified' => 0,
            'stale' => false,
        ], $result);
        $this->assertSame([], $registry->get_requests());
        $this->assertCount(0, $notices);
        $this->assertSame(
            ['time' => $clock->time(), 'complete' => false, 'norepos' => true, 'repos' => []],
            advisory_store::check_state()
        );
        $this->assertSame(0, advisory_store::last_complete());
    }

    /**
     * Without a repository there is one notice too, after the days in the setting.
     */
    public function test_no_repository_stale(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        set_config('repos', '', 'tool_camp');
        $clock = $this->mock_clock_with_frozen(1800000000);
        set_config('checkssince', $clock->time(), 'tool_camp');

        $clock->bump(3 * DAYSECS);
        $this->assertSame([false, 0], $this->stale_and_notices());
        $clock->bump(1);
        $this->assertSame([true, 1], $this->stale_and_notices());
        $this->assertEquals($clock->time(), get_config('tool_camp', 'stalenotified'));
        $clock->bump(WEEKSECS);
        $this->assertSame([false, 0], $this->stale_and_notices());

        // A repository that cannot be read is the same gap.
        $registry->add_repository('second', 'https://second.example');
        $registry->set_response('https://second.example/security-advisories.json', 'x');
        $this->assertSame([false, 0], $this->stale_and_notices());
    }

    /**
     * A run does not start while another one holds the lock, and releases the lock when it ends.
     */
    public function test_lock(): void {
        global $CFG;
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        // The PostgreSQL factory gives a process a lock it already holds, this one does not.
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        $check = new class extends advisory_check {
            /** @var int do not wait */
            protected const LOCK_TIMEOUT = 0;
        };

        $lock = \core\lock\lock_config::get_lock_factory('tool_camp')->get_lock('advisorycheck', 0);
        try {
            $check::run();
            $this->fail('The check ran.');
        } catch (\moodle_exception $e) {
            $this->assertSame('checkrunning', $e->errorcode);
        } finally {
            $lock->release();
        }
        $this->assertSame([], $registry->get_requests());
        $this->assertSame(0, advisory_store::check_state()['time']);

        $this->assertTrue($check::run()['complete']);
        $this->assertTrue($check::run()['complete']);
    }

    /**
     * The lock is released when a run ends with an exception.
     */
    public function test_lock_after_exception(): void {
        global $CFG;
        $this->resetAfterTest();
        fixture_registry::install();
        $CFG->lock_factory = '\core\lock\db_record_lock_factory';
        \core\di::set(http::class, new class extends http {
            #[\Override]
            public function get(string $url, ?array $headers = null): string|false {
                throw new \coding_exception('Broken');
            }
        });
        try {
            advisory_check::run();
            $this->fail('The check ran.');
        } catch (\coding_exception $e) {
            $this->assertStringContainsString('Broken', $e->getMessage());
        }

        $lock = \core\lock\lock_config::get_lock_factory('tool_camp')->get_lock('advisorycheck', 0);
        $this->assertNotFalse($lock);
        $lock->release();
    }

    /**
     * A user name and password in an address are used for the request and not stored.
     *
     * @dataProvider credentials_provider
     * @param string $address as in the repository list
     * @param string $stored
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('credentials_provider')]
    public function test_credentials_are_not_stored(string $address, string $stored): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        set_config('repos', '', 'tool_camp');
        $registry->add_repository('private', $address);

        // Once with a feed that can be read and once with one that cannot.
        foreach ([true, false] as $ok) {
            if (!$ok) {
                $registry->set_response($address . '/security-advisories.json', 'x');
            }
            [$result] = $this->run_check();
            $this->assertSame([[$stored, $ok]], array_map(fn($repo): array => [$repo['url'], $repo['ok']], $result['repos']));
            $this->assertSame($result['repos'], advisory_store::check_state()['repos']);
            $this->assertStringNotContainsString('secret', get_config('tool_camp', 'lastcheck'));
        }
        $this->assertCount(2, $registry->get_requests($address . '/security-advisories.json'));
    }

    /**
     * Addresses with and without credentials.
     *
     * @return array
     */
    public static function credentials_provider(): array {
        return [
            'User and password' => ['https://user:secret@host.example', 'https://host.example'],
            'Password with an at sign' => ['https://user:p@secret@host.example/feed', 'https://host.example/feed'],
            'User only' => ['https://secret@host.example:8443', 'https://host.example:8443'],
            'At sign in the path' => ['https://host.example/feed@2', 'https://host.example/feed@2'],
        ];
    }

    /**
     * There is one notice in each gap without a complete check.
     */
    public function test_stale(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $good = json_encode(['advisories' => []]);
        $clock = $this->mock_clock_with_frozen(1800000000);
        set_config('checkssince', $clock->time(), 'tool_camp');

        // No check has completed yet, so the days count from checkssince.
        $registry->set_response(self::FEED, 'x');
        $clock->bump(3 * DAYSECS);
        $this->assertSame([false, 0], $this->stale_and_notices());
        $clock->bump(1);
        $this->assertSame([true, 1], $this->stale_and_notices());
        $clock->bump(WEEKSECS);
        $this->assertSame([false, 0], $this->stale_and_notices());

        // A complete check ends the gap.
        $registry->set_response(self::FEED, $good);
        $this->assertSame([false, 0], $this->stale_and_notices());
        $this->assertFalse(get_config('tool_camp', 'stalenotified'));

        // The next gap counts from that check, by the days in the setting.
        set_config('staledays', 7, 'tool_camp');
        $registry->set_response(self::FEED, 'x');
        $clock->bump(WEEKSECS);
        $this->assertSame([false, 0], $this->stale_and_notices());
        $clock->bump(1);
        $this->assertSame([true, 1], $this->stale_and_notices());
        $this->assertSame([false, 0], $this->stale_and_notices());
    }

    /**
     * A notice that the site is not being checked is tried again when it reached nobody.
     */
    public function test_stale_notice_is_retried(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response(self::FEED, 'x');
        set_config('checkssince', time() - WEEKSECS, 'tool_camp');

        set_config('tool_camp_checkstale_disable', 1, 'message');
        $this->assertSame([false, 0], $this->stale_and_notices());

        unset_config('tool_camp_checkstale_disable', 'message');
        $this->assertSame([true, 1], $this->stale_and_notices());
    }

    /**
     * An advisory is notified once, and a notice that reached nobody is tried again.
     */
    public function test_notified_once(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        set_config('tool_camp_advisory_disable', 1, 'message');
        [$result, $notices] = $this->run_check();
        $this->assertCount(3, $result['pending']);
        $this->assertSame(0, $result['notified']);
        $this->assertCount(0, $notices);

        unset_config('tool_camp_advisory_disable', 'message');
        [$result, $notices] = $this->run_check();
        $this->assertCount(3, $result['pending']);
        $this->assertSame(3, $result['notified']);
        $this->assertCount(1, $notices);

        [$result, $notices] = $this->run_check();
        $this->assertCount(3, $result['open']);
        $this->assertSame([], $result['pending']);
        $this->assertSame(0, $result['notified']);
        $this->assertCount(0, $notices);
    }

    /**
     * Renaming a repository line does not send its advisories again.
     */
    public function test_renamed_repository(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        $this->run_check();

        set_config('repos', 'renamed|' . fixture_registry::URL, 'tool_camp');
        [$result, $notices] = $this->run_check();

        $this->assertSame([], $result['pending']);
        $this->assertCount(0, $notices);
        $this->assertSame(['renamed', 'renamed', 'renamed'], array_column($result['open'], 'repo'));
    }

    /**
     * A plugin that is affected again after an update is notified again.
     */
    public function test_affected_again(): void {
        global $DB;
        $this->resetAfterTest();
        fixture_registry::install();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $where = ['advisoryid' => 'EXAMPLE-2026-0001'];
        $fields = 'status, timefirstseen, timenotified';

        $plugininfo->release = '1.0.0';
        $this->run_check();
        $this->assertEquals(
            (object) ['status' => 'affected', 'timefirstseen' => 1800000000, 'timenotified' => 1800000000],
            $DB->get_record('tool_camp_advisory', $where, $fields)
        );

        $clock->bump(HOURSECS);
        $plugininfo->release = '99.0.0';
        [$result] = $this->run_check();
        $this->assertNotContains('EXAMPLE-2026-0001', $this->ids($result['open']));
        $this->assertEquals(
            (object) ['status' => 'notaffected', 'timefirstseen' => 0, 'timenotified' => 0],
            $DB->get_record('tool_camp_advisory', $where, $fields)
        );

        $clock->bump(HOURSECS);
        $plugininfo->release = '1.0.0';
        [$result, $notices] = $this->run_check();
        $this->assertSame(['EXAMPLE-2026-0001', 'EXAMPLE-2026-0002'], $this->ids($result['pending']));
        $this->assertCount(1, $notices);
        $this->assertEquals(
            (object) ['status' => 'affected', 'timefirstseen' => $clock->time(), 'timenotified' => $clock->time()],
            $DB->get_record('tool_camp_advisory', $where, $fields)
        );
    }

    /**
     * An advisory that left the feed is deleted by a complete run and kept by an incomplete one.
     */
    public function test_advisory_left_the_feed(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('second', 'https://second.example', '', [], []);
        $this->run_check();
        $this->assertCount(7, advisory_store::entries());

        $feed = fixture_registry::advisories();
        array_shift($feed['fernhollow/moodle-tool_camp']);
        $registry->set_json(self::FEED, ['advisories' => $feed]);
        $registry->set_response('https://second.example/security-advisories.json', 'x');
        [$result] = $this->run_check();
        $this->assertFalse($result['complete']);
        $this->assertCount(7, advisory_store::entries());
        $this->assertContains('EXAMPLE-2026-0001', $this->ids($result['open']));

        $registry->set_json('https://second.example/security-advisories.json', ['advisories' => []]);
        [$result] = $this->run_check();
        $this->assertTrue($result['complete']);
        $this->assertCount(6, advisory_store::entries());
        $this->assertNotContains('EXAMPLE-2026-0001', $this->ids($result['open']));
    }

    /**
     * A plugin with an "-rN" release, and one without a release, are found through the camp object.
     */
    public function test_camp_object(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $record = fixture_registry::advisories()['fernhollow/moodle-mod_lanternquiz'][0];
        $registry->set_json(self::FEED, ['advisories' => ['fernhollow/moodle-tool_camp' => [$record]]]);
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');

        $results = [];
        foreach (['v5.3-r1', 'v5.3-r2', null] as $release) {
            $plugininfo->release = $release;
            $results[] = array_column($this->run_check()[0]['open'], 'result');
        }
        $plugininfo->versiondisk = $record['camp']['affected-moodle-versions'][0];
        $results[] = array_column($this->run_check()[0]['open'], 'result');

        $this->assertSame([[advisories::AFFECTED], [], [advisories::UNCHECKED], [advisories::AFFECTED]], $results);
    }

    /**
     * An installed plugin that cannot be compared is open and unchecked.
     */
    public function test_unchecked(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = null;

        [$result, $notices] = $this->run_check();

        // All four advisories that name the plugin, also the one for releases from 99.0.0 on.
        $this->assertCount(4, $result['open']);
        $this->assertSame([advisories::UNCHECKED], array_values(array_unique(array_column($result['open'], 'result'))));
        $this->assertCount(4, $result['pending']);
        $this->assertSame(4, $result['notified']);
        $this->assertCount(1, $notices);
    }

    /**
     * Make the fixture's feed fail.
     *
     * @param fixture_registry $registry
     * @param string $body
     * @param int $status HTTP status, 0 for a cURL error
     */
    protected function fail_feed(fixture_registry $registry, string $body, int $status): void {
        if ($status === 0) {
            $registry->set_curl_error(self::FEED);
        } else {
            $registry->set_response(self::FEED, $body, $status);
        }
    }

    /**
     * The advisory ids of entries.
     *
     * @param array $entries
     * @return array
     */
    protected function ids(array $entries): array {
        return array_column(array_column($entries, 'advisory'), 'id');
    }

    /**
     * Run the check, and return whether the notice about missing checks was sent and the number of notices sent.
     *
     * @return array [bool, int]
     */
    protected function stale_and_notices(): array {
        [$result, $notices] = $this->run_check();
        return [$result['stale'], count($notices)];
    }

    /**
     * Run the check.
     *
     * @return array [result, notifications it stored for the one administrator]
     */
    protected function run_check(): array {
        global $DB;
        // The emails are held back until the test's transaction ends, so the stored notifications are counted.
        $before = $DB->get_records('notifications');
        $result = advisory_check::run();
        return [$result, array_values(array_diff_key($DB->get_records('notifications'), $before))];
    }
}
