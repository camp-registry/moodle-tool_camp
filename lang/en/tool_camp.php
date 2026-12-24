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

/**
 * English strings for the camp client.
 *
 * @package    tool_camp
 * @copyright  2026 the camp project
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$string['advisoriesopen'] = 'Open on this site';
$string['advisoriesopen_desc'] = 'Advisories that cover a plugin installed on this site. The stored advisories are compared with what is installed at this moment. Opening this page fetches nothing.';
$string['advisoriesopennone'] = 'No stored advisory covers a plugin installed on this site.';
$string['advisoriesrecent'] = 'Recent advisories';
$string['advisoriesrecent_desc'] = 'What the configured repositories have published, newest first, whether or not the plugin is installed here.';
$string['advisoriesrecentnone'] = 'No advisories are stored.';
$string['advisoriesrecentshown'] = 'The newest {$a->shown} of {$a->total} advisories are shown.';
$string['advisoriesstate'] = 'State of the check';
$string['advisoriestitle'] = 'CAMP advisories';
$string['alsoavailablefrom'] = 'also in: {$a}';
$string['browsetitle'] = 'Browse CAMP plugins';
$string['cachedef_packages'] = 'CAMP repository metadata';
$string['captionopen'] = 'Advisories open on this site';
$string['captionrecent'] = 'Advisories the configured repositories published most recently';
$string['captionrepos'] = 'Result of the last run for each repository';
$string['checkdetail'] = '{$a->component}, installed: {$a->installed}. {$a->result}. Severity: {$a->severity}. Type: {$a->kind}. {$a->advisory}. Fixed in: {$a->fixedin}.';
$string['checkincomplete'] = 'The advisory check is not complete: {$a} repositories could not be read.';
$string['checkname'] = 'CAMP advisories';
$string['checknever'] = 'No advisory check has completed yet. The check runs with cron and can be started from the advisories page.';
$string['checknorepos'] = 'Advisories are not checked: the repository list is empty or none of its lines can be used.';
$string['checknow'] = 'Run the check now';
$string['checknowdone'] = 'The check completed. Advisories open on this site: {$a}.';
$string['checkok'] = 'No advisory is open. Last complete check: {$a}.';
$string['checkopen'] = 'Advisories open for installed plugins: {$a->advisories}. Plugins they cover: {$a->plugins}. Highest severity: {$a->severity}.';
$string['checkrunning'] = 'Another advisory check is running. Try again in a minute.';
$string['checkstale'] = 'No advisory check has completed since {$a}.';
$string['checkunchecked'] = 'Installed plugins that an advisory names and that could not be checked: {$a}.';
$string['colaction'] = 'Action';
$string['coladdress'] = 'Address';
$string['coladvisory'] = 'Advisory';
$string['colfeed'] = 'Advisory feed';
$string['colfirstseen'] = 'First seen';
$string['colfixedin'] = 'Fixed in';
$string['colinstalled'] = 'Installed version';
$string['colkind'] = 'Type';
$string['collabels'] = 'Disclosure';
$string['colmoodle'] = 'Moodle';
$string['colonthissite'] = 'On this site';
$string['colplugin'] = 'Plugin';
$string['colpublished'] = 'Published';
$string['colrepository'] = 'Repository';
$string['colseverity'] = 'Severity';
$string['colsource'] = 'Source';
$string['coltier'] = 'Tier';
$string['colversion'] = 'Newest allowed version';
$string['confirminstall'] = 'Install {$a->component} version {$a->version}? The download will be verified against the repository\'s published SHA-256 before any file is written: {$a->shasum}';
$string['cooldown'] = 'Release cooldown';
$string['cooldown_desc'] = 'Only offer releases older than this. Malicious releases are typically detected and revoked within hours of publication; a cooldown lets this site sit out the risky window. Zero disables the cooldown.';
$string['errorbadmetadata'] = 'The repository metadata is malformed.';
$string['errorhash'] = 'SECURITY: the downloaded archive does not match the published SHA-256. Nothing was installed. If this repeats, the repository or mirror may be compromised — please report it.';
$string['errornorepo'] = 'The repository at {$a} could not be fetched.';
$string['errornotwritable'] = 'The plugin directory {$a} is not writable by the web server, so installation from the web is not possible on this site.';
$string['errorunknownpackage'] = 'Package {$a} is not in the repository (or is excluded by policy).';
$string['errorunsupportedtype'] = 'Plugin type {$a} is not supported by this Moodle version.';
$string['feederror_blocked'] = 'no response: the host name did not resolve, or this site\'s cURL security settings refused the address';
$string['feederror_curl'] = 'cURL error {$a}';
$string['feederror_nofeed'] = 'the response is JSON but has no list of advisories';
$string['feederror_notjson'] = 'the response is not JSON';
$string['feederror_status'] = 'HTTP status {$a}';
$string['feedfailed'] = 'Failed: {$a}';
$string['feedfetched'] = 'Fetched, advisories in the feed: {$a}';
$string['firstseennotrecorded'] = 'Not recorded';
$string['fixedinnone'] = 'None';
$string['installok'] = 'Plugin files deployed and verified. Continue to the upgrade page to complete installation.';
$string['installplugin'] = 'Install {$a}';
$string['kind_security'] = 'Security';
$string['kind_withdrawal'] = 'Withdrawal';
$string['lastcheckrun'] = 'Last run: {$a}';
$string['lastcompletecheck'] = 'Last complete check: {$a}';
$string['lastcompletechecknever'] = 'No check has completed yet.';
$string['maturity_alpha'] = 'Everything, including alpha';
$string['maturity_beta'] = 'Beta, release candidates and stable';
$string['maturity_rc'] = 'Release candidates and stable';
$string['maturity_stable'] = 'Stable only (default)';
$string['messageprovider:advisory'] = 'CAMP advisories for installed plugins';
$string['messageprovider:checkstale'] = 'CAMP advisories are not being checked';
$string['minstability'] = 'Minimum release maturity';
$string['minstability_desc'] = 'Plugin authors mark releases as stable, release candidate, beta or alpha. Only releases at this maturity or above are offered; the default offers stable releases only. A repository line may override this with <code>|minstability=…</code>, for example a staging repository that should offer betas.';
$string['mintier'] = 'Minimum trust tier';
$string['mintier_desc'] = 'Tier 2 plugins are automatically verified to match their public source. Tier 3 plugins have additionally been reviewed by two independent community reviewers. (Tier 0 discovered and Tier 1 claimed listings have no verified releases and are never installable.)';
$string['movedto'] = 'moved — new versions publish at {$a}';
$string['noplugins'] = 'No installable plugins match the current policy (check the repository list, minimum tier, minimum release maturity, and cooldown settings).';
$string['norepositories'] = 'This site is not being checked against CAMP advisories and no plugins are offered: the repository list is empty or none of its lines can be used. <a href="{$a}">Open the settings</a>.';
$string['noticeactionnofix'] = 'No fixed version is available. The advisory says what to do.';
$string['noticeactionnoreplacement'] = 'No replacement has been published. The advisory says what to do.';
$string['noticeactionreplaced'] = 'It is replaced by {$a}. Update to that release or a later one.';
$string['noticeactionupdate'] = 'Update to {$a} or later.';
$string['noticenotitle'] = 'The advisory has no title';
$string['noticeoutro'] = 'This is the only notice about these advisories. They stay listed under Site administration > Plugins > Admin tools > CAMP advisories ({$a->page}) and in Reports > Security checks until the plugin is updated or removed.';
$string['noticeplugins'] = '{$a} plugins';
$string['noticesecurityintro'] = 'The security advisories below cover plugins installed on this site. This site downloaded the advisory feed of each repository in its CAMP repository list and compared it with its installed plugins.';
$string['noticesecurityline'] = '{$a->severity}: {$a->component} {$a->installed}. {$a->title} ({$a->id}, repository "{$a->repo}", affected versions: {$a->range}). {$a->action} Details: {$a->link}';
$string['noticesecuritylinenolink'] = '{$a->severity}: {$a->component} {$a->installed}. {$a->title} ({$a->id}, repository "{$a->repo}", affected versions: {$a->range}). {$a->action}';
$string['noticesecuritysubject'] = 'CAMP security advisories: {$a->plugins} on {$a->site}';
$string['noticestaleintro'] = 'No check of CAMP advisories has completed on this site since {$a}.';
$string['noticestalenorepos'] = 'No repository is configured.';
$string['noticestaleoutro'] = 'Until a check completes, this site is not told about new advisories. This is the only notice until a check has completed again.';
$string['noticestalerepo'] = 'Repository "{$a->name}" ({$a->url}): {$a->reason}.';
$string['noticestalesubject'] = 'CAMP advisories are not being checked on {$a}';
$string['noticestatepage'] = 'The state of the check is shown at {$a}.';
$string['noticeuncheckedintro'] = 'The advisories below name plugins that are installed on this site. This site could not tell whether the installed version is covered: the plugin states no release that can be compared, and its version number is not one the advisory lists. Check each one by hand.';
$string['noticeuncheckedline'] = '{$a->component} {$a->installed}. {$a->title} ({$a->id}, severity: {$a->severity}, repository "{$a->repo}", affected versions: {$a->range}). Details: {$a->link}';
$string['noticeuncheckedlinenolink'] = '{$a->component} {$a->installed}. {$a->title} ({$a->id}, severity: {$a->severity}, repository "{$a->repo}", affected versions: {$a->range}).';
$string['noticeuncheckedsubject'] = 'CAMP advisories that could not be checked: {$a->plugins} on {$a->site}';
$string['noticewithdrawalintro'] = 'The releases below are installed on this site and have been withdrawn by the repository. A withdrawal is not a security issue. The advisory says why the release was withdrawn.';
$string['noticewithdrawalline'] = '{$a->component} {$a->installed}: withdrawn. {$a->title} ({$a->id}, repository "{$a->repo}"). {$a->action} Details: {$a->link}';
$string['noticewithdrawallinenolink'] = '{$a->component} {$a->installed}: withdrawn. {$a->title} ({$a->id}, repository "{$a->repo}"). {$a->action}';
$string['noticewithdrawalsubject'] = 'CAMP withdrawn releases: {$a->plugins} on {$a->site}';
$string['notstated'] = 'Not stated';
$string['pluginname'] = 'CAMP plugin repository';
$string['prerelease'] = 'pre-release ({$a})';
$string['privacy:metadata'] = 'The CAMP client only downloads public repository metadata and plugin packages. It stores no personal data and sends none: requests to the repository carry no user or site identifiers.';
$string['repos'] = 'Repositories';
$string['repos_desc'] = 'One repository per line, highest priority first: <code>name|https://url</code>, with optional fields <code>|token=…</code> (access token for commercial repositories), <code>|mintier=N</code> (per-repository minimum tier, overriding the site default below) and <code>|minstability=…</code> (per-repository minimum release maturity, overriding the site default below). Lines starting with # are ignored. When several repositories offer the same plugin, the highest-priority one supplies it; a plugin already installed from a repository is only ever updated from that same repository. Mirrors need not be trusted — artifacts are hash-verified.<br><br>A new installation starts with the CAMP registry, https://camp-registry.org. From the first cron run, the scheduled task "Check security advisories" fetches the file <code>security-advisories.json</code> from each repository in this list every six hours and compares it with the plugins installed on this site. The file <code>packages.json</code> is fetched from each repository when an administrator opens "Browse CAMP plugins". Nothing else is fetched until a plugin is installed from that page. To stop all of it, empty this list.';
$string['result_affected'] = 'Affected';
$string['result_notaffected'] = 'Installed, not affected';
$string['result_notinstalled'] = 'Not installed';
$string['result_unchecked'] = 'Could not be checked';
$string['searchplugins'] = 'Search plugins';
$string['severity_critical'] = 'Critical';
$string['severity_high'] = 'High';
$string['severity_low'] = 'Low';
$string['severity_medium'] = 'Medium';
$string['severity_unknown'] = 'Not stated';
$string['staledays'] = 'Days without a complete advisory check';
$string['staledays_desc'] = 'A check is complete when the advisory feed of every repository above was fetched and read. After this many days without one, administrators get one notice that the site is not being checked, and the check under Reports > Security checks reports it.';
$string['taskcheckadvisories'] = 'Check security advisories';
$string['tier2'] = 'Tier 2 — source-verified';
$string['tier3'] = 'Tier 3 — human-reviewed';
$string['versionnumber'] = 'version {$a}';
