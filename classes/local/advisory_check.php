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
 * One check of the installed plugins against the advisories of the configured repositories.
 *
 * Pull-based and privacy-preserving (RFC §4.6, §5.3): each repository's
 * complete feed is downloaded and compared here, so no repository learns
 * which plugins this site runs. Feeds union across repositories (RFC §6.3):
 * every feed counts for every installed plugin, and the same advisory in
 * several feeds is one, attributed to the first repository that carries it.
 *
 * A check is complete when the feed of every configured repository was
 * fetched and read. The feeds that were read are used either way.
 *
 * Cron and the advisories page can both start a check. A lock keeps two from
 * running at the same time.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class advisory_check {
    /** @var int seconds to wait for a check that is already running */
    protected const LOCK_TIMEOUT = 10;

    /**
     * Fetch the feeds, store them, compare them with what is installed, and send the notices that are due.
     *
     * @return array with these keys:
     *  - norepos (bool): no repository is in use, so nothing was fetched or compared
     *  - complete (bool)
     *  - repos (array): list of ['name', 'url', 'ok' => bool, 'reason', 'detail', 'advisories' => int];
     *    for the reason and its detail see {@see feed_exception}. The url is without a user name and password
     *  - open (array): the entries open after this run, see {@see advisory_store}
     *  - pending (array): the entries handed to the notifier in this run
     *  - notified (int): how many of those it reported as accepted
     *  - stale (bool): administrators were told in this run that the site is not being checked
     * @throws \moodle_exception with the code checkrunning when another check is running
     */
    public static function run(): array {
        $lock = \core\lock\lock_config::get_lock_factory('tool_camp')->get_lock('advisorycheck', static::LOCK_TIMEOUT);
        if (!$lock) {
            throw new \moodle_exception('checkrunning', 'tool_camp');
        }
        try {
            return self::run_locked();
        } finally {
            $lock->release();
        }
    }

    /**
     * The check itself, for the holder of the lock.
     *
     * @return array see {@see run}
     */
    protected static function run_locked(): array {
        $time = \core\di::get(\core\clock::class)->time();
        $configured = repository::get_repos();
        if (!$configured) {
            $state = ['time' => $time, 'complete' => false, 'norepos' => true, 'repos' => []];
            advisory_store::save_check_state($state);
            return [
                'norepos' => true,
                'complete' => false,
                'repos' => [],
                'open' => advisory_store::open(),
                'pending' => [],
                'notified' => 0,
                'stale' => self::notify_stale($state),
            ];
        }

        $seen = [];
        $repos = [];
        foreach ($configured as $repo) {
            $repos[] = self::read_repository($repo, $seen);
        }
        $complete = !in_array(false, array_column($repos, 'ok'), true);
        if ($complete) {
            advisory_store::delete_unseen($seen);
        }

        $pending = array_values(array_filter(
            advisory_store::compare(),
            fn(array $entry): bool => $entry['notified'] === 0
        ));
        $accepted = $pending ? advisory_notice::send_advisories($pending) : [];
        advisory_store::mark_notified($accepted);

        $state = ['time' => $time, 'complete' => $complete, 'norepos' => false, 'repos' => $repos];
        advisory_store::save_check_state($state);

        return [
            'norepos' => false,
            'complete' => $complete,
            'repos' => $repos,
            'open' => advisory_store::open(),
            'pending' => $pending,
            'notified' => count($accepted),
            'stale' => !$complete && self::notify_stale($state),
        ];
    }

    /**
     * Tell administrators that the site is not being checked, if that is due.
     *
     * @param array $state the state of this run, which was not complete
     * @return bool true if they were told in this run
     */
    protected static function notify_stale(array $state): bool {
        if (!advisory_store::is_stale_notice_due() || !advisory_notice::send_stale($state)) {
            return false;
        }
        advisory_store::mark_stale_notified();
        return true;
    }

    /**
     * Fetch and store the feed of one repository.
     *
     * @param array $repo one entry from {@see repository::get_repos}
     * @param array $seen the pairs stored in this run, see {@see advisory_store::save_feed}
     * @return array the repository's part of the result
     */
    protected static function read_repository(array $repo, array &$seen): array {
        $result = [
            'name' => $repo['name'],
            'url' => self::public_address($repo['url']),
            'ok' => true,
            'reason' => '',
            'detail' => '',
            'advisories' => 0,
        ];
        try {
            $feed = advisories::fetch($repo);
        } catch (feed_exception $e) {
            return array_merge($result, ['ok' => false, 'reason' => $e->reason, 'detail' => $e->detail]);
        }
        $result['advisories'] = advisory_store::save_feed($repo['name'], $feed, $seen);
        return $result;
    }

    /**
     * A repository's address without the user name and password it can contain.
     *
     * @param string $url
     * @return string
     */
    protected static function public_address(string $url): string {
        return preg_replace('~^(https?://)[^/?#]*@~i', '$1', $url);
    }
}
