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
 * An advisory feed could not be fetched or read.
 *
 * The reason is one of the codes of {@see http::last_error} ('curl', 'status',
 * 'blocked'), or 'notjson' when the response is not JSON, or 'nofeed' when it
 * is JSON without an "advisories" object.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class feed_exception extends \moodle_exception {
    /**
     * Constructor.
     *
     * @param string $errorcode key of the message in the plugin's language file
     * @param string $reason
     * @param string $detail
     * @param mixed $a value for the message
     */
    public function __construct(
        string $errorcode,
        /** @var string code of the reason */
        public readonly string $reason,
        /** @var string what the reason's text needs, '' when it needs nothing */
        public readonly string $detail = '',
        mixed $a = null,
    ) {
        parent::__construct($errorcode, 'tool_camp', '', $a);
    }

    /**
     * A reason as text, for a sentence that already names the repository.
     *
     * @param string $reason
     * @param string $detail
     * @return string plain text, not escaped
     */
    public static function describe(string $reason, string $detail): string {
        return get_string('feederror_' . $reason, 'tool_camp', $detail);
    }
}
