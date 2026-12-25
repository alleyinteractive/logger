# Changelog

This library adheres to [Semantic Versioning](https://semver.org/) and [Keep a
CHANGELOG](https://keepachangelog.com/en/1.0.0/).

## Unreleased

- **Breaking:** Require PHP 8.4. CI now tests PHP 8.4, 8.5 and 8.6. Sites on PHP 8.2 or 8.3 can stay on Logger 2.x.
- **Breaking:** Stop requiring `mantle-framework/support`. A site that uses Mantle's helpers but relied on Logger to install them must now require the package itself.
- Support Monolog 3 alongside Monolog 2. Saved logs have the same structure with both. A site that moves to Monolog 3 must update its own handlers and processors, which receive a `LogRecord` instead of an array.
- **Breaking:** `wp ai-logger` prints site logs with the WP-CLI method that fits their level. Debug logs only show with `--debug`, and warnings and errors go to STDERR. A logged error still doesn't stop the script.
- `wp ai-logger cleanup`: add `--dry-run`, `--max-age`, `--log-context`, `--level`, `--limit` and `--batch-size`, show progress, and report how many logs were deleted.
- `wp ai-logger cleanup --fast` deletes directly from the database, for clearing millions of logs.
- Recount terms once per cleanup instead of once per batch.
- Rename the WP-CLI commands. `wp ai-logger list` replaces `display` and `display-object`, and `wp ai-logger generate` accepts `--post` and `--term` instead of `generate-for-object`. The old names still work, with a warning.
- Add `wp ai-logger get <id>` and `wp ai-logger delete <id>...`.
- `wp ai-logger list`: add `--after`, `--before` and `--fields`, and read logs in batches.
- Make a single log easier to read: a summary at the top, wrapped and collapsible values with copy buttons, a button to copy the log as Markdown, and a link back to all logs.
- Show the backtrace as a story from the request to the log: grouped by plugin, with the hooks that WordPress ran in between. It's open where the site's own code started, and WordPress and package steps are collapsed. A button expands or collapses all steps. Use the `ai_logger_is_site_code` filter to change which files belong to the site.
- Save the names of the running hooks with a log. The values passed to them aren't saved.
- Save the code of the site's own steps in the backtrace, instead of the steps closest to the log.
- Highlight code without loading Prism from a CDN.
- Improve the list of logs: colored levels, where each log came from, repeats on a page collapsed, and a link to all logs with the same message. The filter lists the 100 most used contexts instead of all of them.
- Logs can no longer be edited or added by hand in the admin.
- Escape the data of logs displayed on a post or term.
- Add the `ai_logger_garbage_collector_cron_interval` filter.
- Fix expired logs that aren't published, such as drafts, never being deleted.
- Fix `wp ai-logger cleanup` repeating the same batch forever when a log can't be deleted.
- Fix example logs for a post or term saving to the wrong one.
- Fix empty columns when displaying the logs of a post or term.
- **Breaking:** `with_context()`, `with_handlers()`, `with_processors()`, `to_post()` and `to_term()` no longer change the shared logger. A log could be saved with another log's context, and logs for the site could end up on a post. Code that calls them only to set up the shared logger must use the `ai_logger_handlers` and `ai_logger_processors` filters instead.
- Fix backslashes being removed from saved logs, and from the objects that were logged.
- Fix logs with binary data that couldn't be read back.
- Fix an error when logging an enum or a read-only object.
- Fix `rotate()` deleting every log of a post or term, instead of only old ones.
- Escape nested context and extra values in the log details view.

## 2.7.1

- Garbage collector defers term counting so each log term is recounted once per batch, not once per deleted log.

## 2.7.0

- Garbage collector deletes expired logs oldest first so the oldest logs can no longer starve.
- Add the `ai_logger_garbage_collector_batch_size` filter for the scheduled per-run batch size (default 100).
- `wp ai-logger cleanup` frees memory between batches and accepts `--sleep=<seconds>`.

## 2.6.4

- Add basic Slack notification functionality.
-
## 2.6.3

- Add CLI command to display site logs.

## 2.6.2

- Fix issue with `spatie/backtrace` package.

## 2.6.1

- Release, no changes.

## 2.6.0

- Upgrade minimum PHP version to 8.2.
- Collapse internal calls to `do_action` and `apply_filters` in the log backtrace.
- Improve `CLI_Handler` to properly format the log message with colors.

## 2.5.0 - 2024-09-03

- Change the garbage collector to schedule a single recurring event to clean up logs instead of `wp_schedule_single_event`.

## 2.4.4 - 2024-08-26

- Display the relative time for the log.

## 2.4.3 - 2024-07-02

- Fix a serialization of closure error when using an exception in a log's context.

## 2.4.2 - 2024-06-28

- Fix an incorrectly named variable in the `Post_Handler` class.

## 2.4.1 - 2024-04-30

- Re-release of 2.4.1.

## 2.4.0 - 2024-04-30

### Added

- New filter `ai_logger_unrestricted_logging` to allow unrestricted logging
  without checking if the log was recently seen.
- Overhaul of the log backtrace display in the admin.

### Changed

- Bumped minimum PHP version to 8.1.

## 2.3.2

- Add return types to logger to appease `psr/log` v3.

## 2.3.1

- Renamed the main plugin file from `ai-logger.php` to `logger.php`.

## 2.3.0

- Dependency bumps.
- Drops support for PHP 7.4. Requires 8.0.
- Adding support for `psr/log` support for v1 through v3.
- Adds support for logging with default context (`ai_logger()->with_context(...)`).
- Improves log filtering in admin.

## 2.2.0

- Dependency bumps.

## 2.1.0

### Added

- Improve logger display in-WordPress.
- Adds `ai_logger_handlers` and `ai_logger_processors` filters to allow Monolog
  handlers and processors to be filtered.
- Adds `ai_logger()->to_post()` and `ai_logger()->to_term()` methods for easily
  creating a logger with a post/term handler

### Changed

- Implements `Psr\Log\LoggerInterface` on the `AI_Logger\AI_Logger` class to
  allow the logger to support DI against the logger interface.
- Moved to GitHub actions for continuous integration.
- Switches to Mantle Framework for unit testing.

## 2.0.0

### Added

- Provides a helpful `ai_logger()` and maintains the existing `ai_logger_insert` hook for inserting global post logs.
- Provides [better log display interface](https://github.com/alleyinteractive/logger/wiki/Viewing-Logs) and log meta box display for object-specific logs.

### Changed

- Moves Logger to a [Monolog-based package](https://github.com/alleyinteractive/logger/wiki/How-to-Use).
- Provides more [Log Handlers](https://github.com/alleyinteractive/logger/wiki/Log-Handlers) to use with Monolog

## 1.0.0

Initial release.
