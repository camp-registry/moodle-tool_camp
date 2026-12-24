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
 * The notices administrators get from the advisory check, sent through Moodle's messaging.
 *
 * The feed is untrusted: no value from it is markup in the HTML body of a
 * message, and its link is only a link there when it is an http or https URL.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisory_notice {
    /** @var string[] severities, the highest first */
    protected const SEVERITIES = ['critical', 'high', 'medium', 'low', 'unknown'];

    /**
     * Send the notices about open entries.
     *
     * There are at most three messages: the security advisories, the withdrawn
     * releases, and the advisories that could not be checked.
     *
     * @param array $entries see {@see advisory_store}
     * @return array row ids of the entries whose message was accepted for at least one administrator
     */
    public static function send_advisories(array $entries): array {
        $messages = ['security' => [], 'withdrawal' => [], 'unchecked' => []];
        foreach (self::sort($entries) as $entry) {
            if ($entry['result'] === advisories::UNCHECKED) {
                $messages['unchecked'][] = $entry;
            } else if ($entry['result'] === advisories::AFFECTED) {
                $messages[$entry['advisory']['kind']][] = $entry;
            }
        }

        $accepted = [];
        foreach (array_filter($messages) as $type => $entries) {
            $components = array_unique(array_column($entries, 'component'));
            $subject = get_string('notice' . $type . 'subject', 'tool_camp', (object) [
                'plugins' => count($components) === 1
                    ? reset($components)
                    : get_string('noticeplugins', 'tool_camp', count($components)),
                'site' => self::site_name(),
            ]);

            $paragraphs = [self::paragraph('notice' . $type . 'intro')];
            foreach ($entries as $entry) {
                $paragraphs[] = self::entry_paragraph($type, $entry);
            }
            $page = self::page_address();
            $paragraphs[] = self::paragraph('noticeoutro', ['page' => $page], ['page' => self::link($page)]);

            if (self::send('advisory', $subject, $paragraphs)) {
                array_push($accepted, ...array_column($entries, 'id'));
            }
        }
        return $accepted;
    }

    /**
     * Send the notice that the site is not being checked, and why.
     *
     * @param array $state the last check, see {@see advisory_store::check_state}
     * @return bool true if it was accepted for at least one administrator
     */
    public static function send_stale(array $state): bool {
        $since = max(advisory_store::last_complete(), advisory_store::checks_since());
        $paragraphs = [self::paragraph('noticestaleintro', userdate($since))];
        if ($state['norepos']) {
            $paragraphs[] = self::paragraph('noticestalenorepos');
        }
        foreach ($state['repos'] as $repo) {
            if (!$repo['ok']) {
                $paragraphs[] = self::paragraph('noticestalerepo', [
                    'name' => $repo['name'],
                    'url' => $repo['url'],
                    'reason' => feed_exception::describe($repo['reason'], $repo['detail']),
                ]);
            }
        }
        $paragraphs[] = self::paragraph('noticestaleoutro');
        $page = self::page_address();
        $paragraphs[] = self::paragraph('noticestatepage', $page, ['a' => self::link($page)]);

        return self::send('checkstale', get_string('noticestalesubject', 'tool_camp', self::site_name()), $paragraphs);
    }

    /**
     * Send one message to every site administrator.
     *
     * @param string $provider name of the message provider
     * @param string $subject plain text
     * @param array $paragraphs from {@see paragraph}
     * @return bool true if it was accepted for at least one administrator, see {@see accepted}
     */
    protected static function send(string $provider, string $subject, array $paragraphs): bool {
        global $DB;

        // Moodle's email_to_user() reads the text body as HTML when it makes
        // the text part, so the text has to be escaped to come out as written.
        $text = self::escape(implode("\n\n", array_column($paragraphs, 'text')));
        $html = '<p>' . implode("</p>\n<p>", array_column($paragraphs, 'html')) . '</p>';

        $accepted = false;
        foreach (get_admins() as $admin) {
            $message = new \core\message\message();
            $message->component = 'tool_camp';
            $message->name = $provider;
            $message->notification = 1;
            $message->courseid = SITEID;
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $admin;
            $message->subject = $subject;
            $message->fullmessage = $text;
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = $html;
            $message->smallmessage = $subject;
            $message->contexturl = self::page_address();
            $message->contexturlname = get_string('advisoriestitle', 'tool_camp');
            $last = (int) $DB->get_field('notifications', 'MAX(id)', ['useridto' => $admin->id]);
            if (message_send($message) || self::is_web_notification((int) $admin->id, $provider, $last)) {
                $accepted = true;
            }
        }
        return $accepted;
    }

    /**
     * Whether a notification stored after a given one is among a user's web notifications.
     *
     * Moodle stores a notification, hands it to each output the user has on,
     * and reports failure when any of them failed. So a notification can be
     * under the user's bell although the email could not be sent. Such a notice
     * counts as accepted: if it did not, the next check would put it under the
     * bell again, and so would every check after it for as long as email fails.
     *
     * @param int $userid
     * @param string $provider name of the message provider
     * @param int $after id of the last notification the user had before
     * @return bool
     */
    protected static function is_web_notification(int $userid, string $provider, int $after): bool {
        global $DB;

        $sql = "SELECT n.id
                  FROM {notifications} n
                  JOIN {message_popup_notifications} p ON p.notificationid = n.id
                 WHERE n.useridto = :userid AND n.component = :component AND n.eventtype = :provider AND n.id > :after";
        return $DB->record_exists_sql($sql, [
            'userid' => $userid,
            'component' => 'tool_camp',
            'provider' => $provider,
            'after' => $after,
        ]);
    }

    /**
     * Sort entries by severity, the highest first, then by component and advisory id.
     *
     * @param array $entries
     * @return array
     */
    protected static function sort(array $entries): array {
        $key = fn(array $entry): array => [
            array_search($entry['advisory']['severity'], self::SEVERITIES, true),
            $entry['component'],
            $entry['advisory']['id'],
        ];
        usort($entries, fn(array $a, array $b): int => $key($a) <=> $key($b));
        return $entries;
    }

    /**
     * The paragraph about one entry.
     *
     * @param string $type security, withdrawal or unchecked
     * @param array $entry
     * @return array see {@see paragraph}
     */
    protected static function entry_paragraph(string $type, array $entry): array {
        $advisory = array_map([self::class, 'one_line'], array_filter($entry['advisory'], 'is_string'));
        $notstated = get_string('notstated', 'tool_camp');

        $installed = $entry['release'];
        if ($installed === '') {
            $installed = $entry['version'] !== '' ? get_string('versionnumber', 'tool_camp', $entry['version']) : $notstated;
        }
        $values = [
            'component' => $entry['component'],
            'installed' => $installed,
            'severity' => get_string('severity_' . $advisory['severity'], 'tool_camp'),
            'id' => $advisory['id'],
            'title' => $advisory['title'] !== '' ? $advisory['title'] : get_string('noticenotitle', 'tool_camp'),
            'range' => $advisory['range'] !== '' ? $advisory['range'] : $notstated,
            'repo' => $entry['repo'],
            'link' => $advisory['link'],
            'action' => self::action($type, $advisory['fixedin']),
        ];

        $html = [];
        if (preg_match('~^https?://[^ ]+$~i', $advisory['link'])) {
            // Without a referrer, so that the repository does not learn this site's address.
            $html['link'] = self::link($advisory['link'], ' rel="noreferrer"');
        }
        return self::paragraph('notice' . $type . 'line' . ($advisory['link'] === '' ? 'nolink' : ''), $values, $html);
    }

    /**
     * What to do about an advisory.
     *
     * @param string $type security, withdrawal or unchecked
     * @param string $fixedin the release with the fix, '' when there is none
     * @return string plain text, '' for an advisory that could not be checked
     */
    protected static function action(string $type, string $fixedin): string {
        return match ($type) {
            'security' => $fixedin !== ''
                ? get_string('noticeactionupdate', 'tool_camp', $fixedin)
                : get_string('noticeactionnofix', 'tool_camp'),
            'withdrawal' => $fixedin !== ''
                ? get_string('noticeactionreplaced', 'tool_camp', $fixedin)
                : get_string('noticeactionnoreplacement', 'tool_camp'),
            default => '',
        };
    }

    /**
     * A language string as a paragraph of both bodies.
     *
     * The values are put in after the string was escaped, so a value cannot
     * stand for another one or for a part of the string.
     *
     * @param string $identifier
     * @param string|array $values plain text: the string's $a, or its properties by name
     * @param array $html HTML to use for a value in the HTML body, by name; the name of a single $a is "a"
     * @return array 'text' (plain text, not escaped) and 'html'
     */
    protected static function paragraph(string $identifier, string|array $values = '', array $html = []): array {
        $tokens = [];
        $textvalues = [];
        $htmlvalues = [];
        foreach (is_array($values) ? $values : ['a' => $values] as $name => $value) {
            $token = '{' . $name . '}';
            $value = self::one_line($value);
            $tokens[$name] = $token;
            $textvalues[$token] = $value;
            $htmlvalues[$token] = $html[$name] ?? self::escape($value);
        }
        $string = get_string($identifier, 'tool_camp', is_array($values) ? (object) $tokens : $tokens['a']);
        return ['text' => strtr($string, $textvalues), 'html' => strtr(self::escape($string), $htmlvalues)];
    }

    /**
     * The site's name as plain text.
     *
     * @return string
     */
    protected static function site_name(): string {
        global $SITE;
        return format_string($SITE->fullname, true, ['context' => \context_system::instance(), 'escape' => false]);
    }

    /**
     * The address of the advisories page.
     *
     * @return string
     */
    protected static function page_address(): string {
        return (new \moodle_url('/admin/tool/camp/advisories.php'))->out(false);
    }

    /**
     * An address as a link to itself.
     *
     * @param string $url an http or https address
     * @param string $attributes further attributes, as HTML
     * @return string HTML
     */
    protected static function link(string $url, string $attributes = ''): string {
        return '<a href="' . self::escape($url) . '"' . $attributes . '>' . self::escape($url) . '</a>';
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
