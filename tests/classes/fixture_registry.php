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

namespace tool_camp\tests;

use tool_camp\local\http;

/**
 * Serves the registry in tests/fixtures/registry to the plugin, without the network.
 *
 * A test calls resetAfterTest() and then install() once:
 *
 *     $registry = fixture_registry::install();
 *     $registry->set_response(fixture_registry::ZIP_URL, 'other bytes');
 *     $registry->set_response(fixture_registry::URL . '/packages.json', '', 404);
 *     $registry->set_curl_error(fixture_registry::URL . '/security-advisories.json');
 *     $registry->add_repository('second', 'https://second.example', 'mintier=3');
 *     $requests = $registry->get_requests();
 *
 * Moodle resets the DI container and the plugin's settings after each test,
 * so nothing has to be undone. A request to a URL that has no response fails
 * the test.
 *
 * All packages are named fernhollow/moodle-<component>. All of them support
 * Moodle 4.5 to 5.3 and are Tier 2 and stable, unless noted:
 *
 *  - local_pebblecount 1.0.0, 1.1.0, 1.2.0: the plain case, the newest wins.
 *    The archive of 1.2.0 is in the fixture and matches its published hash.
 *    No other archive exists.
 *  - mod_lanternquiz v5.3-patch1, v5.3-patch2: Composer's form of the
 *    releases v5.3-r1 and v5.3-r2.
 *  - tool_mossgarden 0.5.1-alpha1: Composer's form of the alpha release 0.5.1.
 *  - block_tidetable 1.10.0, 1.9.0: $plugin->version 2026122309.10 and
 *    2026122309.20, so the higher number has the lower version string.
 *  - qtype_stepstone 1.0.0 (stable), 1.1.0-RC1 (rc), 1.2.0-beta1 (beta).
 *  - theme_birchbark 1.0.0: Tier 3.
 *  - local_quietharbour 1.0.0: Tier 1, never installable.
 *  - report_oldmill 1.0.0: supports Moodle 3.9 and 3.11 only.
 *  - local_foggyglen 1.0.0, 1.1.0: 1.1.0 has no zip-sha256.
 *  - local_driftwood 1.0.0, 1.1.0: 1.1.0 is dated 2099, so every cooldown
 *    excludes it and no cooldown includes it.
 *
 * The advisories EXAMPLE-2026-0001 to 0003 affect every release of tool_camp,
 * the one plugin that is installed wherever these tests run. 0004 affects no
 * release of it. The others are for plugins that are not installed: 0005 for
 * local_pebblecount, 0006 for the withdrawn release v5.3-r1 of
 * mod_lanternquiz, and 0007 for block_saltmarsh, which has no package and
 * whose advisory is listed under camp/moodle-block_saltmarsh.
 *
 * Every advisory has the "camp" object that camp-tools v0.2.101 and later
 * publish. The lists of $plugin->version numbers for tool_camp are empty, so
 * 0001 to 0004 are decided by their range.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fixture_registry {
    /** @var string name of the fixture repository in the tool_camp/repos setting */
    public const NAME = 'example';

    /** @var string address of the fixture repository */
    public const URL = 'https://registry.example';

    /** @var string package whose archive is in the fixture */
    public const ZIP_PACKAGE = 'fernhollow/moodle-local_pebblecount';

    /** @var string address of that archive */
    public const ZIP_URL = 'https://artifacts.example/local_pebblecount/local_pebblecount-1.2.0.zip';

    /** @var array responses by URL, each with body, status, errno and error */
    protected array $responses = [];

    /** @var array requests in the order they were made */
    protected array $requests = [];

    /**
     * Make the plugin use the fixture registry, as its only repository, for the rest of the test.
     *
     * @return self
     */
    public static function install(): self {
        $registry = new self();
        set_config('repos', '', 'tool_camp');
        $registry->add_repository(self::NAME, self::URL);
        $registry->set_response(self::ZIP_URL, self::read('local_pebblecount-1.2.0.zip'));
        \core\di::set(http::class, new fake_http($registry));
        return $registry;
    }

    /**
     * Add a repository to the end of the tool_camp/repos setting, and the responses for its two feeds.
     *
     * @param string $name repository name
     * @param string $url repository address, without a trailing slash
     * @param string $options further fields of the settings line, for example "token=abc|mintier=3"
     * @param array|null $packages the "packages" object of its packages.json, null for the fixture's
     * @param array|null $advisories the "advisories" object of its feed, null for the fixture's
     */
    public function add_repository(
        string $name,
        string $url,
        string $options = '',
        ?array $packages = null,
        ?array $advisories = null
    ): void {
        $line = $name . '|' . $url . ($options !== '' ? '|' . $options : '');
        set_config('repos', trim(get_config('tool_camp', 'repos') . "\n" . $line), 'tool_camp');
        $this->set_json($url . '/packages.json', ['packages' => $packages ?? self::packages()]);
        $this->set_json($url . '/security-advisories.json', ['advisories' => $advisories ?? self::advisories()]);
    }

    /**
     * Set the response for a URL, replacing any earlier one.
     *
     * @param string $url
     * @param string $body
     * @param int $status HTTP status
     */
    public function set_response(string $url, string $body, int $status = 200): void {
        $this->set_route($url, ['body' => $body, 'status' => $status, 'errno' => 0, 'error' => '']);
    }

    /**
     * Set a JSON document as the response for a URL.
     *
     * @param string $url
     * @param array $data
     */
    public function set_json(string $url, array $data): void {
        $this->set_response($url, json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * Make requests to a URL fail with a cURL error.
     *
     * @param string $url
     * @param int $errno cURL error number, by default 7 (could not connect)
     * @param string $error cURL error message
     */
    public function set_curl_error(string $url, int $errno = 7, string $error = 'Could not connect'): void {
        $this->set_route($url, ['body' => '', 'status' => 0, 'errno' => $errno, 'error' => $error]);
    }

    /**
     * The requests made so far, oldest first.
     *
     * @param string|null $url only the requests to this URL
     * @return array of ['url' => string, 'useragent' => string, 'headers' => string[], 'options' => array].
     *               The headers are complete lines, the User-Agent line included. The options are
     *               the cURL options of the request, without the file handle of a download.
     */
    public function get_requests(?string $url = null): array {
        return array_values(array_filter(
            $this->requests,
            fn(array $request): bool => $url === null || $request['url'] === $url
        ));
    }

    /**
     * The packages of the fixture, to look up or to change for {@see add_repository}.
     *
     * @return array package name => (version => definition)
     */
    public static function packages(): array {
        return json_decode(self::read('packages.json'), true, 512, JSON_THROW_ON_ERROR)['packages'];
    }

    /**
     * The advisories of the fixture, to look up or to change for {@see add_repository}.
     *
     * @return array package name => advisory records
     */
    public static function advisories(): array {
        return json_decode(self::read('security-advisories.json'), true, 512, JSON_THROW_ON_ERROR)['advisories'];
    }

    /**
     * Record a request and return its response. Called by {@see fake_curl}.
     *
     * @param string $url
     * @param array $headers header lines Moodle would have sent
     * @param array $options cURL options of the request
     * @return array with body, status, errno and error
     */
    public function respond(string $url, array $headers, array $options): array {
        unset($options['CURLOPT_FILE']);
        $useragent = '';
        foreach ($headers as $header) {
            if (stripos($header, 'User-Agent:') === 0) {
                $useragent = trim(substr($header, strlen('User-Agent:')));
            }
        }
        $this->requests[] = ['url' => $url, 'useragent' => $useragent, 'headers' => $headers, 'options' => $options];

        if (!isset($this->responses[$url])) {
            // Not a moodle_exception: the plugin catches those and carries on with the next repository.
            \PHPUnit\Framework\Assert::fail('The fixture registry has no response for ' . $url);
        }
        return $this->responses[$url];
    }

    /**
     * Store a response, and drop cached package metadata so that it is used.
     *
     * @param string $url
     * @param array $response
     */
    protected function set_route(string $url, array $response): void {
        $this->responses[$url] = $response;
        \cache::make('tool_camp', 'packages')->purge();
    }

    /**
     * Contents of a file in tests/fixtures/registry.
     *
     * @param string $file
     * @return string
     */
    protected static function read(string $file): string {
        return file_get_contents(__DIR__ . '/../fixtures/registry/' . $file);
    }
}
