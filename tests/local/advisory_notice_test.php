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
 * Tests for the emails administrators get.
 *
 * The emails go through the real email_to_user() and are read back from the
 * MIME message it produces.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\advisory_notice
 */
final class advisory_notice_test extends \advanced_testcase {
    /**
     * Both parts of the email are complete, and the subject counts plugins.
     */
    public function test_email_is_complete(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        $messages = $this->run_check();

        $this->assertCount(1, $messages);
        $parts = $this->decode_parts($messages[0]);
        $text = $this->unwrap($parts['text/plain']);
        $html = $this->unwrap($parts['text/html']);
        $release = advisories::installed_plugins()['tool_camp']['release'];
        $intro = get_string('advisoryemailintro', 'tool_camp');
        $outro = get_string('advisoryemailoutro', 'tool_camp');

        $this->assertStringStartsWith($intro, $text);
        $this->assertStringEndsWith($outro, $text);
        $this->assertStringStartsWith($intro, $this->unwrap(strip_tags($html)));
        $this->assertStringEndsWith($outro, $this->unwrap(strip_tags($html)));

        $feed = array_slice(fixture_registry::advisories()['fernhollow/moodle-tool_camp'], 0, 3);
        foreach ($feed as $advisory) {
            foreach (['advisoryId', 'title', 'link'] as $field) {
                $this->assertStringContainsString($advisory[$field], $text);
                $this->assertStringContainsString($advisory[$field], $html);
            }
            $this->assertStringContainsString('affects ' . $advisory['affectedVersions'] . ')', $text);
            $this->assertStringContainsString('affects ' . htmlspecialchars($advisory['affectedVersions']) . ')', $html);
        }
        $this->assertSame(3, substr_count($text, 'tool_camp ' . $release));
        $this->assertSame(3, substr_count($html, 'tool_camp ' . $release));
        $this->assertStringContainsString('<99.0.0', $text);
        $this->assertStringNotContainsString('<99', $html);
        $this->assertSame(array_column($feed, 'link'), $this->links($html));

        $this->assertStringContainsString('affect 1 installed plugin(s)', $messages[0]->subject);
    }

    /**
     * An administrator who prefers plain text gets the complete text.
     */
    public function test_email_plain_text_only(): void {
        global $DB;
        $this->resetAfterTest();
        fixture_registry::install();
        $DB->set_field('user', 'mailformat', 0, ['id' => get_admin()->id]);

        $messages = $this->run_check();

        $this->assertCount(1, $messages);
        $parts = $this->decode_parts($messages[0]);
        $this->assertSame(['text/plain'], array_keys($parts));
        $text = $this->unwrap($parts['text/plain']);
        $this->assertSame(2, substr_count($text, '<99.0.0'));
        $this->assertStringEndsWith(get_string('advisoryemailoutro', 'tool_camp'), $text);
    }

    /**
     * Nothing in an advisory becomes markup, and all of it can be read in both parts.
     */
    public function test_hostile_advisory(): void {
        $this->resetAfterTest();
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
                $this->assertSame('a href', $element->nodeName . ' ' . $attribute->nodeName);
            }
        }
        $this->assertEqualsCanonicalizing(['p', 'a'], array_keys($elements));
        $this->assertSame([$quote['link']], $this->links($parts['text/html']));

        // A reader sees the values as they were published, in either part.
        $read = [
            'text' => $this->unwrap($parts['text/plain']),
            'html' => $this->unwrap($document->textContent),
        ];
        foreach ($read as $content) {
            foreach ([$script, $quote] as $advisory) {
                // A severity the feed does not define is shown as unknown.
                $advisory['severity'] = $advisory === $quote ? 'LOW' : 'UNKNOWN';
                foreach ($advisory as $value) {
                    $this->assertStringContainsString($this->unwrap($value), $content);
                }
            }
            $this->assertStringEndsWith(get_string('advisoryemailoutro', 'tool_camp'), $content);
        }

        // A line break in a value does not start a new paragraph.
        $this->assertDoesNotMatchRegularExpression('/\n\s*\n\s*Second line/', $parts['text/plain']);
    }

    /**
     * Four advisories for two plugins are one email about two plugins, and the entries it names are returned.
     */
    public function test_send_advisories(): void {
        $this->resetAfterTest();
        $entries = [
            $this->entry(11, 'local_pebblecount'),
            $this->entry(12, 'mod_lanternquiz'),
            $this->entry(13, 'local_pebblecount', ['release' => '', 'version' => '2026010100']),
            $this->entry(14, 'local_pebblecount'),
            $this->entry(15, 'qtype_stepstone', ['result' => advisories::UNCHECKED]),
        ];

        $sink = $this->redirectEmails();
        $this->assertSame([11, 12, 13, 14], advisory_notice::send_advisories($entries));

        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('affect 2 installed plugin(s)', $messages[0]->subject);
        $text = $this->unwrap($this->decode_parts($messages[0])['text/plain']);
        foreach (array_slice($entries, 0, 4) as $entry) {
            $this->assertStringContainsString($entry['advisory']['link'], $text);
        }
        // Without a release, the version number stands in for it.
        $this->assertStringContainsString('local_pebblecount 2026010100,', $text);
        $this->assertStringNotContainsString('qtype_stepstone', $text);
    }

    /**
     * Entries that could not be checked send nothing.
     */
    public function test_send_advisories_unchecked_only(): void {
        $this->resetAfterTest();
        $sink = $this->redirectEmails();
        $entry = $this->entry(1, 'qtype_stepstone', ['result' => advisories::UNCHECKED]);
        $this->assertSame([], advisory_notice::send_advisories([$entry]));
        $this->assertSame([], advisory_notice::send_advisories([]));
        $this->assertCount(0, $sink->get_messages());
    }

    /**
     * One administrator who gets the email is enough, and none is a failure.
     */
    public function test_accepted_by_one_administrator(): void {
        global $CFG, $DB;
        $this->resetAfterTest();
        $second = $this->getDataGenerator()->create_user();
        $DB->set_field('user', 'email', 'not an address', ['id' => get_admin()->id]);
        $entries = [$this->entry(1, 'local_pebblecount')];
        $state = ['time' => time(), 'complete' => false, 'norepos' => true, 'repos' => []];
        $sink = $this->redirectEmails();

        ob_start();
        $none = [advisory_notice::send_advisories($entries), advisory_notice::send_stale($state)];
        set_config('siteadmins', $CFG->siteadmins . ',' . $second->id);
        $one = [advisory_notice::send_advisories($entries), advisory_notice::send_stale($state)];
        ob_end_clean();

        $this->assertSame([[], false], $none);
        $this->assertSame([[1], true], $one);
        $this->assertCount(2, $sink->get_messages());
        $this->assertDebuggingCalledCount(4);
    }

    /**
     * The notice that the site is not being checked names the repositories that failed, in both parts.
     */
    public function test_send_stale(): void {
        $this->resetAfterTest();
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
        $expected = get_string('noticestaleintro', 'tool_camp', userdate($completed))
            . ' Repository "first" (https://first.example): cURL error 6: <b>No</b> &#60;host.'
            . ' Repository "third" (https://third.example/?a=1&b=2): HTTP status 404. '
            . get_string('noticestaleoutro', 'tool_camp');
        $this->assertSame($expected, $this->unwrap($parts['text/plain']));
        $this->assertSame($expected, $this->unwrap($this->parse($parts['text/html'])->textContent));
        $this->assertStringNotContainsString('<b>', $parts['text/html']);
        $this->assertSame(4, substr_count($parts['text/html'], '<p>'));
    }

    /**
     * The notice says so when no repository is configured, and counts from the installation when no check completed.
     */
    public function test_send_stale_no_repository(): void {
        $this->resetAfterTest();
        $since = gmmktime(12, 0, 0, 3, 1, 2026);
        set_config('checkssince', $since, 'tool_camp');

        $sink = $this->redirectEmails();
        $state = ['time' => time(), 'complete' => false, 'norepos' => true, 'repos' => []];
        $this->assertTrue(advisory_notice::send_stale($state));

        $text = $this->unwrap($this->decode_parts($sink->get_messages()[0])['text/plain']);
        $this->assertStringStartsWith($this->unwrap(get_string('noticestaleintro', 'tool_camp', userdate($since))), $text);
        $this->assertStringContainsString(get_string('noticestalenorepos', 'tool_camp'), $text);
    }

    /**
     * An entry about a hand-made advisory.
     *
     * @param int $id
     * @param string $component
     * @param array $change keys to change in the entry
     * @return array
     */
    protected function entry(int $id, string $component, array $change = []): array {
        return array_merge([
            'id' => $id,
            'advisory' => advisories::normalise('fernhollow/moodle-' . $component, [
                'advisoryId' => 'EXAMPLE-2026-01' . $id,
                'affectedVersions' => '<1.1.0',
                'link' => 'https://registry.example/advisories/EXAMPLE-2026-01' . $id . '.html',
                'severity' => 'high',
                'title' => 'Hand-made advisory',
            ]),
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
