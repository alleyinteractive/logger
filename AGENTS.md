# Logger

A WordPress plugin that connects [Monolog](https://github.com/Seldaek/monolog) to WordPress. Logs are saved as `ai_log` posts, or in the meta of a post or term. This file is for coding agents and new contributors.

## Commands

```sh
composer install
composer phpcs      # coding standards
composer phpcbf     # fix coding standards
composer phpunit    # all tests
composer phpunit -- --filter CliTest
composer test       # coding standards and tests
```

- The tests install WordPress and need MySQL. Set `MANTLE_USE_SQLITE=1` to run them without it.
- Run them from the plugin's folder. The installer copies the current folder.
- Set your own `WP_CORE_DIR` when you run the tests of two checkouts at the same time.

CI tests PHP 8.4 to 8.6 with Monolog 2 and 3. To test Monolog 3 locally, in a copy of the plugin:

```sh
composer require "monolog/monolog:3.x-dev as 2.11.1"
```

CI also installs the plugin without development packages and runs `php tests/check-no-dev.php`.

## Where things are

| Path | What |
|---|---|
| `logger.php` | Plugin file and the public functions, such as `ai_logger()` |
| `inc/class-ai-logger.php` | The logger, and `with_context()`, `to_post()` and similar |
| `inc/handler/` | Where logs go: posts, meta, WP-CLI, Slack, Query Monitor |
| `inc/class-record.php` | Converts Monolog records to the saved array, and saves them |
| `inc/class-ai-logger-garbage-collector.php` | Deletes expired logs, for cron and `wp ai-logger cleanup` |
| `inc/class-cli.php` | The `wp ai-logger` commands |
| `inc/class-log-view.php` | Prepares a saved log for display |
| `inc/class-log-list.php` | The list of logs in the admin |
| `template-parts/`, `static/` | Templates, styles and scripts. There is no build step |
| `tests/doubles/wp-cli.php` | Stand-in for WP-CLI that records its output |
| `tests/fixtures/` | Example plugins that log from REST, cron, admin-ajax, hooks and more. `tests/BacktraceTest.php` runs them |

Classes load from `inc/` by WordPress file names: `AI_Logger\Log_View` is `inc/class-log-view.php`. Run `composer dump-autoload` after adding one.

## Rules

**Saved logs are a public format.** Sites read `ai_log` posts, their `ai_log_level` and `ai_log_context` terms, and the `_logger_record` meta directly. Don't change the structure. Old logs must keep displaying, including incomplete ones.

**Save records with `Record::save()`,** not with `add_metadata()`. WordPress removes backslashes from metadata, and changes logged objects.

**Support Monolog 2 and 3.** Handlers receive an array or a `LogRecord`. Call `Record::to_array()` first.

**Don't use Mantle in the plugin.** It's only installed for the tests.

**A log must never break the page or script that writes it.** For example, a logged error must not stop WP-CLI.

**Backtraces must work for any codebase.** Get a plugin's name from its path, never from a list. Leave a hook's name out if it isn't certain, and don't save the values passed to hooks.

**Escape logged values with `Log_View::escape()`.** They can contain anything. `esc_html()` leaves existing entities alone, so `&amp;` would display as `&`.

**Sites can have millions of logs.**
- Read and delete in batches, and call `wp_cache_flush_runtime()` between them.
- Query the statuses from `AI_Logger_Garbage_Collector::statuses()`, not every registered one. MySQL can then use the index for the order.
- Don't add a query to the list screen that reads every log.
- Recount terms once at the end, not per batch. Counting a level reads every log with it.
- `cleanup --fast` skips the hooks of other plugins. Keep it opt-in.

**Deleting must be exact.** Refuse a flag that is unclear, instead of falling back to a default that deletes more. Check what is left, instead of trusting `wp_delete_post()`.

**Everything in the admin must work by keyboard and on a phone.** Color is never the only sign of something.

## Making a change

1. Write a test that fails first.
2. Run `composer test`.
3. Check screens in a browser. The tests can't see styles or scripts.
4. Add a line to `CHANGELOG.md` under "Unreleased". Start it with **Breaking:** if sites must change something.
