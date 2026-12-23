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
use tool_camp\tests\fixture_registry;

#[\PHPUnit\Framework\Attributes\CoversClass(check_advisories::class)]
/**
 * Tests for the scheduled advisory check and the email it sends.
 *
 * The emails go through the real email_to_user() and are read back from the
 * MIME message it produces.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\task\check_advisories
 */
final class check_advisories_test extends \advanced_testcase {
    /**
     * Both parts of the email are complete, and the subject counts plugins.
     */
    public function test_email_is_complete(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        $messages = $this->run_task();

        $this->assertCount(1, $messages);
        $parts = $this->decode_parts($messages[0]);
        $text = $this->unwrap($parts['text/plain']);
        $html = $this->unwrap($parts['text/html']);
        $release = advisories::installed_releases()['tool_camp'];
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

        $messages = $this->run_task();

        $this->assertCount(1, $messages);
        $parts = $this->decode_parts($messages[0]);
        $this->assertSame(['text/plain'], array_keys($parts));
        $text = $this->unwrap($parts['text/plain']);
        $this->assertSame(2, substr_count($text, '<99.0.0'));
        $this->assertStringEndsWith(get_string('advisoryemailoutro', 'tool_camp'), $text);
    }

    /**
     * Four advisories for two plugins are two plugins in the subject.
     */
    public function test_subject_counts_plugins(): void {
        $this->resetAfterTest();
        $matches = [];
        foreach (['local_pebblecount', 'mod_lanternquiz', 'local_pebblecount', 'local_pebblecount'] as $i => $component) {
            $matches[] = [
                'component' => $component,
                'release' => '1.0.0',
                'repo' => fixture_registry::NAME,
                'advisory' => [
                    'advisoryId' => 'EXAMPLE-2026-010' . $i,
                    'affectedVersions' => '<1.1.0',
                    'link' => 'https://registry.example/advisories/EXAMPLE-2026-010' . $i . '.html',
                    'severity' => 'high',
                    'title' => 'Hand-made advisory',
                ],
            ];
        }

        $sink = $this->redirectEmails();
        ob_start();
        $sent = (new \ReflectionMethod(check_advisories::class, 'notify_admins'))->invoke(new check_advisories(), $matches);
        ob_end_clean();

        $this->assertTrue($sent);
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('affect 2 installed plugin(s)', $messages[0]->subject);
        $text = $this->unwrap($this->decode_parts($messages[0])['text/plain']);
        foreach ($matches as $match) {
            $this->assertStringContainsString($match['advisory']['link'], $text);
        }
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

        $messages = $this->run_task();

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
                $advisory['severity'] = strtoupper($advisory['severity']);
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
     * Advisories are emailed once.
     */
    public function test_second_run_sends_nothing(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        $this->assertCount(1, $this->run_task());
        $this->assertCount(0, $this->run_task());
    }

    /**
     * When no email could be sent, the advisories are not remembered and the next run tries again.
     */
    public function test_failed_email_is_retried(): void {
        global $DB;
        $this->resetAfterTest();
        fixture_registry::install();
        $admin = get_admin();
        $DB->set_field('user', 'email', 'not an address', ['id' => $admin->id]);

        $this->assertCount(0, $this->run_task());
        $this->assertDebuggingCalled();
        $this->assertFalse(get_config('tool_camp', 'notifiedadvisories'));

        $DB->set_field('user', 'email', $admin->email, ['id' => $admin->id]);
        $this->assertCount(1, $this->run_task());
        $this->assertCount(3, json_decode(get_config('tool_camp', 'notifiedadvisories'), true));
    }

    /**
     * Run the task and return the emails it sent.
     *
     * @return array messages from the email sink
     */
    protected function run_task(): array {
        $sink = $this->redirectEmails();
        ob_start();
        try {
            (new check_advisories())->execute();
        } finally {
            ob_end_clean();
        }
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
