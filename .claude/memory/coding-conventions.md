# Coding conventions

- **PHP**: Tabs for indentation, Allman brace style (opening braces on new line), `else`/`catch`/`finally` on new line
- **PHP version**: 8.3 minimum (`composer.json` requires `>=8.3`)
- **SCSS**: 2-space indentation
- **JS**: 4-space indentation, double quotes, semicolons, Allman brace style
- **JSON**: Tab indentation
- **Line length**: 120 characters max
- **Namespace**: `Akeeba\Panopticon\{Component}` with PSR-4 autoloading from `src/` and `user_code/`
- **Security guard**: All PHP files start with `defined('AKEEBA') || die;`
- **License header**: Every PHP file has a `@package panopticon` / `@copyright` / `@license` docblock

## Database values change type with the driver

Both `mysqli` (default) and `pdomysql` are supported, and they disagree:

| Value | `mysqli` | `pdomysql` |
|-------|----------|------------|
| Integer column read from a row or model | string | int |
| ID after saving a new record (`insertid()`, `getId()`) | int | string |

**Why:** `$task->last_exit_code === Status::EXCEPTION->value` is always false on `mysqli` for a loaded model.

**How to apply:** cast before a strict comparison, a `match`, a strict `in_array()` or an `int` parameter in a
`strict_types` file: `(int) $task->last_exit_code === Status::EXCEPTION->value`. Comparing two values both loaded from
the database needs no cast.
