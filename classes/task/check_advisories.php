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

use tool_camp\local\advisories;

/**
 * Scheduled advisory check (RFC §5.3): warn administrators when a
 * published security advisory affects a plugin installed on this site.
 *
 * Pull-based and privacy-preserving: the task downloads the complete
 * advisory feed and matches it locally; the repository never learns which
 * plugins this site runs (RFC §4.6). Each advisory/plugin pair is emailed
 * to the site administrators once; already-notified pairs are remembered
 * in plugin config and re-announced only if the advisory is republished
 * against a newly affected installed version.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class check_advisories extends \core\task\scheduled_task {
    /**
     * Task name shown in the scheduled task list.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('taskcheckadvisories', 'tool_camp');
    }

    /**
     * Fetch the feed, match locally, notify administrators of new matches.
     */
    public function execute(): void {
        if (!\tool_camp\local\repository::get_repos()) {
            mtrace('tool_camp: no repositories configured, skipping advisory check.');
            return;
        }

        $matches = advisories::affecting_installed();
        if (!$matches) {
            mtrace('tool_camp: no advisories affect installed plugins.');
            return;
        }

        $notified = json_decode((string) get_config('tool_camp', 'notifiedadvisories'), true);
        $notified = is_array($notified) ? $notified : [];

        $new = [];
        foreach ($matches as $match) {
            $key = $match['repo'] . '|' . ($match['advisory']['advisoryId'] ?? '') . '|' . $match['component'];
            if (!in_array($key, $notified, true)) {
                $new[] = $match;
                $notified[] = $key;
            }
        }
        mtrace('tool_camp: ' . count($matches) . ' advisory match(es), ' . count($new) . ' new.');
        if (!$new) {
            return;
        }

        if ($this->notify_admins($new)) {
            set_config('notifiedadvisories', json_encode($notified), 'tool_camp');
        } else {
            // Nothing reached an administrator; leave the matches unmarked
            // so the next run tries again rather than going silent.
            mtrace('tool_camp: not marking advisories as notified; will retry next run.');
        }
    }

    /**
     * Email every site administrator about newly matched advisories.
     *
     * @param array $matches from {@see advisories::affecting_installed}
     * @return bool true if at least one email was sent
     */
    protected function notify_admins(array $matches): bool {
        $message = $this->build_message($matches);
        // Moodle's email_to_user() reads the text body as HTML when it makes
        // the text part, so the text has to be escaped to come out as written.
        $text = $this->escape($message['text']);

        $sent = 0;
        $failed = 0;
        foreach (get_admins() as $admin) {
            if (email_to_user($admin, \core_user::get_noreply_user(), $message['subject'], $text, $message['html'])) {
                $sent++;
            } else {
                $failed++;
            }
        }
        mtrace("tool_camp: notified $sent administrator(s)"
            . ($failed ? ", $failed email(s) failed to send" : '') . '.');
        return $sent > 0;
    }

    /**
     * Build the email about newly matched advisories.
     *
     * The feed is untrusted: no value from it is markup in the HTML body, and
     * its link is only a link there when it is an http or https URL.
     *
     * @param array $matches from {@see advisories::affecting_installed}
     * @return array of 'subject', 'text' (plain, not escaped) and 'html'
     */
    protected function build_message(array $matches): array {
        global $SITE;

        $intro = get_string('advisoryemailintro', 'tool_camp');
        $outro = get_string('advisoryemailoutro', 'tool_camp');

        $text = [$intro];
        $html = [$this->escape($intro)];
        foreach ($matches as $match) {
            $advisory = $match['advisory'];
            $values = [
                'component' => $match['component'],
                'release' => $match['release'],
                'severity' => strtoupper((string) ($advisory['severity'] ?? '')),
                'id' => (string) ($advisory['advisoryId'] ?? ''),
                'title' => (string) ($advisory['title'] ?? ''),
                'affected' => (string) ($advisory['affectedVersions'] ?? ''),
                'link' => (string) ($advisory['link'] ?? ''),
                'repo' => $match['repo'],
            ];
            // One line per value, so that a value cannot pass for another paragraph of the text.
            $values = array_map(fn(string $value): string => trim(preg_replace('/[ \t\r\n\f\v]+/', ' ', $value)), $values);
            $text[] = get_string('advisoryemailline', 'tool_camp', (object) $values);

            $escaped = array_map([$this, 'escape'], $values);
            if (preg_match('~^https?://[^ ]+$~i', $values['link'])) {
                $escaped['link'] = '<a href="' . $escaped['link'] . '">' . $escaped['link'] . '</a>';
            }
            $html[] = get_string('advisoryemailline', 'tool_camp', (object) $escaped);
        }
        $text[] = $outro;
        $html[] = $this->escape($outro);

        return [
            'subject' => get_string('advisoryemailsubject', 'tool_camp', (object) [
                'count' => count(array_unique(array_column($matches, 'component'))),
                'site' => format_string($SITE->fullname),
            ]),
            'text' => implode("\n\n", $text),
            'html' => '<p>' . implode("</p>\n<p>", $html) . '</p>',
        ];
    }

    /**
     * Escape plain text for HTML.
     *
     * Not s(), which leaves numeric character references as they are: "&#60;"
     * in a title would then be shown as "<".
     *
     * @param string $value
     * @return string
     */
    protected function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
    }
}
