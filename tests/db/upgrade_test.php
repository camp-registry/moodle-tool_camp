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

namespace tool_camp\db;

use tool_camp\local\advisory_check;
use tool_camp\tests\fixture_registry;

#[\PHPUnit\Framework\Attributes\CoversFunction('tool_camp_upgrade_convert_notified')]
#[\PHPUnit\Framework\Attributes\CoversFunction('tool_camp_upgrade_keep_repos')]
#[\PHPUnit\Framework\Attributes\CoversFunction('xmldb_tool_camp_install')]
#[\PHPUnit\Framework\Attributes\CoversFunction('xmldb_tool_camp_upgrade')]
/**
 * Tests for the installation and the upgrade from 0.5.x.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers ::tool_camp_upgrade_convert_notified
 * @covers ::tool_camp_upgrade_keep_repos
 * @covers ::xmldb_tool_camp_install
 * @covers ::xmldb_tool_camp_upgrade
 */
final class upgrade_test extends \advanced_testcase {
    /**
     * Load the functions under test.
     */
    protected function setUp(): void {
        global $CFG;
        parent::setUp();
        require_once($CFG->libdir . '/upgradelib.php');
        require_once(__DIR__ . '/../../db/install.php');
        require_once(__DIR__ . '/../../db/upgrade.php');
        require_once(__DIR__ . '/../../db/upgradelib.php');
    }

    /**
     * What the notifiedadvisories setting becomes.
     *
     * @dataProvider convert_provider
     * @param string|null $stored the setting, null for none
     * @param array $expected "id|component" of the rows
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('convert_provider')]
    public function test_convert_notified(?string $stored, array $expected): void {
        global $DB;
        $this->resetAfterTest();
        set_config('notifiedadvisories', $stored, 'tool_camp');

        $before = time();
        $this->assertSame(count($expected), tool_camp_upgrade_convert_notified());
        $after = time();

        $rows = array_values($DB->get_records('tool_camp_advisory', null, 'id'));
        $this->assertSame($expected, array_map(fn($row): string => $row->advisoryid . '|' . $row->component, $rows));
        foreach ($rows as $row) {
            $this->assertSame(['', null, 'affected'], [$row->repo, $row->record, $row->status]);
            $this->assertEquals([0, 0], [$row->reportedat, $row->timefirstseen]);
            $this->assertGreaterThanOrEqual($before, $row->timenotified);
            $this->assertLessThanOrEqual($after, $row->timenotified);
        }
        $this->assertFalse(get_config('tool_camp', 'notifiedadvisories'));

        // A step that was interrupted can run again.
        set_config('notifiedadvisories', $stored, 'tool_camp');
        $this->assertSame(0, tool_camp_upgrade_convert_notified());
        $this->assertSame(count($expected), $DB->count_records('tool_camp_advisory'));
    }

    /**
     * Values of the setting.
     *
     * @return array
     */
    public static function convert_provider(): array {
        return [
            'As 0.5.2 stored it' => [
                '["default|CAMP-2026-0001|logstore_xapi","default|CAMP-2026-0002|logstore_xapi"]',
                ['CAMP-2026-0001|logstore_xapi', 'CAMP-2026-0002|logstore_xapi'],
            ],
            'Two repository names' => [
                '["default|CAMP-2026-0001|logstore_xapi","other|CAMP-2026-0001|logstore_xapi"]',
                ['CAMP-2026-0001|logstore_xapi'],
            ],
            'Two components' => [
                '["default|CAMP-2026-0001|logstore_xapi","default|CAMP-2026-0001|mod_lanternquiz"]',
                ['CAMP-2026-0001|logstore_xapi', 'CAMP-2026-0001|mod_lanternquiz'],
            ],
            'Separator in the id' => ['["default|A|B|logstore_xapi"]', ['A|B|logstore_xapi']],
            'Id as the check shapes it' => [
                json_encode(['default| ' . str_repeat('é', 120) . '|logstore_xapi']),
                [str_repeat('é', 100) . '|logstore_xapi'],
            ],
            'Malformed keys' => [
                '["CAMP-2026-0001|logstore_xapi","text","","default||logstore_xapi","default|CAMP-2026-0001|",'
                    . '7,null,["a","b","c"],"default|CAMP-2026-0003|logstore_xapi"]',
                ['CAMP-2026-0003|logstore_xapi'],
            ],
            'Component too long' => [json_encode(['default|CAMP-2026-0001|local_' . str_repeat('a', 100)]), []],
            'Not JSON' => ['default|CAMP-2026-0001|logstore_xapi', []],
            'Not a list' => ['"default|CAMP-2026-0001|logstore_xapi"', []],
            'Empty list' => ['[]', []],
            'Empty' => ['', []],
            'Not stored' => [null, []],
        ];
    }

    /**
     * The first check after the upgrade sends what 0.5.x did not send, and tidies the converted rows.
     */
    public function test_check_after_conversion(): void {
        global $DB;
        $this->resetAfterTest();
        fixture_registry::install();
        set_config('notifiedadvisories', json_encode([
            'example|EXAMPLE-2026-0001|tool_camp',
            'example|EXAMPLE-2026-0005|local_pebblecount',
            'example|EXAMPLE-2026-9999|tool_camp',
        ]), 'tool_camp');
        $this->assertSame(3, tool_camp_upgrade_convert_notified());
        $converted = $DB->get_records('tool_camp_advisory', null, '', 'advisoryid, id, timenotified');

        $sink = $this->redirectEmails();
        $result = advisory_check::run();

        $this->assertCount(1, $sink->get_messages());
        $this->assertSame(
            ['EXAMPLE-2026-0002', 'EXAMPLE-2026-0003'],
            array_column(array_column($result['pending'], 'advisory'), 'id')
        );
        $fields = 'advisoryid, id, record, repo, status, timefirstseen, timenotified';
        $rows = $DB->get_records('tool_camp_advisory', null, '', $fields);
        $this->assertCount(7, $rows);
        $this->assertArrayNotHasKey('EXAMPLE-2026-9999', $rows);

        $kept = $rows['EXAMPLE-2026-0001'];
        $this->assertSame($converted['EXAMPLE-2026-0001']->id, $kept->id);
        $this->assertSame($converted['EXAMPLE-2026-0001']->timenotified, $kept->timenotified);
        $this->assertSame(['example', 'affected'], [$kept->repo, $kept->status]);
        $this->assertEquals(0, $kept->timefirstseen);
        $this->assertNotNull($kept->record);

        $cleared = $rows['EXAMPLE-2026-0005'];
        $this->assertSame($converted['EXAMPLE-2026-0005']->id, $cleared->id);
        $this->assertSame('notaffected', $cleared->status);
        $this->assertEquals(0, $cleared->timenotified);
    }

    /**
     * Only a repository list that was never stored is stored as empty.
     */
    public function test_keep_repos(): void {
        $this->resetAfterTest();
        unset_config('repos', 'tool_camp');
        tool_camp_upgrade_keep_repos();
        $this->assertSame('', get_config('tool_camp', 'repos'));
        tool_camp_upgrade_keep_repos();
        $this->assertSame('', get_config('tool_camp', 'repos'));

        $list = "first|https://first.example\nsecond|https://second.example|token=abc";
        set_config('repos', $list, 'tool_camp');
        tool_camp_upgrade_keep_repos();
        $this->assertSame($list, get_config('tool_camp', 'repos'));
    }

    /**
     * A new site counts the days without a check from its installation.
     */
    public function test_install(): void {
        $this->resetAfterTest();
        unset_config('checkssince', 'tool_camp');
        $before = time();
        xmldb_tool_camp_install();
        $this->assertGreaterThanOrEqual($before, get_config('tool_camp', 'checkssince'));
    }

    /**
     * The upgrade from 0.5.2 creates the table as install.xml defines it, and converts what 0.5.2 stored.
     */
    public function test_upgrade(): void {
        global $DB;
        $this->resetAfterTest();
        $this->preventResetByRollback();
        $installxml = __DIR__ . '/../../db/install.xml';
        $dbman = $DB->get_manager();
        $table = new \xmldb_table('tool_camp_advisory');
        $columns = $DB->get_columns('tool_camp_advisory');
        $indexes = $DB->get_indexes('tool_camp_advisory');
        set_config('version', 2026122300, 'tool_camp');
        set_config('notifiedadvisories', '["default|CAMP-2026-0001|logstore_xapi"]', 'tool_camp');
        unset_config('repos', 'tool_camp');
        unset_config('checkssince', 'tool_camp');

        $dbman->drop_table($table);
        try {
            $before = time();
            $this->assertTrue(xmldb_tool_camp_upgrade(2026122300));

            $this->assertEquals($columns, $DB->get_columns('tool_camp_advisory'));
            $this->assertEquals($indexes, $DB->get_indexes('tool_camp_advisory'));
            $xmldbfile = new \xmldb_file($installxml);
            $this->assertTrue($xmldbfile->loadXMLStructure());
            $this->assertSame([], $dbman->check_database_schema($xmldbfile->getStructure(), ['extratables' => false]));
        } finally {
            if (!$dbman->table_exists($table)) {
                $dbman->install_one_table_from_xmldb_file($installxml, 'tool_camp_advisory');
            }
        }

        $this->assertSame(1, $DB->count_records('tool_camp_advisory', ['advisoryid' => 'CAMP-2026-0001']));
        $this->assertFalse(get_config('tool_camp', 'notifiedadvisories'));
        $this->assertSame('', get_config('tool_camp', 'repos'));
        $this->assertGreaterThanOrEqual($before, get_config('tool_camp', 'checkssince'));
        $this->assertEquals(2026122400, get_config('tool_camp', 'version'));
    }
}
