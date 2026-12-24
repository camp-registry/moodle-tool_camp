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

/**
 * The notices administrators get from the advisory check, as emails.
 *
 * The feed is untrusted: no value from it is markup in the HTML part of an
 * email, and its link is only a link there when it is an http or https URL.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisory_notice {
    /**
     * Send one email about the entries that affect an installed plugin.
     *
     * The entries that could not be checked are not sent.
     *
     * @param array $entries see {@see advisory_store}
     * @return array row ids of the entries that were sent, none when no administrator could be emailed
     */
    public static function send_advisories(array $entries): array {
        global $SITE;

        $entries = array_filter($entries, fn(array $entry): bool => $entry['result'] === advisories::AFFECTED);
        if (!$entries) {
            return [];
        }

        $intro = get_string('advisoryemailintro', 'tool_camp');
        $outro = get_string('advisoryemailoutro', 'tool_camp');

        $text = [$intro];
        $html = [self::escape($intro)];
        foreach ($entries as $entry) {
            $values = array_map([self::class, 'one_line'], [
                'component' => $entry['component'],
                'release' => $entry['release'] !== '' ? $entry['release'] : $entry['version'],
                'severity' => strtoupper($entry['advisory']['severity']),
                'id' => $entry['advisory']['id'],
                'title' => $entry['advisory']['title'],
                'affected' => $entry['advisory']['range'],
                'link' => $entry['advisory']['link'],
                'repo' => $entry['repo'],
            ]);
            $text[] = get_string('advisoryemailline', 'tool_camp', (object) $values);

            $escaped = array_map([self::class, 'escape'], $values);
            if (preg_match('~^https?://[^ ]+$~i', $values['link'])) {
                $escaped['link'] = '<a href="' . $escaped['link'] . '">' . $escaped['link'] . '</a>';
            }
            $html[] = get_string('advisoryemailline', 'tool_camp', (object) $escaped);
        }
        $text[] = $outro;
        $html[] = self::escape($outro);

        $subject = get_string('advisoryemailsubject', 'tool_camp', (object) [
            'count' => count(array_unique(array_column($entries, 'component'))),
            'site' => format_string($SITE->fullname),
        ]);
        return self::email_admins($subject, $text, $html) ? array_column($entries, 'id') : [];
    }

    /**
     * Send one email that says that the site is not being checked, and why.
     *
     * @param array $state the last check, see {@see advisory_store::check_state}
     * @return bool true if at least one administrator was emailed
     */
    public static function send_stale(array $state): bool {
        global $SITE;

        $since = max(advisory_store::last_complete(), advisory_store::checks_since());
        $text = [get_string('noticestaleintro', 'tool_camp', userdate($since))];
        if ($state['norepos']) {
            $text[] = get_string('noticestalenorepos', 'tool_camp');
        }
        foreach ($state['repos'] as $repo) {
            if (!$repo['ok']) {
                $text[] = self::one_line(get_string('noticestalerepo', 'tool_camp', (object) [
                    'name' => $repo['name'],
                    'url' => $repo['url'],
                    'reason' => feed_exception::describe($repo['reason'], $repo['detail']),
                ]));
            }
        }
        $text[] = get_string('noticestaleoutro', 'tool_camp');

        $subject = get_string('noticestalesubject', 'tool_camp', format_string($SITE->fullname));
        return self::email_admins($subject, $text, array_map([self::class, 'escape'], $text));
    }

    /**
     * Email every site administrator.
     *
     * @param string $subject
     * @param array $text paragraphs of the text part, plain text and not escaped
     * @param array $html paragraphs of the HTML part
     * @return bool true if at least one email was sent
     */
    protected static function email_admins(string $subject, array $text, array $html): bool {
        // Moodle's email_to_user() reads the text body as HTML when it makes
        // the text part, so the text has to be escaped to come out as written.
        $text = self::escape(implode("\n\n", $text));
        $html = '<p>' . implode("</p>\n<p>", $html) . '</p>';

        $sent = false;
        foreach (get_admins() as $admin) {
            $sent = email_to_user($admin, \core_user::get_noreply_user(), $subject, $text, $html) || $sent;
        }
        return $sent;
    }

    /**
     * A value on one line, so that it cannot pass for another paragraph of the text.
     *
     * @param string $value
     * @return string
     */
    protected static function one_line(string $value): string {
        return trim(preg_replace('/[ \t\r\n\f\v]+/', ' ', $value));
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
    protected static function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401);
    }
}
