# tool_camp — the CAMP client for Moodle

Stage 1 client plugin (RFC §6.2): lets site administrators browse one or
more CAMP-format repositories and install plugins through Moodle's own
deployment machinery, with every download verified against the publishing
repository's SHA-256 before any file is written. No core changes required;
installs once via standard ZIP upload.

Requires Moodle 4.5+. Alpha.

## How it works

- Consumes each repository's Composer metadata (`packages.json`); the
  camp-specific facts (trust tier, disclosure labels, supported Moodle
  branches, publication time) ride along under `extra.camp`.
- Multiple repositories (RFC §6.3), RPM-style: an ordered list — e.g. the
  community registry, a marketplace, a partner's token-gated repository.
  Component collisions resolve by priority order with shadowing shown in
  the UI, and a component installed from a repository is only ever offered
  from that repository again (source binding, recorded at install time) —
  a higher version elsewhere is never an update. This forecloses
  cross-repository dependency confusion. Commercial repositories are
  supported via a per-repository bearer token.
- Site policy is enforced client-side: minimum trust tier (2 source-verified
  or 3 human-reviewed; below tier 2 nothing is installable, RFC §4.4), a
  minimum release maturity (stable by default; release candidates, betas
  and alphas only when the site opts in), an optional release cooldown
  ("only offer releases older than N days"), plus filtering to the site's
  own Moodle branch.
- Security advisories (RFC §5.3): a scheduled task (every 6 hours) downloads every configured repository's complete `security-advisories.json` feed and compares it on the site with the installed plugins. No repository learns what this site runs, and it does not matter where a plugin was installed from. See "Advisories" below.
- Install flow: download to request-scoped temp → `hash_equals` the
  published SHA-256 → `\core\update\code_manager::unzip_plugin_file()` →
  redirect to the standard upgrade page. A hash mismatch aborts with
  nothing deployed.
- Privacy (RFC §4.6): requests carry no site or user identifiers; mirrors
  see anonymous file downloads only.

## Advisories

- **Matching.** Where an advisory lists `$plugin->version` numbers, the installed plugin's number is compared with them. Otherwise the installed release is compared with the range as the advisory wrote it. A plugin that an advisory names and that cannot be compared either way, for example one with no release string, is reported as "could not be checked" and never skipped.
- **Notices.** Site administrators are told through Moodle's messaging, as a web notification and an email by default. Each administrator can change that in their notification preferences. There is one notice for each advisory and plugin and no reminder. A notice says "Update to X or later" when the advisory has a fixed version, and that no fixed version is available when it has none. A withdrawn release gets a notice of its own, which says that it is not a security issue.
- **Advisories page.** Site administration > Plugins > Admin tools > CAMP advisories lists the advisories open on this site, the advisories the repositories published most recently, and the state of the check for each repository. A button runs the check. Opening the page fetches nothing.
- **Security check.** Reports > Security checks has a check "CAMP advisories". It reports open advisories by their highest severity, and warns when no repository is in use or no check has completed lately.
- **A feed that cannot be read.** A check is complete only when the feed of every repository was fetched and read. Otherwise the task names the repository and the reason and ends as failed, and what the other repositories published is still compared and notified. After the number of days in the setting "Days without a complete advisory check" (3 by default), administrators get one notice that the site is not being checked.

## What the plugin fetches, and how to stop it

A new install has one line in its repository list, `camp|https://camp-registry.org`. An upgrade keeps the list the site has, including an empty one.

- From the first cron run, the scheduled task "Check security advisories" fetches `security-advisories.json` from each repository in the list every six hours.
- `packages.json` is fetched from each repository when an administrator opens "Browse CAMP plugins".
- A plugin's ZIP is fetched when an administrator installs it from that page.

Requests carry the user agent `tool_camp/<release>` and no site or user identifiers.

To stop all of it, empty the repository list in the settings. The plugin's pages then show a warning, the task output says the check did not run, the security check reports it, and after the number of days in the setting above administrators get one notice that the site is not being checked.

## Not yet implemented

- TUF metadata verification client-side (currently trusts TLS + hash from
  the fetched metadata; the signed-metadata client lands with Phase 2) —
  this also covers the advisory feed, which today is trusted via TLS
- Update notifications for already-installed plugins

## Deployment notes (from live testing on Moodle 4.5.12)

- **Moodle's cURL security applies to repository fetches.** Sites commonly
  block private IP ranges (`curlsecurityblockedhosts`) and restrict outbound
  ports to 80/443 (`curlsecurityallowedport`). A production camp repository
  on public HTTPS:443 needs no exceptions; mirrors on non-standard ports or
  internal networks require the site admin to allow them explicitly.
- Plain-http repository URLs work only when the site is set to developer debug
  mode (for testing against a locally served repo). Artifact hashes are
  verified in every mode.

## Settings

Site administration → Plugins → Admin tools:
- **Repositories** — one per line, highest priority first:
  `name|https://url` with optional `|token=…` (commercial repositories)
  `|mintier=N` (per-repository tier override) and `|minstability=…`
  (per-repository maturity override, e.g. a staging repository that should
  offer betas). Any mirror URL works — artifacts are hash-verified.
- **Minimum trust tier** — site default: Tier 2 (source-verified) or
  Tier 3 (human-reviewed)
- **Minimum release maturity** — stable only (default), or down to release
  candidates, betas or alphas; a pre-release that is offered is marked as
  such in the catalogue
- **Release cooldown** — sit out the first N hours/days of every release
- **Days without a complete advisory check**: after this many days (3 by default) administrators get one notice that the site is not being checked, and the security check reports it

Upgrading from a single-repository version migrates the old Repository URL
setting to a `default|<url>` line automatically.

Upgrading from 0.5.x to 0.6.0 keeps the repository list as it is and converts the record of advisory notices already sent, so none is sent again.
