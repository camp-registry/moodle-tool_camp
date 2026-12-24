# Changes

Each release lists the issues it closes. Issue numbers refer to https://github.com/camp-registry/moodle-tool_camp/issues.

## 0.6.0

Alpha. Security advisories: how an installed plugin is matched, what is stored, how administrators are told, and where it is shown.

- An installed plugin is matched by its `$plugin->version` where the advisory lists version numbers, and otherwise by its release against the range as the advisory wrote it. A release named in the `-rN` style, such as `v5.2-r1`, is now matched. A plugin that an advisory names and that cannot be compared, for example one with no release string, is reported as "could not be checked" in the task output, in a notice and on the advisories page (#19).
- In a release suffix a run of digits is compared as a number, so `-r10` is later than `-r9`. A suffix that names a pre-release (`alpha`, `beta`, `rc`) puts a release below the same numbers without a suffix, so `<1.2.0` covers `1.2.0-beta1`. Any other suffix, such as `-r2`, stays above (#45).
- A feed that could not be fetched or read is no longer reported as "no advisories". The task output names the repository and the reason, the task ends as failed, and what the other repositories published is still compared and notified. After a number of days without a complete check, a new setting that is 3 by default, administrators get one notice that the site is not being checked. Moodle runs a task that failed last time with developer debugging on: in such a run a plain http repository line is not used, and a debugging note shows neither a repository's access token nor a password in its address (#21).
- There is one notice for each advisory and plugin. What a check found is stored in a table, keyed by advisory and plugin and not by the name the site gave the repository. An entry is cleared when the plugin is updated or removed, so a later return to an affected version is notified. The upgrade converts the record of notices that 0.5.x sent, so none is sent again (#25).
- A notice says what to do: "Update to X or later" when the advisory has a fixed version, and that no fixed version is available when it has none. A withdrawn release gets a notice of its own, which says that it is not a security issue (#24).
- Notices are sent through Moodle's messaging, as a web notification and an email by default. Each administrator can change that in their notification preferences (#22).
- The subject of a notice gives the site's name as it is written. It was HTML-escaped, so `&` arrived as `&amp;` (#44).
- New page, Site administration > Plugins > Admin tools > CAMP advisories: the advisories open on this site, the advisories the repositories published most recently, and the state of the check, with a button to run it. Reports > Security checks has a new check, "CAMP advisories". Neither makes a debugging note about a repository line or an advisory range it cannot read (#23).
- A new install has https://camp-registry.org in its repository list. A site that upgrades keeps its list, including an empty one. With no repository in use, the plugin's pages show a warning with a link to the settings, the task output says the check did not run, and the security check reports it. The settings page says what the plugin fetches and how to stop it (#20).

## 0.5.2

Alpha. Faults found in 0.5.1.

- Requests no longer carry the site's address. Every request sends the user agent `tool_camp/<release>` in place of Moodle's default, which includes the site's URL (#13).
- The install confirm page shows the SHA-256 that the download is checked against. It read a key the feed does not carry, so it failed with developer debugging on and showed no hash with it off (#14).
- The advisory email's plain-text part is complete. It was cut off at the first `<` of a version range. The HTML part is escaped, and the subject counts plugins, not advisories (#15).
- Two releases whose `$plugin->version` differ only after the decimal point are ordered by that number (#11).
- The browse and confirm pages show a release as its author wrote it, for example `v5.3-r2`, not Composer's form of it, `v5.3-patch2` (#16).
- Moodle 5.3 is declared as supported, and CI runs on it (#18).
- The plugin has unit tests and a fixture registry, and a failing test fails CI (#17).
