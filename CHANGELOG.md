# Changelog

## Unreleased

### Fixed
- Fix code that’s deprecated in PHP 8.2 and later.

## 2.3.0 - 2026-12-28

### Changed
- Update Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.
- Change the Logs utility and log downloads to hide passwords, tokens and other sensitive values from people who aren’t admins.
- Change MCP log searches to also hide sign-in codes, webhook addresses, and names such as `DB_PASSWD` and `REDIS_AUTH`.

### Fixed
- Fix a medium-severity information disclosure vulnerability.
- Fix the Logs utility and Craft’s user permission screens failing when `storage/logs` contains a folder that PHP can’t open.
- Fix the log file picker showing no selection, or ignoring the file picked, after its text is cleared.
- Fix ticking or unticking a level or category during a search also changing the filters for values the search had left out.
- Fix a delete error staying on screen after the log file is deleted successfully on a second try.
- Fix the log viewer saying a log has no entries, without a way back, after paging past the end of a file that has become shorter.
- Fix searching the log file picker matching the server path in front of `@storage/logs`, which could leave every file listed.
- Fix “Select all” and “Deselect all” in the log viewer’s filter menus not being reachable by keyboard.
- Fix the log file picker saying no log files are available when a search doesn’t match any.
- Fix a log without levels or categories opening oldest first after sorting another log by **Level** or **Category**.
- Fix `timber_logs_list` and `timber_logs_search` not finding log files created after an `mcp/serve` session first read the logs.
- Fix `timber_logs_search` leaving out most of the last day when `to` is a date such as `yesterday` or `23 December 2026`.
- Fix MCP log searches masking method names and line numbers in stack traces when a class or file name contains a word such as “token” or “session”.
- Fix `timber_logs_search` not marking large gzip archives as `partial` when only their oldest entries were read.
- Fix `timber_logs_search` returning a source’s entries file by file instead of in date order when its files cover the same period.
- Fix MCP log searches holding two parsed files in memory at once when searching a source, which could exhaust PHP’s memory limit with large logs.
- Fix real-time updates refusing every new connection once `timber/logs/run` has been idle for longer than the database keeps connections open.
- Fix log entries from the same second showing oldest first when the log viewer is sorted newest first.
- Fix the Logs utility taking much longer to open as the number of log files grows.
- Fix gzip archives made by appending or joining several only showing the entries from the first one.
- Fix a link such as `current.log` changing which permissions and included or excluded log files setting apply to the log it points to.
- Fix logs that logrotate rotates hourly, such as `web.log-2026122415`, not being listed.
- Fix `timber/logs/watch` leaving its `tail` processes running after it’s stopped on macOS, or after it stops because `timber/logs/run` isn’t running.
- Fix MCP text searches being several times slower when an environment variable holds a long secret, such as a private key.
- Fix the log viewer showing one entry per page when the pagination limit was set to 0 before upgrading.
- Fix the settings page not saying why it can’t save when the WebSocket port is invalid and real-time updates are off.
- Fix **Download all logs** showing a blank server error, without naming the file, when one of the logs can’t be read.
- Fix **Download all logs** running out of time on large sets of logs and leaving temporary copies behind.
- Fix sorting a large log by message running out of memory.
- Fix job IDs in queue worker output showing as log levels.
- Fix log lines that start with a file name or domain losing it from the message.
- Fix log messages showing only their end, and stack traces being scrambled, when the control panel language reads right to left.
- Fix text selected in a log row being cleared before it can be copied.
- Fix MCP log searches holding earlier results in memory, which could end a session after a few searches of a log with large entries.
- Fix real-time updates only working for one site at a time when several run on the same machine. Restart `timber/logs/run` and `timber/logs/watch` after updating.
- Fix the Logs utility saying “User not authorized to view this log” to people who can view every log when the log file has been deleted.
- Fix interrupted **Download all logs** requests leaving their temporary files in place for good. The next download removes any that are more than a day old.
- Fix an open `mcp/serve` session ignoring changes to the included and excluded log files settings (Craft 5.12.2+).
- Fix the real-time update notice coming straight back after it’s clicked when viewing today’s `web` log in dev mode.

## 2.2.0 - 2026-12-02

### Added
- Added support for Craft’s MCP server (Craft 5.12+): admins can list log files and search or read log entries by level, category, date range and text with `timber_logs_list` and `timber_logs_search`, with sensitive values masked. See the [MCP docs](https://verbb.io/craft-plugins/timber/docs/v2/integrations/mcp).

### Changed
- Update the test runtime to Craft 5.12.

## 2.1.9 - 2026-11-29

### Changed
- Run focused checks on push and keep the full test suite available manually.
- Update Vite and the selector parser for documentation builds.

## 2.1.8 - 2026-11-24

### Changed
- The log viewer now tells an empty log file apart from a search or filter that matches nothing, and offers a “Clear filters” button for the latter.

## 2.1.7 - 2026-11-05

### Removed
- Remove npm audit from the test workflow.

## 2.1.6 - 2026-11-01

### Changed
- Standardise PHP test runtimes and CI checks.

## 2.1.5 - 2026-10-22

### Changed
- Updated Markdown-it to 14.3.3 and the frontend build toolchain to Vite 8.3.4.

## 2.1.4 - 2026-10-15

### Changed
- Updated Craft API usage to avoid deprecated calls.

### Fixed
- Fixed a low-severity information disclosure vulnerability.

## 2.1.3 - 2026-10-07

### Changed
- Require Verbb Base 3.0.20 or later so shared control-panel layouts use the current asset bundle namespace. ([verbb-base#3](https://github.com/verbb/verbb-base/issues/3))

## 2.1.2 - 2026-10-05

### Fixed
- Fixed a low-severity sensitive information exposure vulnerability.
- Fixed a low-severity deserialization of untrusted data vulnerability.

## 2.1.1 - 2026-10-02

### Changed
- Updated the required version of `verbb/base` to 3.0.19.

## 2.1.0 - 2026-09-29

### Added
- Add per-log-file view permissions, plus optional include/exclude lists, so users can be limited to specific log files ([#3](https://github.com/verbb/timber/issues/3)).
- Discover rotated, compressed, and `.txt` log files in `@storage/logs` (for example `web.log.1.gz`, `web.log-20260325.gz`).
- Parse common log line shapes by content (Craft 5, Craft 3, Monolog, Formie, bracketed timestamps, bare datetime). Unmatched lines stay visible instead of being dropped.
- Add a `modifyLogFiles` event so modules can add or remove log files from the catalog. Nested and event-added external logs are available for viewing and download, but not deletion.
- Add a `modifyLogParsers` event so modules can register custom line parsers and line-start patterns per log file.

### Changed
- Non-admin users require an explicit log-view permission as well as access to the Logs utility. Review user groups when upgrading; see [Upgrading from Timber 2.0](https://verbb.io/craft-plugins/timber/docs/get-started/upgrading-from-timber-2-0).
- Rebuild the Logs utility UI on [Plugin Kit](https://docs.verbb.io/plugin-kit/web/) with a searchable log picker and improved accessibility and responsive behaviour.
- Improve large-log performance with bounded reads, parsing, caching, filtering, pagination, and streamed downloads.
- Improve real-time updates for rotated, replaced, new, truncated, and removed log files, and load the live-update connection only when enabled.
- Route plugin settings through the plugin’s authorized settings controller.

### Fixed
- Fixed a high-severity object injection vulnerability.
- Fixed a low-severity improper link resolution vulnerability.
- Fixed a low-severity information disclosure vulnerability.
- Reject WebSocket ports outside the valid range.
- Report unreadable log files and deletion failures instead of presenting them as empty or successfully deleted.

## 2.0.5 - 2026-09-13

### Changed
- Normalize plugin settings.

## 2.0.4 - 2025-11-06

### Fixed
- Fix Craftagram log support.

## 2.0.3 - 2025-07-18

### Changed
- When deleting all logs, hidden files like `.gitignore` and `.gitkeep` are retained.

## 2.0.2 - 2024-09-07

### Added
- Add Craft Teams support for permissions.

### Changed
- Update English translations.

## 2.0.1 - 2024-05-26

### Fixed
- Fix an error with `verbb/parallel-process`.

## 2.0.0 - 2024-05-13

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.

## 1.0.4 - 2025-07-18

### Changed
- When deleting all logs, hidden files like `.gitignore` and `.gitkeep` are retained.
- Update English translations.

## 1.0.3 - 2023-12-28

### Fixed
- Fix lack of sanitizing of log file content.

## 1.0.2 - 2023-05-27

### Added
- Add custom logs for `ondemand`.
- Add support for Sprig log files.
- Add basic support for Craft 3 logs.

### Fixed
- Fix an error when trying to read Craft 3 log files.

## 1.0.1 - 2023-02-28

### Fixed
- Fix dev dependancies.

## 1.0.0 - 2023-02-22

### Added
- Initial release
