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

/**
 * Moodle's cURL class with the network taken out.
 *
 * @package    tool_camp
 * @category   test
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class fake_curl extends \curl {
    /**
     * Constructor.
     *
     * @param fixture_registry $registry where the responses come from
     */
    public function __construct(
        /** @var fixture_registry where the responses come from */
        protected fixture_registry $registry,
    ) {
        parent::__construct();
    }

    /**
     * Answer a request from the fixture registry instead of the network.
     *
     * Moodle's own code prepares the request, on a cURL handle that is never
     * executed, so the recorded headers are the ones it would have sent.
     *
     * @param string $url
     * @param array $options cURL options of this request
     * @return string|bool the body, true if it was written to a file, or the error message
     */
    protected function request($url, $options = []) {
        $this->reset_request_state_vars();
        $this->setopt(['CURLOPT_URL' => $url]);
        (new \ReflectionMethod(\curl::class, 'apply_opt'))->invoke($this, curl_init(), $options);

        $response = $this->registry->respond($url, array_values($this->header), $options);
        $this->info = ['url' => $url, 'http_code' => $response['status']];
        $this->errno = $response['errno'];
        $this->error = $response['error'];
        if ($this->errno) {
            return $this->error;
        }

        $this->rawresponse = ["HTTP/1.1 {$response['status']} Fixture\r\n", "\r\n"];
        if (!empty($options['CURLOPT_FILE'])) {
            fwrite($options['CURLOPT_FILE'], $response['body']);
            return true;
        }
        return $response['body'];
    }
}
