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
     * All three kinds of request name the plugin and its release, and nothing about the site.
     */
    public function test_user_agent_does_not_identify_the_site(): void {
        global $CFG;
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $repo = repository::get_repos()[fixture_registry::NAME];

        repository::get_packages($repo);
        advisories::fetch($repo);
        installer::download_verified(repository::get_package(fixture_registry::ZIP_PACKAGE));

        // Read as text, so that the expected value does not come from the code under test.
        $versionfile = file_get_contents(__DIR__ . '/../../version.php');
        $this->assertSame(1, preg_match('/^\$plugin->release\s*=\s*\'([^\']+)\';/m', $versionfile, $matches));
        $expected = 'tool_camp/' . $matches[1];

        $requests = $registry->get_requests();
        $this->assertEqualsCanonicalizing([
            fixture_registry::URL . '/packages.json',
            fixture_registry::URL . '/security-advisories.json',
            fixture_registry::ZIP_URL,
        ], array_values(array_unique(array_column($requests, 'url'))));
        foreach ($requests as $request) {
            $this->assertSame($expected, $request['useragent'], $request['url']);
            $this->assertContains('User-Agent: ' . $expected, $request['headers'], $request['url']);
            foreach (array_merge([$request['useragent']], $request['headers']) as $sent) {
                $this->assertStringNotContainsStringIgnoringCase($CFG->wwwroot, $sent, $request['url']);
                $this->assertStringNotContainsStringIgnoringCase(
                    parse_url($CFG->wwwroot, PHP_URL_HOST),
                    $sent,
                    $request['url']
                );
                $this->assertStringNotContainsStringIgnoringCase('MoodleBot', $sent, $request['url']);
            }
        }
    }

    /**
     * The release comes from the version file, and is left out when it cannot be read.
     *
     * @dataProvider user_agent_provider
     * @param string|null $contents contents of the version file, null for no file
     * @param string $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('user_agent_provider')]
    public function test_user_agent_from_version_file(?string $contents, string $expected): void {
        $versionfile = make_request_directory() . '/version.php';
        if ($contents !== null) {
            file_put_contents($versionfile, $contents);
        }

        $method = new \ReflectionMethod(http::class, 'user_agent');
        $this->assertSame($expected, $method->invoke(new http(), $versionfile));
    }

    /**
     * Version files and the user agent each one gives.
     *
     * @return array
     */
    public static function user_agent_provider(): array {
        return [
            'release' => ['<?php $plugin->release = \'1.2.3\';', 'tool_camp/1.2.3'],
            'no release' => ['<?php $plugin->version = 2026010100;', 'tool_camp'],
            'empty release' => ['<?php $plugin->release = \'\';', 'tool_camp'],
            'no file' => [null, 'tool_camp'],
        ];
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
        $this->assertSame(['code' => 'status', 'detail' => '404'], \core\di::get(http::class)->last_error());
    }

    /**
     * The debugging note about a failed request leaves out a user name and password in the address.
     */
    public function test_get_error_note_without_credentials(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://user:pass@registry.example/hello', 'Not here', 404);

        $this->assertFalse(\core\di::get(http::class)->get('https://user:pass@registry.example/hello'));
        $this->assertDebuggingCalled('cURL request for "https://registry.example/hello" failed, '
            . "HTTP response code: HTTP/1.1 404 Fixture\r\n");
        $this->assertSame('https://registry.example/a?b=c@d', http::without_credentials('https://registry.example/a?b=c@d'));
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
        $this->assertSame(['code' => 'curl', 'detail' => '28: Timed out'], \core\di::get(http::class)->last_error());
    }

    /**
     * The message of a cURL error is kept on one line, in valid UTF-8 and at a limited length.
     */
    public function test_last_error_curl_message(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $http = \core\di::get(http::class);

        $registry->set_curl_error('https://registry.example/hello', 35, "First\r\n\tsecond\xff\0 ");
        $this->assertFalse($http->get('https://registry.example/hello'));
        $this->assertSame(['code' => 'curl', 'detail' => '35: First second'], $http->last_error());

        $registry->set_curl_error('https://registry.example/hello', 35, str_repeat('é', 300));
        $this->assertFalse($http->get('https://registry.example/hello'));
        $this->assertSame('35: ' . str_repeat('é', 200), $http->last_error()['detail']);
        $this->assertDebuggingCalledCount(2);
    }

    /**
     * There is no error before the first request, and none after a success.
     */
    public function test_last_error_is_cleared(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response('https://registry.example/hello', 'Hello');
        $http = \core\di::get(http::class);
        $none = ['code' => '', 'detail' => ''];
        $this->assertSame($none, $http->last_error());

        $http->get('ftp://registry.example/hello');
        $this->assertSame(['code' => 'blocked', 'detail' => ''], $http->last_error());
        $http->get('https://registry.example/hello');
        $this->assertSame($none, $http->last_error());

        $http->download('ftp://registry.example/hello', make_request_directory() . '/file');
        $this->assertSame(['code' => 'blocked', 'detail' => ''], $http->last_error());
        $http->download('https://registry.example/hello', make_request_directory() . '/file');
        $this->assertSame($none, $http->last_error());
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
        $this->assertSame(['code' => 'blocked', 'detail' => ''], \core\di::get(http::class)->last_error());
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
