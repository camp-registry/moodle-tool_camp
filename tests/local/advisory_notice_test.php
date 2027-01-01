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

#[\PHPUnit\Framework\Attributes\CoversClass(advisory_notice::class)]
/**
 * Tests for the messages administrators get.
 *
 * They go through the real message_send() and email_to_user(). They are read
 * back from the notifications table and from the MIME message of the email.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\advisory_notice
 */
final class advisory_notice_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        // The Moodle app's plugin adds a paragraph about the app to HTML emails.
        set_config('enablemobilewebservice', 0);
        // Days without a complete check count from what each test stores, not from the day the PHPUnit site was installed.
        unset_config('checkssince', 'tool_camp');
    }

    /**
     * Without stored preferences an administrator gets a web notification and an email, and nothing else.
     *
     * @dataProvider provider_provider
     * @param string $provider
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('provider_provider')]
    public function test_provider_defaults(string $provider): void {
        global $DB;
        $this->preventResetByRollback();
        $this->assertFalse($DB->record_exists('user_preferences', ['userid' => get_admin()->id]));

        $sink = $this->redirectEmails();
        if ($provider === 'advisory') {
            advisory_notice::send_advisories([$this->entry(1, 'local_pebblecount')]);
        } else {
            advisory_notice::send_stale($this->no_repository_state());
        }

        $notifications = $this->notifications();
        $this->assertCount(1, $notifications);
        $this->assertSame($provider, $notifications[0]->eventtype);
        $popups = $DB->get_fieldset_select('message_popup_notifications', 'notificationid', '1 = 1');
        $this->assertEquals([$notifications[0]->id], $popups);
        $this->assertCount(1, $sink->get_messages());

        $enabled = explode(',', get_config('message', 'message_provider_tool_camp_' . $provider . '_enabled'));
        $this->assertEqualsCanonicalizing(['email', 'popup'], $enabled);
        foreach ($enabled as $output) {
            $this->assertEmpty(get_config('message', $output . '_provider_tool_camp_' . $provider . '_locked'));
        }
    }

    /**
     * The message providers.
     *
     * @return array
     */
    public static function provider_provider(): array {
        return ['Advisories' => ['advisory'], 'No check completes' => ['checkstale']];
    }

    /**
     * One run is one notification and one email for each administrator, and both bodies are complete.
     */
    public function test_message_is_complete(): void {
        $this->preventResetByRollback();
        fixture_registry::install();
        $second = $this->add_administrator();

        $messages = $this->run_check();

        $notifications = $this->notifications();
        $this->assertCount(2, $notifications);
        $this->assertEqualsCanonicalizing([get_admin()->id, $second->id], array_column($notifications, 'useridto'));
        foreach ($notifications as $notification) {
            $this->assertSame('tool_camp', $notification->component);
            $this->assertSame('advisory', $notification->eventtype);
            $this->assertSame($this->page(), $notification->contexturl);
            $this->assertSame(get_string('advisoriestitle', 'tool_camp'), $notification->contexturlname);
            $this->assertEquals(\core_user::get_noreply_user()->id, $notification->useridfrom);
            $this->assertSame($notification->subject, $notification->smallmessage);
        }

        $this->assertCount(2, $messages);
        $this->assertEqualsCanonicalizing([get_admin()->email, $second->email], array_column($messages, 'to'));
        $this->assertStringContainsString('CAMP security advisories: tool_camp on ', $messages[0]->subject);
        $parts = $this->decode_parts($messages[0]);
        $this->assertSame(['text/plain', 'text/html'], array_keys($parts));
        $text = $this->unwrap($parts['text/plain']);
        $html = $this->unwrap($parts['text/html']);
        $read = $this->unwrap($this->parse($html)->textContent);
        $release = advisories::installed_plugins()['tool_camp']['release'];
        foreach ([$text, $read] as $content) {
            $this->assertStringStartsWith(get_string('noticesecurityintro', 'tool_camp'), $content);
            $this->assertStringEndsWith($this->outro(), $content);
            $this->assertSame(3, substr_count($content, 'tool_camp ' . $release . '. '));
            $this->assertSame(2, substr_count($content, ' Update to 99.0.0 or later. Details: '));
            $this->assertSame(1, substr_count($content, ' No fixed version is available. The advisory says what to do. Details: '));
        }

        $feed = array_slice(fixture_registry::advisories()['fernhollow/moodle-tool_camp'], 0, 3);
        foreach ($feed as $advisory) {
            foreach (['advisoryId', 'title', 'link'] as $field) {
                $this->assertStringContainsString($advisory[$field], $text);
                $this->assertStringContainsString($advisory[$field], $html);
            }
            $range = 'affected versions: ' . $advisory['affectedVersions'] . ')';
            $this->assertStringContainsString($range, $text);
            $this->assertStringContainsString(htmlspecialchars($range), $html);
        }
        $this->assertStringContainsString('<99.0.0', $text);
        $this->assertStringNotContainsString('<99', $html);
        $this->assertSame([...array_column($feed, 'link'), $this->page()], $this->links($html));
    }

    /**
     * An administrator who prefers plain text gets the complete text.
     */
    public function test_email_plain_text_only(): void {
        global $DB;
        $this->preventResetByRollback();
        fixture_registry::install();
        $DB->set_field('user', 'mailformat', 0, ['id' => get_admin()->id]);

        $messages = $this->run_check();

        $this->assertCount(1, $messages);
        $parts = $this->decode_parts($messages[0]);
        $this->assertSame(['text/plain'], array_keys($parts));
        $text = $this->unwrap($parts['text/plain']);
        $this->assertSame(2, substr_count($text, '<99.0.0'));
        $this->assertStringEndsWith($this->outro(), $text);
    }

    /**
     * An administrator who turned email off for the provider gets the notification only.
     */
    public function test_email_turned_off(): void {
        $this->preventResetByRollback();
        set_user_preference('message_provider_tool_camp_advisory_enabled', 'popup', get_admin());

        $sink = $this->redirectEmails();
        $this->assertSame([1], advisory_notice::send_advisories([$this->entry(1, 'local_pebblecount')]));

        $this->assertCount(1, $this->notifications());
        $this->assertCount(0, $sink->get_messages());
    }

    /**
     * Nothing in an advisory becomes markup, and all of it can be read in both parts.
     */
    public function test_hostile_advisory(): void {
        $this->preventResetByRollback();
        $registry = fixture_registry::install();
        $script = [
            'advisoryId' => 'EXAMPLE-<b>1</b>',
            'affectedVersions' => '<99.0.0 & <i>x</i>',
            'link' => 'javascript:alert("link")',
            'severity' => '<u>high</u>',
            'title' => '<script>alert("title")</script> &lt;img&gt; &#60;hr&#62;' . "\n\nSecond line {{body}}",
        ];
        $quote = [
            'advisoryId' => 'EXAMPLE-2',
            'affectedVersions' => '<99.0.0',
            'link' => 'https://registry.example/?a=1&b=2"onclick="alert(1)',
            'severity' => 'low',
            'title' => '</p><a href="https://evil.example">Click</a>',
        ];
        $registry->set_json(
            fixture_registry::URL . '/security-advisories.json',
            ['advisories' => ['fernhollow/moodle-tool_camp' => [$script, $quote]]]
        );

        $messages = $this->run_check();

        $this->assertCount(1, $messages);
        $parts = $this->decode_parts($messages[0]);

        $this->assertStringNotContainsString('<script', $parts['text/html']);

        // The only elements are the ones the plugin writes, and the only link is the https one.
        $document = $this->parse($parts['text/html']);
        $elements = [];
        foreach ($document->getElementsByTagName('body')->item(0)->getElementsByTagName('*') as $element) {
            $elements[$element->nodeName] = true;
            foreach ($element->attributes as $attribute) {
                $this->assertContains($element->nodeName . ' ' . $attribute->nodeName, ['a href', 'a rel']);
            }
        }
        $this->assertEqualsCanonicalizing(['p', 'a'], array_keys($elements));
        $this->assertSame([$quote['link'], $this->page()], $this->links($parts['text/html']));

        // A reader sees the values as they were published, in either part.
        $read = [
            'text' => $this->unwrap($parts['text/plain']),
            'html' => $this->unwrap($document->textContent),
        ];
        foreach ($read as $content) {
            foreach ([$script, $quote] as $advisory) {
                // A severity the feed does not define is shown as not stated.
                $advisory['severity'] = $advisory === $quote ? 'Low' : 'Not stated';
                foreach ($advisory as $value) {
                    $this->assertStringContainsString($this->unwrap($value), $content);
                }
            }
            $this->assertStringEndsWith($this->outro(), $content);
        }

        // A line break in a value does not start a new paragraph.
        $this->assertDoesNotMatchRegularExpression('/\n\s*\n\s*Second line/', $parts['text/plain']);

        // The web notification shows the same HTML.
        $notification = $this->notifications()[0];
        $this->assertStringNotContainsString('<script', $notification->fullmessagehtml);
        $this->assertSame([$quote['link'], $this->page()], $this->links($notification->fullmessagehtml));
    }

    /**
     * Each kind of entry has its own message, with the entries sorted by severity, component and id.
     */
    public function test_three_messages(): void {
        $this->preventResetByRollback();
        $entries = [
            $this->entry(11, 'qtype_stepstone', ['result' => advisories::UNCHECKED, 'release' => '']),
            $this->entry(12, 'mod_lanternquiz', [], ['kind' => 'withdrawal', 'fixedin' => 'v5.3-r2']),
            $this->entry(13, 'theme_birchbark', [], ['severity' => 'unknown']),
            $this->entry(15, 'local_pebblecount'),
            $this->entry(14, 'local_pebblecount', ['release' => '']),
            $this->entry(16, 'block_tidetable'),
            $this->entry(17, 'theme_birchbark', [], ['severity' => 'critical', 'fixedin' => '1.1.0']),
            $this->entry(18, 'block_tidetable', [], ['kind' => 'withdrawal']),
            $this->entry(19, 'block_tidetable', ['result' => advisories::UNCHECKED], ['kind' => 'withdrawal']),
            $this->entry(20, 'block_tidetable', ['result' => advisories::NOT_AFFECTED]),
        ];

        $sink = $this->redirectEmails();
        $this->assertSame([17, 16, 14, 15, 13, 18, 12, 19, 11], advisory_notice::send_advisories($entries));

        $site = get_site()->fullname;
        $this->assertSame([
            'CAMP security advisories: 3 plugins on ' . $site,
            'CAMP withdrawn releases: 2 plugins on ' . $site,
            'CAMP advisories that could not be checked: 2 plugins on ' . $site,
        ], array_column($this->notifications(), 'subject'));
        $messages = $sink->get_messages();
        $this->assertCount(3, $messages);

        $line = fn(int $id, string $start, string $middle, string $end): string => $start . '. Hand-made advisory (EXAMPLE-2026-01'
            . $id . ', ' . $middle . '). ' . $end . 'Details: https://registry.example/advisories/EXAMPLE-2026-01' . $id . '.html';
        $security = 'repository "example", affected versions: <1.1.0';
        $nofix = 'No fixed version is available. The advisory says what to do. ';
        $expected = [
            [
                get_string('noticesecurityintro', 'tool_camp'),
                $line(17, 'Critical: theme_birchbark 1.0.0', $security, 'Update to 1.1.0 or later. '),
                $line(16, 'High: block_tidetable 1.0.0', $security, $nofix),
                $line(14, 'High: local_pebblecount version 2026010100', $security, $nofix),
                $line(15, 'High: local_pebblecount 1.0.0', $security, $nofix),
                $line(13, 'Not stated: theme_birchbark 1.0.0', $security, $nofix),
                $this->outro(),
            ],
            [
                get_string('noticewithdrawalintro', 'tool_camp'),
                $line(
                    18,
                    'block_tidetable 1.0.0: withdrawn',
                    'repository "example"',
                    'No replacement has been published. The advisory says what to do. '
                ),
                $line(
                    12,
                    'mod_lanternquiz 1.0.0: withdrawn',
                    'repository "example"',
                    'It is replaced by v5.3-r2. Update to that release or a later one. '
                ),
                $this->outro(),
            ],
            [
                get_string('noticeuncheckedintro', 'tool_camp'),
                $line(19, 'block_tidetable 1.0.0', 'severity: High, ' . $security, ''),
                $line(11, 'qtype_stepstone version 2026010100', 'severity: High, ' . $security, ''),
                $this->outro(),
            ],
        ];
        foreach ($expected as $i => $paragraphs) {
            $parts = $this->decode_parts($messages[$i]);
            $text = array_map([$this, 'unwrap'], preg_split('/\n\s*\n/', $parts['text/plain']));
            $this->assertSame($paragraphs, $text);
            $html = [];
            foreach ($this->parse($parts['text/html'])->getElementsByTagName('p') as $element) {
                $html[] = $this->unwrap($element->textContent);
            }
            $this->assertSame($paragraphs, $html);
        }
    }

    /**
     * A line can be read when the advisory has no title, no link and no range.
     *
     * @dataProvider missing_values_provider
     * @param string $result
     * @param string $kind
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('missing_values_provider')]
    public function test_missing_values(string $result, string $kind, string $expected): void {
        $missing = ['kind' => $kind, 'title' => '', 'link' => '', 'range' => ''];

        advisory_notice::send_advisories([$this->entry(11, 'local_pebblecount', ['result' => $result], $missing)]);

        $notification = $this->notifications()[0];
        $this->assertSame(htmlspecialchars($expected), explode("\n\n", $notification->fullmessage)[1]);
        $this->assertStringContainsString('<p>' . htmlspecialchars($expected) . '</p>', $notification->fullmessagehtml);
        $this->assertSame([$this->page()], $this->links($notification->fullmessagehtml));
    }

    /**
     * The line for each kind of message.
     *
     * @return array
     */
    public static function missing_values_provider(): array {
        return [
            'Security' => [
                advisories::AFFECTED,
                'security',
                'High: local_pebblecount 1.0.0. The advisory has no title (EXAMPLE-2026-0111, repository "example", '
                    . 'affected versions: Not stated). No fixed version is available. The advisory says what to do.',
            ],
            'Withdrawal' => [
                advisories::AFFECTED,
                'withdrawal',
                'local_pebblecount 1.0.0: withdrawn. The advisory has no title (EXAMPLE-2026-0111, repository "example"). '
                    . 'No replacement has been published. The advisory says what to do.',
            ],
            'Unchecked' => [
                advisories::UNCHECKED,
                'security',
                'local_pebblecount 1.0.0. The advisory has no title (EXAMPLE-2026-0111, severity: High, repository "example", '
                    . 'affected versions: Not stated).',
            ],
        ];
    }

    /**
     * Without an entry that needs a notice nothing is sent.
     */
    public function test_nothing_to_send(): void {
        $entry = $this->entry(1, 'qtype_stepstone', ['result' => advisories::NOT_AFFECTED]);
        $this->assertSame([], advisory_notice::send_advisories([$entry]));
        $this->assertSame([], advisory_notice::send_advisories([]));
        $this->assertCount(0, $this->notifications());
    }

    /**
     * The site's name is as it was written in the subject, and escaped in HTML.
     */
    public function test_site_name(): void {
        global $DB, $SITE;
        $this->preventResetByRollback();
        $name = 'Q&A site "North"';
        $DB->set_field('course', 'fullname', $name, ['id' => SITEID]);
        $SITE->fullname = $name;

        $sink = $this->redirectEmails();
        advisory_notice::send_advisories([$this->entry(1, 'local_pebblecount')]);
        advisory_notice::send_stale($this->no_repository_state());

        $subjects = [
            'CAMP security advisories: local_pebblecount on ' . $name,
            'CAMP advisories are not being checked on ' . $name,
        ];
        $this->assertSame($subjects, array_column($this->notifications(), 'subject'));
        $this->assertSame($subjects, array_column($this->notifications(), 'smallmessage'));
        $this->assertSame($subjects, array_column($sink->get_messages(), 'subject'));
    }

    /**
     * One administrator whose message is accepted is enough, and none leaves the entries for the next run.
     */
    public function test_accepted_by_one_administrator(): void {
        global $CFG;
        $this->preventResetByRollback();
        $entries = [$this->entry(1, 'local_pebblecount')];
        $state = $this->no_repository_state();
        $admin = get_admin();
        $sink = $this->redirectEmails();

        // Moodle accepts no message from these providers for the guest user, who never has the capability.
        set_config('siteadmins', $CFG->siteguest);
        $none = [advisory_notice::send_advisories($entries), advisory_notice::send_stale($state)];
        $this->assertDebuggingCalledCount(2);
        $this->assertCount(0, $this->notifications());

        set_config('siteadmins', $CFG->siteguest . ',' . $admin->id);
        $one = [advisory_notice::send_advisories($entries), advisory_notice::send_stale($state)];
        $this->assertDebuggingCalledCount(2);

        $this->assertSame([[], false], $none);
        $this->assertSame([[1], true], $one);
        $this->assertCount(2, $sink->get_messages());
        $this->assertEquals([$admin->id, $admin->id], array_column($this->notifications(), 'useridto'));
    }

    /**
     * A notice that is under the administrator's bell counts as accepted although its email failed.
     *
     * Moodle reports failure for it. Not counting it would put it under the bell again at every check.
     */
    public function test_failed_email_with_web_notification(): void {
        global $DB;
        $this->preventResetByRollback();
        $DB->set_field('user', 'email', 'not an address', ['id' => get_admin()->id]);
        $entries = [$this->entry(1, 'local_pebblecount')];
        $sink = $this->redirectEmails();

        $accepted = [advisory_notice::send_advisories($entries), advisory_notice::send_stale($this->no_repository_state())];

        // Two for each message: the address is not valid, and the email output failed.
        $this->assertDebuggingCalledCount(4);
        $this->assertSame([[1], true], $accepted);
        $this->assertCount(0, $sink->get_messages());
        $this->assertCount(2, $this->notifications());
        $this->assertSame(2, $DB->count_records('message_popup_notifications'));
    }

    /**
     * With the web notification turned off and the email failing, nothing reached the administrator: not accepted.
     */
    public function test_failed_email_without_web_notification(): void {
        global $DB;
        $this->preventResetByRollback();
        $admin = get_admin();
        $DB->set_field('user', 'email', 'not an address', ['id' => $admin->id]);
        set_user_preference('message_provider_tool_camp_advisory_enabled', 'email', $admin);
        set_user_preference('message_provider_tool_camp_checkstale_enabled', 'email', $admin);
        $entries = [$this->entry(1, 'local_pebblecount')];
        $sink = $this->redirectEmails();

        $accepted = [advisory_notice::send_advisories($entries), advisory_notice::send_stale($this->no_repository_state())];

        $this->assertDebuggingCalledCount(4);
        $this->assertSame([[], false], $accepted);
        $this->assertCount(0, $sink->get_messages());
        $this->assertSame(0, $DB->count_records('message_popup_notifications'));
    }

    /**
     * The entries of a message that nobody accepted stay pending, and are sent by the next run.
     */
    public function test_sent_by_the_next_run(): void {
        fixture_registry::install();

        set_config('tool_camp_advisory_disable', 1, 'message');
        $this->run_check();
        $this->assertCount(0, $this->notifications());
        $this->assertSame([0, 0, 0], array_column(advisory_store::open(), 'notified'));

        unset_config('tool_camp_advisory_disable', 'message');
        $this->run_check();
        $this->assertCount(1, $this->notifications());
        $this->assertNotContains(0, array_column(advisory_store::open(), 'notified'));
        $this->run_check();
        $this->assertCount(1, $this->notifications());
    }

    /**
     * The notice that the site is not being checked names the repositories that failed, in both parts.
     */
    public function test_send_stale(): void {
        $this->preventResetByRollback();
        $completed = gmmktime(12, 0, 0, 3, 1, 2026);
        set_config('checkssince', $completed - WEEKSECS, 'tool_camp');
        set_config('lastcompletecheck', $completed, 'tool_camp');
        $down = ['ok' => false, 'advisories' => 0];
        $read = ['ok' => true, 'advisories' => 3];
        $state = ['time' => $completed + WEEKSECS, 'complete' => false, 'norepos' => false, 'repos' => [
            ['name' => 'first', 'url' => 'https://first.example', 'reason' => 'curl', 'detail' => '6: <b>No</b> &#60;host'] + $down,
            ['name' => 'second', 'url' => 'https://second.example', 'reason' => '', 'detail' => ''] + $read,
            ['name' => 'third', 'url' => 'https://third.example/?a=1&b=2', 'reason' => 'status', 'detail' => '404'] + $down,
        ]];

        $sink = $this->redirectEmails();
        $this->assertTrue(advisory_notice::send_stale($state));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('CAMP advisories are not being checked on ', $messages[0]->subject);
        $parts = $this->decode_parts($messages[0]);
        $expected = $this->unwrap(get_string('noticestaleintro', 'tool_camp', userdate($completed)))
            . ' Repository "first" (https://first.example): cURL error 6: <b>No</b> &#60;host.'
            . ' Repository "third" (https://third.example/?a=1&b=2): HTTP status 404. '
            . get_string('noticestaleoutro', 'tool_camp')
            . ' The state of the check is shown at ' . $this->page() . '.';
        $this->assertSame($expected, $this->unwrap($parts['text/plain']));
        $this->assertSame($expected, $this->unwrap($this->parse($parts['text/html'])->textContent));
        $this->assertStringNotContainsString('<b>', $parts['text/html']);
        $this->assertSame(5, substr_count($parts['text/html'], '<p>'));
        $this->assertSame([$this->page()], $this->links($parts['text/html']));

        $notifications = $this->notifications();
        $this->assertCount(1, $notifications);
        $this->assertSame('checkstale', $notifications[0]->eventtype);
        $this->assertSame($this->page(), $notifications[0]->contexturl);
    }

    /**
     * The notice says so when no repository is configured, and counts from the installation when no check completed.
     */
    public function test_send_stale_no_repository(): void {
        $this->preventResetByRollback();
        $since = gmmktime(12, 0, 0, 3, 1, 2026);
        set_config('checkssince', $since, 'tool_camp');

        $sink = $this->redirectEmails();
        $this->assertTrue(advisory_notice::send_stale($this->no_repository_state()));

        $expected = $this->unwrap(get_string('noticestaleintro', 'tool_camp', userdate($since)))
            . ' No repository is configured. ' . get_string('noticestaleoutro', 'tool_camp')
            . ' The state of the check is shown at ' . $this->page() . '.';
        $parts = $this->decode_parts($sink->get_messages()[0]);
        $this->assertSame($expected, $this->unwrap($parts['text/plain']));
        $this->assertSame($expected, $this->unwrap($this->parse($parts['text/html'])->textContent));
    }

    /**
     * The state of a run without a repository.
     *
     * @return array see {@see advisory_store::check_state}
     */
    protected function no_repository_state(): array {
        return ['time' => time(), 'complete' => false, 'norepos' => true, 'repos' => []];
    }

    /**
     * Make a new user a second site administrator.
     *
     * @return \stdClass
     */
    protected function add_administrator(): \stdClass {
        global $CFG;
        $user = $this->getDataGenerator()->create_user();
        set_config('siteadmins', $CFG->siteadmins . ',' . $user->id);
        return $user;
    }

    /**
     * The stored notifications, in the order they were made.
     *
     * @return array
     */
    protected function notifications(): array {
        global $DB;
        return array_values($DB->get_records('notifications', null, 'id ASC'));
    }

    /**
     * The address of the advisories page.
     *
     * @return string
     */
    protected function page(): string {
        return (new \moodle_url('/admin/tool/camp/advisories.php'))->out(false);
    }

    /**
     * The closing paragraph as a reader sees it.
     *
     * @return string
     */
    protected function outro(): string {
        return get_string('noticeoutro', 'tool_camp', (object) ['page' => $this->page()]);
    }

    /**
     * An entry about a hand-made advisory.
     *
     * @param int $id
     * @param string $component
     * @param array $change keys to change in the entry
     * @param array $advisory keys to change in its advisory
     * @return array
     */
    protected function entry(int $id, string $component, array $change = [], array $advisory = []): array {
        return array_merge([
            'id' => $id,
            'advisory' => array_merge(advisories::normalise('fernhollow/moodle-' . $component, [
                'advisoryId' => 'EXAMPLE-2026-01' . $id,
                'affectedVersions' => '<1.1.0',
                'link' => 'https://registry.example/advisories/EXAMPLE-2026-01' . $id . '.html',
                'severity' => 'high',
                'title' => 'Hand-made advisory',
            ]), $advisory),
            'component' => $component,
            'repo' => fixture_registry::NAME,
            'result' => advisories::AFFECTED,
            'installed' => true,
            'release' => '1.0.0',
            'version' => '2026010100',
            'firstseen' => 0,
            'notified' => 0,
        ], $change);
    }

    /**
     * Run the check and return the emails it sent.
     *
     * @return array messages from the email sink
     */
    protected function run_check(): array {
        $sink = $this->redirectEmails();
        advisory_check::run();
        $messages = $sink->get_messages();
        $sink->close();
        return $messages;
    }

    /**
     * The decoded parts of an email.
     *
     * @param \stdClass $message from the email sink
     * @return array content type => content
     */
    protected function decode_parts(\stdClass $message): array {
        if (!preg_match('/^Content-Type: multipart\/alternative;\s*boundary="?([^"\s]+)"?/mi', $message->header, $m)) {
            return $this->decode_part($message->header, $message->body);
        }
        $parts = [];
        // The first piece is the preamble, the last one what follows the closing boundary.
        foreach (array_slice(explode('--' . $m[1], $message->body), 1, -1) as $part) {
            [$header, $body] = preg_split('/\r?\n\r?\n/', ltrim($part), 2);
            $parts += $this->decode_part($header, $body);
        }
        return $parts;
    }

    /**
     * Decode one MIME part.
     *
     * @param string $header
     * @param string $body
     * @return array content type => content
     */
    protected function decode_part(string $header, string $body): array {
        $this->assertSame(1, preg_match('/^Content-Type: ([^;\s]+)/mi', $header, $type));
        $encoding = preg_match('/^Content-Transfer-Encoding: (\S+)/mi', $header, $m) ? strtolower($m[1]) : '7bit';
        $body = match ($encoding) {
            'quoted-printable' => quoted_printable_decode($body),
            'base64' => base64_decode($body),
            '7bit', '8bit' => $body,
        };
        return [$type[1] => trim(str_replace("\r\n", "\n", $body))];
    }

    /**
     * Undo word wrapping: every run of white space becomes one space.
     *
     * @param string $content
     * @return string
     */
    protected function unwrap(string $content): string {
        return trim(preg_replace('/\s+/', ' ', $content));
    }

    /**
     * Parse an HTML part.
     *
     * @param string $html
     * @return \DOMDocument
     */
    protected function parse(string $html): \DOMDocument {
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $document;
    }

    /**
     * The addresses an HTML part links to.
     *
     * @param string $html
     * @return array
     */
    protected function links(string $html): array {
        $links = [];
        foreach ($this->parse($html)->getElementsByTagName('a') as $link) {
            $links[] = $link->getAttribute('href');
        }
        return $links;
    }
}
