# Changelog

This library adheres to [Semantic Versioning](https://semver.org/) and [Keep a
CHANGELOG](https://keepachangelog.com/en/1.0.0/).

## Unreleased

- **Breaking:** Require PHP 8.4. CI now tests PHP 8.4, 8.5 and 8.6. Sites on PHP 8.2 or 8.3 can stay on Logger 2.x.
- **Breaking:** Stop requiring `mantle-framework/support`. A site that uses Mantle's helpers but relied on Logger to install them must now require the package itself.
- Support Monolog 3 alongside Monolog 2. Saved logs have the same structure with both. A site that moves to Monolog 3 must update its own handlers and processors, which receive a `LogRecord` instead of an array.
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
