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

/**
 * Upgrade steps for the camp client.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Upgrade tool_camp.
 *
 * @param int $oldversion version being upgraded from
 * @return bool
 */
function xmldb_tool_camp_upgrade($oldversion): bool {
    global $DB;

    require_once(__DIR__ . '/upgradelib.php');
    $dbman = $DB->get_manager();

    if ($oldversion < 2026071500) {
        // The single repourl setting became the ordered multi-repository
        // list (RFC §6.3). Migrate the configured URL as the sole entry.
        $repourl = trim((string) get_config('tool_camp', 'repourl'));
        if ($repourl !== '' && trim((string) get_config('tool_camp', 'repos')) === '') {
            set_config('repos', 'default|' . $repourl, 'tool_camp');
        }
        unset_config('repourl', 'tool_camp');
        upgrade_plugin_savepoint(true, 2026071500, 'tool', 'camp');
    }

    if ($oldversion < 2026122400) {
        // The advisories of the configured repositories, and what this site knows about each.
        $table = new xmldb_table('tool_camp_advisory');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('advisoryid', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('component', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('repo', XMLDB_TYPE_CHAR, '100', null, XMLDB_NOTNULL, null, null);
        $table->add_field('reportedat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('record', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '20', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timefirstseen', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timenotified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('advisoryid-component', XMLDB_INDEX_UNIQUE, ['advisoryid', 'component']);
        $table->add_index('reportedat', XMLDB_INDEX_NOTUNIQUE, ['reportedat']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }

        // Advisories that 0.5.x sent a notice about are not sent again.
        tool_camp_upgrade_convert_notified();
        tool_camp_upgrade_keep_repos();
        // Days without a complete check are counted from here.
        set_config('checkssince', time(), 'tool_camp');
        upgrade_plugin_savepoint(true, 2026122400, 'tool', 'camp');
    }
    return true;
}
