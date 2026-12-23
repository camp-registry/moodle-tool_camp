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

#[\PHPUnit\Framework\Attributes\CoversClass(installer::class)]
/**
 * Tests for the confirm message, the download and the hash check. The deployment itself is not tested here.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 *
 * @covers \tool_camp\local\installer
 */
final class installer_test extends \advanced_testcase {
    /**
     * The confirm message shows the hash that the archive is checked against, without a PHP warning.
     */
    public function test_confirm_message(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        set_debugging(DEBUG_DEVELOPER);
        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);

        // PHPUnit 9 turns a PHP warning into an exception and PHPUnit 11 only reports it, so collect them here.
        $errors = [];
        set_error_handler(function (int $errno, string $message) use (&$errors): bool {
            $errors[] = $message;
            return true;
        });
        try {
            $message = installer::confirm_message($definition);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $errors);
        $this->assertDebuggingNotCalled();
        $zipfile = installer::download_verified($definition);
        $this->assertStringContainsString(hash_file('sha256', $zipfile), $message);
        $this->assertStringContainsString('local_pebblecount', $message);
        $this->assertStringContainsString('1.2.0', $message);
    }

    /**
     * The confirm message shows the release as the author wrote it, not Composer's form of it.
     */
    public function test_confirm_message_release(): void {
        $this->resetAfterTest();
        fixture_registry::install();

        $message = installer::confirm_message(repository::get_package('fernhollow/moodle-mod_lanternquiz'));

        $this->assertStringContainsString('v5.3-r2', $message);
        $this->assertStringNotContainsString('v5.3-patch2', $message);
    }

    /**
     * An archive that matches its published hash is kept, and its path returned.
     */
    public function test_download_verified(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);

        $zipfile = installer::download_verified($definition);

        $this->assertSame($definition['extra']['camp']['zip-sha256'], hash_file('sha256', $zipfile));
        $this->assertCount(1, $registry->get_requests(fixture_registry::ZIP_URL));
    }

    /**
     * An archive with other contents is refused and removed.
     */
    public function test_download_verified_mismatch(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response(fixture_registry::ZIP_URL, 'Other bytes');
        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);

        $this->assert_refused($definition);
    }

    /**
     * An archive without a published hash is refused and removed.
     */
    public function test_download_verified_without_hash(): void {
        $this->resetAfterTest();
        fixture_registry::install();
        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);
        unset($definition['extra']['camp']['zip-sha256']);

        $this->assert_refused($definition);
    }

    /**
     * An archive that cannot be downloaded is reported as such, not as a hash mismatch.
     */
    public function test_download_verified_unavailable(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        $registry->set_response(fixture_registry::ZIP_URL, 'Not here', 404);
        $definition = repository::get_package(fixture_registry::ZIP_PACKAGE);

        try {
            installer::download_verified($definition);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('errornorepo', $e->errorcode);
        }
        $this->assertDebuggingCalled();
    }

    /**
     * The access token of the repository goes with the download.
     */
    public function test_download_verified_sends_token(): void {
        $this->resetAfterTest();
        $registry = fixture_registry::install();
        set_config('repos', '', 'tool_camp');
        $registry->add_repository('partner', 'https://partner.example', 'token=abc');

        installer::download_verified(repository::get_package(fixture_registry::ZIP_PACKAGE));

        $requests = $registry->get_requests(fixture_registry::ZIP_URL);
        $this->assertContains('Authorization: Bearer abc', $requests[0]['headers']);
    }

    /**
     * Assert that a download is refused for its hash and leaves no file behind.
     *
     * @param array $definition
     */
    protected function assert_refused(array $definition): void {
        // Request directories are created next to each other, so this pattern finds the installer's too.
        $pattern = dirname(make_request_directory()) . '/*/package.zip';
        $before = glob($pattern);
        try {
            installer::download_verified($definition);
            $this->fail('Exception expected');
        } catch (\moodle_exception $e) {
            $this->assertSame('errorhash', $e->errorcode);
        }
        $this->assertSame($before, glob($pattern));
    }
}
