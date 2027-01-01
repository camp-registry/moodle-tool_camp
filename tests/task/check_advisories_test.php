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

namespace tool_camp\task;

use tool_camp\local\advisory_store;
use tool_camp\tests\fixture_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(check_advisories::class)]
/**
 * Tests for the scheduled task: what it prints, and when it fails.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\task\check_advisories
 */
final class check_advisories_test extends \advanced_testcase {
    /** @var string line about a feed that was read */
    protected const FETCHED = 'tool_camp: repository "example" (https://registry.example): fetched, advisories in the feed: 7.';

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
     * A complete check prints what it did and does not fail, with new advisories and without.
     */
    public function test_complete(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertNull($exception);
        $this->assertSame([
            self::FETCHED,
            'tool_camp: advisories that affect installed plugins: 3; could not be checked: 0; new: 3.',
            'tool_camp: notices accepted for 3 of 3.',
        ], $lines);
        $this->assertCount(1, $notices);

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertNull($exception);
        $this->assertSame([
            self::FETCHED,
            'tool_camp: advisories that affect installed plugins: 3; could not be checked: 0; new: 0.',
        ], $lines);
        $this->assertCount(0, $notices);
    }

    /**
     * The summary is printed when there is no open advisory.
     */
    public function test_nothing_open(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_json(fixture_registry::URL . '/security-advisories.json', ['advisories' => []]);

        [$lines, $exception] = $this->run_task();
        $this->assertNull($exception);
        $this->assertSame([
            'tool_camp: repository "example" (https://registry.example): fetched, advisories in the feed: 0.',
            'tool_camp: advisories that affect installed plugins: 0; could not be checked: 0; new: 0.',
        ], $lines);
    }

    /**
     * Without a repository the task says so, requests nothing and does not fail.
     */
    public function test_no_repository(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        set_config('repos', "# nothing\n", 'tool_camp');

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertNull($exception);
        $this->assertSame([
            'tool_camp: the advisory check did not run: the repository list is empty or none of its lines can be used.',
        ], $lines);
        $this->assertCount(0, $notices);
        $this->assertSame([], $registry->get_requests());
    }

    /**
     * The task fails when another check holds the lock, so that Moodle tries it again.
     */
    public function test_another_check_is_running(): void {
        global $CFG;
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        // A factory whose locks are all taken, so that the test does not wait.
        $CFG->lock_factory = get_class(new class ('test') extends \core\lock\db_record_lock_factory {
            /**
             * Get no lock.
             *
             * @param string $resource
             * @param int $timeout
             * @param int $maxlifetime
             * @return bool
             */
            public function get_lock($resource, $timeout, $maxlifetime = 86400) {
                return false;
            }
        });

        [$lines, $exception] = $this->run_task();
        $this->assertSame('checkrunning', $exception->errorcode);
        $this->assertSame([''], $lines);
        $this->assertSame([], $registry->get_requests());
    }

    /**
     * A feed that cannot be read fails the task after its reason was printed.
     *
     * @dataProvider failing_feed_provider
     * @param string $body
     * @param int $status HTTP status, 0 for a cURL error
     * @param string $printed
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('failing_feed_provider')]
    public function test_failing_feed(string $body, int $status, string $printed): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $url = fixture_registry::URL . '/security-advisories.json';
        if ($status === 0) {
            $registry->set_curl_error($url);
        } else {
            $registry->set_response($url, $body, $status);
        }

        [$lines, $exception] = $this->run_task();
        $this->assertDebuggingCalledCount($status === 200 ? 0 : 1);
        $this->assertSame([
            'tool_camp: repository "example" (https://registry.example): FAILED, ' . $printed . '.',
            'tool_camp: advisories that affect installed plugins: 0; could not be checked: 0; new: 0.',
        ], $lines);
        $this->assertInstanceOf(\moodle_exception::class, $exception);
        $this->assertStringContainsString(get_string('checkincomplete', 'tool_camp', '1 of 1'), $exception->getMessage());
        $this->assertSame(0, advisory_store::last_complete());
    }

    /**
     * Feeds that cannot be read.
     *
     * @return array
     */
    public static function failing_feed_provider(): array {
        return [
            'Unreachable' => ['', 0, 'cURL error 7: Could not connect'],
            'Not found' => ['', 404, 'HTTP status 404'],
            'Not JSON' => ['<html></html>', 200, 'the response is not JSON'],
            'No advisories' => ['{"packages": {}}', 200, 'the response is JSON but has no list of advisories'],
        ];
    }

    /**
     * With one of two repositories down, the advisories of the other are notified before the task fails.
     */
    public function test_one_of_two_repositories_down(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->add_repository('second', 'https://second.example');
        $registry->set_response(fixture_registry::URL . '/security-advisories.json', '', 503);

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertDebuggingCalledCount(1);
        $this->assertSame([
            'tool_camp: repository "example" (https://registry.example): FAILED, HTTP status 503.',
            'tool_camp: repository "second" (https://second.example): fetched, advisories in the feed: 7.',
            'tool_camp: advisories that affect installed plugins: 3; could not be checked: 0; new: 3.',
            'tool_camp: notices accepted for 3 of 3.',
        ], $lines);
        $this->assertCount(1, $notices);
        $this->assertStringContainsString(get_string('checkincomplete', 'tool_camp', '1 of 2'), $exception->getMessage());
    }

    /**
     * Each plugin that could not be checked has a line, with its version when it has no release.
     */
    public function test_unchecked(): void {
        global $DB;
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_json(fixture_registry::URL . '/security-advisories.json', ['advisories' => [
            'fernhollow/moodle-tool_camp' => [['advisoryId' => "EXAMPLE\n\e[31m-1", 'affectedVersions' => '<99.0.0']],
        ]]);
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $plugininfo->versiondisk = 2026010100;

        foreach (['' => '2026010100', 'Release' => 'Release'] as $release => $printed) {
            $DB->delete_records('tool_camp_advisory');
            $plugininfo->release = $release ?: null;
            [$lines, $exception, $notices] = $this->run_task();
            $this->assertNull($exception);
            $this->assertSame([
                'tool_camp: repository "example" (https://registry.example): fetched, advisories in the feed: 1.',
                'tool_camp: advisories that affect installed plugins: 0; could not be checked: 1; new: 1.',
                'tool_camp: could not be checked: tool_camp ' . $printed . ' (EXAMPLE [31m-1).',
                'tool_camp: notices accepted for 1 of 1.',
            ], $lines);
            $this->assertCount(1, $notices);
        }
    }

    /**
     * The task says when it told administrators that the site is not being checked.
     */
    public function test_stale(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response(fixture_registry::URL . '/security-advisories.json', 'x');
        set_config('checkssince', time() - 4 * DAYSECS, 'tool_camp');
        $line = 'tool_camp: administrators were told that advisories are not being checked.';

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertSame($line, end($lines));
        $this->assertCount(1, $notices);
        $this->assertNotNull($exception);

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertNotContains($line, $lines);
        $this->assertCount(0, $notices);
        $this->assertNotNull($exception);
    }

    /**
     * The same line follows when there is no repository, and the task does not fail.
     */
    public function test_no_repository_stale(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        set_config('repos', '', 'tool_camp');
        set_config('checkssince', time() - 4 * DAYSECS, 'tool_camp');
        $line = 'tool_camp: the advisory check did not run: the repository list is empty or none of its lines can be used.';

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertNull($exception);
        $this->assertSame([$line, 'tool_camp: administrators were told that advisories are not being checked.'], $lines);
        $this->assertCount(1, $notices);

        [$lines, $exception, $notices] = $this->run_task();
        $this->assertNull($exception);
        $this->assertSame([$line], $lines);
        $this->assertCount(0, $notices);
    }

    /**
     * Run the task.
     *
     * @return array [lines it printed, exception it threw or null, notifications it stored for the one administrator]
     */
    protected function run_task(): array {
        global $DB;
        // The emails are held back until the test's transaction ends, so the stored notifications are counted.
        $before = $DB->get_records('notifications');
        $exception = null;
        ob_start();
        try {
            (new check_advisories())->execute();
        } catch (\moodle_exception $e) {
            $exception = $e;
        } finally {
            $output = ob_get_clean();
        }
        $notices = array_values(array_diff_key($DB->get_records('notifications'), $before));
        return [explode("\n", trim($output)), $exception, $notices];
    }
}
