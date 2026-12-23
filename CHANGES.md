# Changes

Each release lists the issues it closes. Issue numbers refer to https://github.com/camp-registry/moodle-tool_camp/issues.

## 0.5.2

Alpha. Faults found in 0.5.1.

- Requests no longer carry the site's address. Every request sends the user agent `tool_camp/<release>` in place of Moodle's default, which includes the site's URL (#13).
- The install confirm page shows the SHA-256 that the download is checked against. It read a key the feed does not carry, so it failed with developer debugging on and showed no hash with it off (#14).
- The advisory email's plain-text part is complete. It was cut off at the first `<` of a version range. The HTML part is escaped, and the subject counts plugins, not advisories (#15).
- Two releases whose `$plugin->version` differ only after the decimal point are ordered by that number (#11).
- The browse and confirm pages show a release as its author wrote it, for example `v5.3-r2`, not Composer's form of it, `v5.3-patch2` (#16).
- Moodle 5.3 is declared as supported, and CI runs on it (#18).
- The plugin has unit tests and a fixture registry, and a failing test fails CI (#17).
