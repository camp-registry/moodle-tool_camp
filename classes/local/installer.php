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
 * Downloads, verifies and deploys plugin packages from a camp repository.
 *
 * The security-critical ordering is: download to a request-scoped temp
 * directory, compare the file's SHA-256 against the hash published in the
 * signed repository metadata, and only then hand the archive to Moodle's
 * own code manager for deployment. A hash mismatch aborts with nothing
 * written to the plugin directories.
 *
 * Deployment reuses core's machinery (\core\update\code_manager), the same
 * code path the built-in installer uses, so directory validation and ZIP
 * handling are Moodle's, not ours.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class installer {
    /**
     * The question the confirm page asks before a version is installed.
     *
     * @param array $definition version definition from {@see repository::get_package}
     * @return string HTML
     */
    public static function confirm_message(array $definition): string {
        return get_string('confirminstall', 'tool_camp', (object) [
            'component' => s($definition['extra']['camp']['component']),
            'version' => s(repository::display_version($definition)),
            // The hash is one 64-character word: let it wrap, or the end of it is cut off by the confirm box.
            'shasum' => \html_writer::span(s($definition['extra']['camp']['zip-sha256']), 'text-break'),
        ]);
    }

    /**
     * Install the policy-allowed version of a package.
     *
     * @param string $packagename Composer package name from the repository
     * @return string the installed component name
     */
    public static function install(string $packagename): string {
        require_capability('moodle/site:config', \context_system::instance());

        $definition = repository::get_package($packagename);
        $component = $definition['extra']['camp']['component'];
        [$type, $name] = \core_component::normalize_component($component);

        $plugintypes = \core_component::get_plugin_types();
        if (!isset($plugintypes[$type])) {
            throw new \moodle_exception('errorunsupportedtype', 'tool_camp', '', s($type));
        }
        $targetdir = $plugintypes[$type];
        if (!is_writable($targetdir)) {
            throw new \moodle_exception('errornotwritable', 'tool_camp', '', s($targetdir));
        }

        $zipfile = self::download_verified($definition);

        $codemanager = new \core\update\code_manager();
        $codemanager->unzip_plugin_file($zipfile, $targetdir, $name);

        // Source binding (RFC §6.3): from now on only the repository this
        // component came from may offer it, until an admin re-pins it.
        repository::bind($component, $definition['_camprepo']);

        purge_all_caches();
        return $component;
    }

    /**
     * Download the archive of a version and check it against its published hash.
     *
     * @param array $definition version definition from {@see repository::get_package}
     * @return string path of the verified file, in a request-scoped temp directory
     */
    public static function download_verified(array $definition): string {
        $repo = repository::get_repos()[$definition['_camprepo']] ?? null;
        $headers = $repo !== null ? repository::request_headers($repo) : null;

        $zipfile = make_request_directory() . '/package.zip';
        if (!\core\di::get(http::class)->download($definition['dist']['url'], $zipfile, $headers)) {
            throw new \moodle_exception('errornorepo', 'tool_camp', '', s($definition['dist']['url']));
        }

        // The trust anchor: the artifact must match the hash the repository
        // published (and signs). A mirror or MITM cannot alter it undetected.
        $expected = (string) ($definition['extra']['camp']['zip-sha256'] ?? '');
        if ($expected === '' || !hash_equals($expected, hash_file('sha256', $zipfile))) {
            @unlink($zipfile);
            throw new \moodle_exception('errorhash', 'tool_camp');
        }
        return $zipfile;
    }
}
