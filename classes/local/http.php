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
 * The one place this plugin makes HTTP requests from.
 *
 * Uses Moodle's own \curl class, so the site's proxy settings, its cURL
 * security block list and the handling of redirects all apply. Requests are
 * made with the same options as download_file_content() uses by default.
 *
 * Get the instance with \core\di::get(\tool_camp\local\http::class), so that
 * a test can put another one in its place.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class http {
    /** @var int seconds to wait for a connection */
    protected const CONNECTTIMEOUT = 20;

    /** @var int seconds a whole request may take, the transfer included */
    protected const TIMEOUT = 300;

    /** @var int number of redirects that are followed */
    protected const MAXREDIRS = 5;

    /** @var array why the last request failed, see {@see last_error} */
    protected array $lasterror = ['code' => '', 'detail' => ''];

    /**
     * Fetch a URL and return the body of the response.
     *
     * @param string $url address starting with http:// or https://
     * @param array|null $headers request header lines, each "Name: value"
     * @return string|false the body, or false on a cURL error or any status but 200
     */
    public function get(string $url, ?array $headers = null): string|false {
        return $this->request($url, $headers);
    }

    /**
     * Fetch a URL and write the body of the response to a file.
     *
     * The file is created before the request is made, so it can exist, and
     * hold the body of an error response, when this returns false.
     *
     * @param string $url address starting with http:// or https://
     * @param string $tofile path of the file to write
     * @param array|null $headers request header lines, each "Name: value"
     * @return bool false on a cURL error, any status but 200, or a file that cannot be written
     */
    public function download(string $url, string $tofile, ?array $headers = null): bool {
        global $CFG;

        if (!$this->is_http_url($url)) {
            return $this->fail('blocked');
        }
        $this->lasterror = ['code' => '', 'detail' => ''];
        $handle = fopen($tofile, 'w');
        if (!$handle) {
            return false;
        }
        $content = $this->request($url, $headers, ['CURLOPT_FILE' => $handle]);
        fclose($handle);
        @chmod($tofile, $CFG->filepermissions);
        return $content !== false;
    }

    /**
     * Why the last request of this object failed.
     *
     * The code is one of:
     *  - 'curl': a cURL error, the detail is "<errno>: <message>"
     *  - 'status': any HTTP status but 200, the detail is the status code
     *  - 'blocked': there was no response and no cURL error, which is what the
     *    site's cURL security settings leave when they refuse an address, when
     *    the host name does not resolve, or when the address is not an http or
     *    https one; there is no detail
     *
     * Both values are '' after a success, and after a download() that made no
     * request because its file could not be opened.
     *
     * @return array of 'code' and 'detail'
     */
    public function last_error(): array {
        return $this->lasterror;
    }

    /**
     * Text without the user name and password that an address in it can contain.
     *
     * For what is shown or logged: the task output, the advisories page, a debugging note.
     *
     * @param string $text an address, or text with addresses in it
     * @return string
     */
    public static function without_credentials(string $text): string {
        return preg_replace('~(https?://)[^/?#|\s]*@~i', '$1', $text);
    }

    /**
     * Record why a request failed.
     *
     * @param string $code see {@see last_error}
     * @param string $detail
     * @return false
     */
    protected function fail(string $code, string $detail = ''): false {
        $this->lasterror = ['code' => $code, 'detail' => $detail];
        return false;
    }

    /**
     * The object that carries out one request.
     *
     * @return \curl
     */
    protected function new_curl(): \curl {
        global $CFG;
        require_once($CFG->libdir . '/filelib.php');

        return new \curl();
    }

    /**
     * Whether a URL has one of the two supported schemes.
     *
     * @param string $url
     * @return bool
     */
    protected function is_http_url(string $url): bool {
        return (bool) preg_match('|^https?://|i', $url);
    }

    /**
     * The user agent of every request: the plugin's name and release, and nothing about the site.
     *
     * The release is read from the plugin's own version file. The plugin manager
     * has it too, but reads the version files of all plugins when its cache is empty.
     *
     * @param string $versionfile path of the version file
     * @return string "tool_camp/<release>", or "tool_camp" if there is no release to read
     */
    protected static function user_agent(string $versionfile = __DIR__ . '/../../version.php'): string {
        $plugin = new \stdClass();
        if (is_readable($versionfile)) {
            include($versionfile);
        }
        $release = (string) ($plugin->release ?? '');
        return $release === '' ? 'tool_camp' : 'tool_camp/' . $release;
    }

    /**
     * Make one GET request.
     *
     * @param string $url
     * @param array|null $headers request header lines
     * @param array $options cURL options to add to the ones every request has
     * @return string|false what \curl returned, or false on a cURL error or any status but 200
     */
    protected function request(string $url, ?array $headers, array $options = []): string|false {
        if (!$this->is_http_url($url)) {
            return $this->fail('blocked');
        }

        $curl = $this->new_curl();
        $curl->setHeader($headers ?? []);
        $content = $curl->get($url, null, [
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_CONNECTTIMEOUT' => self::CONNECTTIMEOUT,
            'CURLOPT_FOLLOWLOCATION' => 1,
            'CURLOPT_MAXREDIRS' => self::MAXREDIRS,
            'CURLOPT_RETURNTRANSFER' => true,
            'CURLOPT_NOBODY' => false,
            'CURLOPT_TIMEOUT' => self::TIMEOUT,
            // Without this, \curl sends Moodle's own user agent, which contains the site's address.
            'CURLOPT_USERAGENT' => self::user_agent(),
        ] + $options);

        $errno = $curl->get_errno();
        if ($errno) {
            debugging('cURL request for "' . self::without_credentials($url) . "\" failed with: $content ($errno)", DEBUG_ALL);
            $message = trim(preg_replace('/[\x00-\x20\x7F]+/', ' ', fix_utf8((string) $content)));
            return $this->fail('curl', $errno . ': ' . \core_text::substr($message, 0, 200));
        }

        // There is no status when the site's cURL security settings refused the URL, and they refuse a host that does not resolve.
        $status = $curl->get_info()['http_code'] ?? 0;
        if ($status != 200) {
            $reason = $status ? $this->last_status_line($curl->get_raw_response()) : 'Unknown cURL error';
            debugging('cURL request for "' . self::without_credentials($url) . "\" failed, HTTP response code: $reason", DEBUG_ALL);
            return $status ? $this->fail('status', (string) (int) $status) : $this->fail('blocked');
        }
        $this->lasterror = ['code' => '', 'detail' => ''];
        return (string) $content;
    }

    /**
     * The status line of the last response in a chain of redirects.
     *
     * @param array $rawheaders header lines of every response, each block ended by an empty line
     * @return string
     */
    protected function last_status_line(array $rawheaders): string {
        $status = '';
        $firstline = true;
        foreach ($rawheaders as $line) {
            if ($firstline) {
                $status = $line;
                $firstline = false;
            }
            if (trim($line, "\r\n") === '') {
                $firstline = true;
            }
        }
        return $status;
    }
}
