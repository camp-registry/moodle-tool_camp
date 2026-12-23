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

#[\PHPUnit\Framework\Attributes\CoversClass(http::class)]
/**
 * Tests for the HTTP class, and for the fixture registry that stands in for the network.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\http
 */
final class http_test extends \advanced_testcase {
    /**
     * A successful request returns the body and carries the options every request has.
     */
    public function test_get(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://registry.example/hello', 'Hello');

        $this->assertSame('Hello', \core\di::get(http::class)->get('https://registry.example/hello'));

        $requests = $registry->get_requests();
        $this->assertCount(1, $requests);
        $this->assertSame('https://registry.example/hello', $requests[0]['url']);
        $this->assertNotSame('', $requests[0]['useragent']);
        $this->assertContains('User-Agent: ' . $requests[0]['useragent'], $requests[0]['headers']);
        $this->assertSame(true, $requests[0]['options']['CURLOPT_SSL_VERIFYPEER']);
        $this->assertSame(20, $requests[0]['options']['CURLOPT_CONNECTTIMEOUT']);
        $this->assertSame(300, $requests[0]['options']['CURLOPT_TIMEOUT']);
        $this->assertSame(1, $requests[0]['options']['CURLOPT_FOLLOWLOCATION']);
        $this->assertSame(5, $requests[0]['options']['CURLOPT_MAXREDIRS']);
    }

    /**
     * Header lines given by the caller are sent.
     */
    public function test_headers(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://registry.example/hello', 'Hello');

        \core\di::get(http::class)->get('https://registry.example/hello', ['Authorization: Bearer abc']);

        $this->assertContains('Authorization: Bearer abc', $registry->get_requests()[0]['headers']);
    }

    /**
     * Any status but 200 is a failure.
     */
    public function test_get_error_status(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://registry.example/hello', 'Not here', 404);

        $this->assertFalse(\core\di::get(http::class)->get('https://registry.example/hello'));
        $this->assertDebuggingCalled('cURL request for "https://registry.example/hello" failed, '
            . "HTTP response code: HTTP/1.1 404 Fixture\r\n");
    }

    /**
     * A cURL error is a failure.
     */
    public function test_get_curl_error(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_curl_error('https://registry.example/hello', 28, 'Timed out');

        $this->assertFalse(\core\di::get(http::class)->get('https://registry.example/hello'));
        $this->assertDebuggingCalled('cURL request for "https://registry.example/hello" failed with: Timed out (28)');
    }

    /**
     * Only http and https addresses are requested.
     */
    public function test_other_schemes_are_refused(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $tofile = make_request_directory() . '/file';

        $this->assertFalse(\core\di::get(http::class)->get('file:///etc/hostname'));
        $this->assertFalse(\core\di::get(http::class)->download('ftp://registry.example/file', $tofile));
        $this->assertFileDoesNotExist($tofile);
        $this->assertSame([], $registry->get_requests());
    }

    /**
     * A download writes the body to the file.
     */
    public function test_download(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://registry.example/file', 'Contents');
        $tofile = make_request_directory() . '/file';

        $this->assertTrue(\core\di::get(http::class)->download('https://registry.example/file', $tofile));
        $this->assertStringEqualsFile($tofile, 'Contents');
    }

    /**
     * A download that gets an error status is a failure.
     */
    public function test_download_error_status(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://registry.example/file', 'Broken', 500);
        $tofile = make_request_directory() . '/file';

        $this->assertFalse(\core\di::get(http::class)->download('https://registry.example/file', $tofile));
        $this->assertDebuggingCalled();
    }

    /**
     * The real class asks the site's cURL security settings before it connects.
     */
    public function test_blocked_host(): void {
        $this->resetAfterTest();
        set_config('curlsecurityblockedhosts', '127.0.0.1');

        $this->assertSame(http::class, get_class(\core\di::get(http::class)));
        $this->assertFalse(\core\di::get(http::class)->get('https://127.0.0.1/packages.json'));
        $this->assertDebuggingCalledCount(2, [
            'Blocked https://127.0.0.1/packages.json: The URL is blocked. [user 0]',
            'cURL request for "https://127.0.0.1/packages.json" failed, HTTP response code: Unknown cURL error',
        ]);
    }

    /**
     * A request the fixture has no response for fails the test, also where the plugin tolerates a failing repository.
     */
    public function test_fixture_refuses_unknown_url(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        set_config('repos', 'other|https://other.example', 'tool_camp');

        $this->expectException(\PHPUnit\Framework\AssertionFailedError::class);
        $this->expectExceptionMessage('The fixture registry has no response for https://other.example/packages.json');
        repository::get_installable();
    }
}
