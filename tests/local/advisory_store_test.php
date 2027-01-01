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

#[\PHPUnit\Framework\Attributes\CoversClass(advisory_store::class)]
/**
 * Tests for the stored advisories and the stored state of the check.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\advisory_store
 */
final class advisory_store_test extends \advanced_testcase {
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
     * An entry has the documented keys, and entries are sorted by the date of the report.
     */
    public function test_entries(): void {
        $this->resetAfterTest();
        $seen = [];
        $this->assertSame(7, advisory_store::save_feed('example', fixture_registry::advisories(), $seen));
        $this->assertCount(7, $seen);

        $entries = advisory_store::entries();
        $this->assertSame(
            array_map(fn(int $number): string => 'EXAMPLE-2026-000' . $number, [7, 6, 5, 4, 3, 2, 1]),
            array_column(array_column($entries, 'advisory'), 'id')
        );
        $plugin = advisories::installed_plugins()['tool_camp'];
        $record = fixture_registry::advisories()['fernhollow/moodle-tool_camp'][0];
        $this->assertIsInt($entries[6]['id']);
        unset($entries[6]['id']);
        $this->assertSame([
            'advisory' => advisories::normalise('fernhollow/moodle-tool_camp', $record),
            'component' => 'tool_camp',
            'repo' => 'example',
            'result' => advisories::AFFECTED,
            'installed' => true,
            'release' => $plugin['release'],
            'version' => $plugin['version'],
            'firstseen' => 0,
            'notified' => 0,
        ], $entries[6]);
        $this->assertSame(
            ['block_saltmarsh', advisories::NOT_AFFECTED, false, '', ''],
            array_map(fn(string $key): mixed => $entries[0][$key], ['component', 'result', 'installed', 'release', 'version'])
        );
    }

    /**
     * Entries reported at the same time are in the order of their rows.
     */
    public function test_entries_same_date(): void {
        $this->resetAfterTest();
        $this->save([['advisoryId' => 'B'], ['advisoryId' => 'A'], ['advisoryId' => 'C']]);
        $this->assertSame(['B', 'A', 'C'], array_column(array_column(advisory_store::entries(), 'advisory'), 'id'));
    }

    /**
     * Entries follow what is installed without a new check, and their times do not change.
     */
    public function test_entries_reflect_installed_plugins(): void {
        global $DB;
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $this->save([['advisoryId' => 'EXAMPLE-1', 'affectedVersions' => '<2.0.0']]);
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $plugininfo->release = '1.0.0';
        advisory_store::mark_notified(array_column(advisory_store::compare(), 'id'));
        $before = $DB->get_records('tool_camp_advisory');

        $clock->bump(HOURSECS);
        $expected = ['1.0.0' => advisories::AFFECTED, '2.0.0' => advisories::NOT_AFFECTED, 'x' => advisories::UNCHECKED];
        foreach ($expected as $release => $result) {
            $plugininfo->release = $release;
            $entry = advisory_store::entries()[0];
            $this->assertSame($result, $entry['result']);
            $this->assertSame($release, $entry['release']);
            $this->assertSame([1800000000, 1800000000], [$entry['firstseen'], $entry['notified']]);
            $this->assertCount($result === advisories::NOT_AFFECTED ? 0 : 1, advisory_store::open());
        }
        $this->assertEquals($before, $DB->get_records('tool_camp_advisory'));
    }

    /**
     * A pair that goes from affected to unchecked stays open since the same time, and is notified again.
     */
    public function test_compare_affected_to_unchecked(): void {
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $this->save([['advisoryId' => 'EXAMPLE-1', 'affectedVersions' => '<2.0.0']]);
        $plugininfo = \core_plugin_manager::instance()->get_plugin_info('tool_camp');
        $plugininfo->release = '1.0.0';
        advisory_store::mark_notified(array_column(advisory_store::compare(), 'id'));

        $clock->bump(HOURSECS);
        $plugininfo->release = null;
        $entry = advisory_store::compare()[0];
        $this->assertSame(
            [advisories::UNCHECKED, 1800000000, 0],
            [$entry['result'], $entry['firstseen'], $entry['notified']]
        );
        $this->assertEquals([$entry], advisory_store::open());
    }

    /**
     * A range that the matcher cannot read counts as covering the installed release. Reading the
     * stored advisories, as the pages do, makes no debugging note about it. The check makes it.
     */
    public function test_unreadable_range(): void {
        $this->resetAfterTest();
        \core_plugin_manager::instance()->get_plugin_info('tool_camp')->release = '1.0.5';
        $this->save([['advisoryId' => 'EXAMPLE-1', 'affectedVersions' => '1.0.3|1.0.4|<1.0.5,!=1.0.5']]);

        $this->assertSame(advisories::AFFECTED, advisory_store::entries()[0]['result']);
        $this->assertCount(1, advisory_store::open());
        $this->assertDebuggingNotCalled();

        $this->assertCount(1, advisory_store::compare());
        $this->assertDebuggingCalledCount(2, [
            'tool_camp: unparseable advisory constraint clause: 1.0.3|1.0.4|&lt;1.0.5',
            'tool_camp: unparseable advisory constraint clause: !=1.0.5',
        ]);
    }

    /**
     * A row is written when the feed or the repository's name changed, and only then.
     */
    public function test_save_feed_writes_changes_only(): void {
        global $DB;
        $this->resetAfterTest();
        $clock = $this->mock_clock_with_frozen(1800000000);
        $record = ['advisoryId' => 'EXAMPLE-1', 'title' => 'A title', 'reportedAt' => '2026-03-01T12:00:00Z'];
        $this->save([$record]);
        $row = $DB->get_record('tool_camp_advisory', []);
        $this->assertEquals(
            ['EXAMPLE-1', 'tool_camp', 'example', gmmktime(12, 0, 0, 3, 1, 2026), 'notaffected', 1800000000],
            [$row->advisoryid, $row->component, $row->repo, $row->reportedat, $row->status, $row->timemodified]
        );

        $clock->bump();
        $this->save([$record]);
        $this->assertEquals($row, $DB->get_record('tool_camp_advisory', []));

        $record['title'] = 'Another title';
        $this->save([$record]);
        $this->assertEquals($clock->time(), $DB->get_field('tool_camp_advisory', 'timemodified', ['id' => $row->id]));
        $this->assertSame('Another title', advisory_store::entries()[0]['advisory']['title']);

        $clock->bump();
        $this->save([$record], str_repeat('n', 120));
        $this->assertEquals($clock->time(), $DB->get_field('tool_camp_advisory', 'timemodified', ['id' => $row->id]));
        $this->assertSame(str_repeat('n', 100), advisory_store::entries()[0]['repo']);
    }

    /**
     * Entries of a feed that are not records are passed over, and so is an advisory listed twice.
     */
    public function test_save_feed_malformed_records(): void {
        $this->resetAfterTest();
        $record = fixture_registry::advisories()['fernhollow/moodle-tool_camp'][0];
        $seen = [];
        $this->assertSame(1, advisory_store::save_feed('example', [
            7 => [$record],
            'fernhollow/moodle-tool_camp' => ['text', null, 7, [], $record, $record],
            'other/moodle-tool_camp' => 'text',
            'another/moodle-tool_camp' => [$record],
        ], $seen));
        $this->assertSame(['EXAMPLE-2026-0001|tool_camp' => true], $seen);
        $this->assertCount(1, advisory_store::entries());
    }

    /**
     * Two ids that differ in case are stored without an error, whatever the database makes of them.
     */
    public function test_save_feed_ids_that_differ_in_case(): void {
        global $DB;
        $this->resetAfterTest();
        $this->save([['advisoryId' => 'EXAMPLE-A'], ['advisoryId' => 'example-a']]);
        $rows = $DB->get_records('tool_camp_advisory');

        $seen = $this->save([['advisoryId' => 'EXAMPLE-A'], ['advisoryId' => 'example-a']]);
        $this->assertSame(0, advisory_store::delete_unseen($seen));
        $this->assertEquals($rows, $DB->get_records('tool_camp_advisory'));
    }

    /**
     * What a hostile feed says is stored as text and comes back as it was.
     */
    public function test_hostile_values(): void {
        $this->resetAfterTest();
        $record = [
            'advisoryId' => "'); DROP TABLE x; -- é€😀",
            'title' => '<script>alert("title")</script> &lt;img&gt; \\ {$a} ' . "line\nbreak\u{2028}",
            'link' => 'javascript:alert(1)',
            'affectedVersions' => '<99.0.0 & <i>x</i>',
            'reportedAt' => '9999-12-31T23:59:59Z',
        ];
        $this->save([$record]);
        $advisory = advisory_store::entries()[0]['advisory'];
        $this->assertSame(advisories::normalise('fernhollow/moodle-tool_camp', $record), $advisory);
        $this->assertSame($record['advisoryId'], $advisory['id']);
        $this->assertSame($record['link'], $advisory['link']);
        $this->assertStringStartsWith('<script>alert("title")</script> &lt;img&gt;', $advisory['title']);

        // A null character cannot be stored in every database, so it is left out.
        $this->save([['advisoryId' => "EXAMPLE\0-1"]]);
        $this->assertSame('EXAMPLE-1', advisory_store::entries()[1]['advisory']['id']);
    }

    /**
     * A row whose record is missing or does not have the expected shape is not an entry.
     */
    public function test_unreadable_record(): void {
        global $DB;
        $this->resetAfterTest();
        $this->save([['advisoryId' => 'EXAMPLE-1']]);
        $json = $DB->get_field('tool_camp_advisory', 'record', []);
        $record = json_decode($json, true);
        $wrong = [
            null, '', 'x', 'null', '[]',
            json_encode(array_diff_key($record, ['range' => ''])),
            json_encode(['title' => null] + $record),
            json_encode(['versions' => [1]] + $record),
        ];
        foreach ($wrong as $value) {
            $DB->set_field('tool_camp_advisory', 'record', $value, []);
            $this->assertSame([], advisory_store::entries());
            $this->assertSame([], advisory_store::compare());
        }

        // The next check repairs it.
        $this->save([['advisoryId' => 'EXAMPLE-1']]);
        $this->assertSame($json, $DB->get_field('tool_camp_advisory', 'record', []));
        $this->assertCount(1, advisory_store::entries());
    }

    /**
     * The state of the check has every key, whatever is stored.
     */
    public function test_check_state(): void {
        $this->resetAfterTest();
        $none = ['time' => 0, 'complete' => false, 'norepos' => false, 'repos' => []];
        unset_config('lastcheck', 'tool_camp');
        $this->assertSame($none, advisory_store::check_state());
        set_config('lastcheck', 'x', 'tool_camp');
        $this->assertSame($none, advisory_store::check_state());
        set_config('lastcheck', '{"time": 5, "other": 1}', 'tool_camp');
        $this->assertSame(array_merge($none, ['time' => 5]), advisory_store::check_state());
    }

    /**
     * Days without a complete check count from the later of the two times, and not at all without either.
     */
    public function test_is_stale(): void {
        $this->resetAfterTest();
        $now = $this->mock_clock_with_frozen()->time();
        foreach (['checkssince', 'lastcompletecheck', 'staledays'] as $name) {
            unset_config($name, 'tool_camp');
        }
        $this->assertFalse(advisory_store::is_stale());

        set_config('checkssince', $now - 3 * DAYSECS - 1, 'tool_camp');
        $this->assertTrue(advisory_store::is_stale());
        $this->assertTrue(advisory_store::is_stale_notice_due());
        advisory_store::mark_stale_notified();
        $this->assertTrue(advisory_store::is_stale());
        $this->assertFalse(advisory_store::is_stale_notice_due());

        set_config('staledays', 7, 'tool_camp');
        $this->assertFalse(advisory_store::is_stale());
        set_config('staledays', 1, 'tool_camp');
        set_config('lastcompletecheck', $now - DAYSECS, 'tool_camp');
        $this->assertFalse(advisory_store::is_stale());
        set_config('lastcompletecheck', $now - DAYSECS - 1, 'tool_camp');
        $this->assertTrue(advisory_store::is_stale());
    }

    /**
     * Store records for tool_camp.
     *
     * @param array $records
     * @param string $reponame
     * @return array the pairs that were stored
     */
    protected function save(array $records, string $reponame = 'example'): array {
        $seen = [];
        advisory_store::save_feed($reponame, ['fernhollow/moodle-tool_camp' => $records], $seen);
        return $seen;
    }
}
