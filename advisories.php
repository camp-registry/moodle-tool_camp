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
 * The advisories stored on this site, and the state of the check.
 *
 * Opening the page fetches nothing. The button on it runs the check.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// The button's request prints nothing itself: it runs the check and redirects. A debugging note made
// during the run, for a feed that could not be fetched for example, would be printed in front of the
// redirect, or end the run where Moodle shows debugging notes as errors. For that request the notes
// go to the error log. Opening the page shows them as any other page does.
define('NO_DEBUG_DISPLAY', ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST');

require(__DIR__ . '/../../../config.php');
require_once($CFG->libdir . '/adminlib.php');

admin_externalpage_setup('toolcampadvisories');

$url = new moodle_url('/admin/tool/camp/advisories.php');

if (data_submitted() && optional_param('runcheck', false, PARAM_BOOL)) {
    require_sesskey();
    core_php_time_limit::raise();
    try {
        [$message, $type] = \tool_camp\output\advisories_page::run_message(\tool_camp\local\advisory_check::run());
    } catch (moodle_exception $e) {
        if ($e->errorcode !== 'checkrunning') {
            throw $e;
        }
        [$message, $type] = [$e->getMessage(), \core\output\notification::NOTIFY_WARNING];
    }
    redirect($url, $message, null, $type);
}

$page = new \tool_camp\output\advisories_page();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('advisoriestitle', 'tool_camp'));

foreach ($page->warnings() as $warning) {
    echo $OUTPUT->notification($warning, 'warning');
}

echo $OUTPUT->heading(get_string('advisoriesopen', 'tool_camp'), 3);
echo html_writer::tag('p', get_string('advisoriesopen_desc', 'tool_camp'));
$table = $page->open_table();
echo $table ? html_writer::table($table) : html_writer::tag('p', $page->nothing_open_message());

echo $OUTPUT->heading(get_string('advisoriesrecent', 'tool_camp'), 3);
echo html_writer::tag('p', get_string('advisoriesrecent_desc', 'tool_camp'));
$table = $page->recent_table();
echo $table ? html_writer::table($table) : html_writer::tag('p', get_string('advisoriesrecentnone', 'tool_camp'));
if ($page->recent_shown_message() !== '') {
    echo html_writer::tag('p', $page->recent_shown_message());
}

echo $OUTPUT->heading(get_string('advisoriesstate', 'tool_camp'), 3);
foreach ($page->state_lines() as $line) {
    echo html_writer::tag('p', $line);
}
$table = $page->repositories_table();
if ($table) {
    echo html_writer::table($table);
}
echo $OUTPUT->single_button(new moodle_url($url, ['runcheck' => 1]), get_string('checknow', 'tool_camp'), 'post');

echo $OUTPUT->footer();
