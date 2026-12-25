# Changelog

## 5.0.0

### Changed
- Numeric permission levels are replaced by a permissions table with rules per
  path, field, role and user.
- Roles are a table, linked to users through a relation table.
- Sections, fields, rules and who has them are related tables.

### Added
- Relations are read from foreign keys and shown as fields of one row.
- A change log of every write (`logs`).

### Upgrading from 4.0.0
A configuration with the old settings is refused. If the 4.0.0 setup tool made
your login table, first rename it: `RENAME TABLE jsonify_users TO users;`. Then
run `php tools/setup.php` with a new configuration file to create the roles,
rules and log tables, give your administrators the `admin` role in
`user_roles`, add your rules, and compare `details.php.templ`.

## 4.0.0

### Fixed (problems in 3.0.0)
- `index.php` and `table.php` answered 404 and could not be used at all.
- Users could add rows in another user's name, or give their rows away.
- Ownership rules did not cover deleting, and were skipped without a user id.
- `POST ?statement=update` without an id inserted a row.
- After `POST ?statement=update`, the answer listed the table even to callers
  without permission to read it.
- An id such as `5abc` was read as 5.
- Hidden columns could still be filtered and sorted by.
- Passwords written through the API were stored as plain text.
- The template `serverKey` was accepted; it is now refused.
- `order=desc` without a column had no effect; some parameters caused a 500.
- Browsers on other sites could not read error answers (CORS).

### Added
- Admin screen in `index.php` (English and Turkish), without outside scripts.
- `tools/setup.php`, which creates the configuration.
- `Authorization: Bearer`, `POST api.php/login`, and a limit on wrong passwords.
- `/table/id` addresses, PATCH, `search`, `where[column][operator]`.
- `api.php/openapi.json`, limited to what the caller may do.
- `owner`, `hashed` and `maxLimit` options; `JSONIFY_CONFIG`.
- Old plain-text passwords become hashes at the next login.
- Test suite and a GitHub Actions workflow.

### Changed, please check when upgrading from 3.0.0
- `serverKey` must have at least 32 characters. Everybody has to log in again.
- One request returns at most `maxLimit` (1000) rows.
- Changing or deleting an id that does not exist, or is not yours, gives 404.
- Unknown columns and malformed filters give 400 instead of being skipped.

## 3.0.0 — Security hardening & rewrite

### Security (critical)
- **SQL injection fixed everywhere.** INSERT, UPDATE and DELETE previously
  concatenated request values into SQL via a home-grown escaper
  (`sqlStringEscaper`/`addStartEndSingleQuote`) and `updateOrganizer`. All
  statements are now PDO prepared statements with bound values. The `filter`
  parser also binds every search value instead of inlining it.
- **Missing authorisation on writes fixed.** POST/PUT/DELETE could be executed
  with no token at all (the permission check only ran for GET). Every
  operation now goes through a single authorisation check before any SQL runs.
- **Identifier safety.** Table/column names are validated against the live
  schema and quoted with back-tick escaping; schema lookups use bound
  `INFORMATION_SCHEMA` queries instead of string interpolation.
- **Password handling.** Login now uses `password_verify()`/`password_hash()`
  (bcrypt) with a constant-time fallback for legacy values. The HMAC header
  token uses HMAC-SHA256 with `hash_equals()` instead of MD5 + `strcasecmp()`.
- **Sensitive columns.** A per-path `hidden` list keeps columns such as
  `password` out of every response and out of `select`.
- **No information leakage.** `display_errors` is off by default; SQL strings,
  stack traces and the list of valid params/paths are never returned. Errors
  are logged server-side and answered with a generic JSON message.

### Fixes
- Comparison operators `lt`, `le`, `ge`, `gt` were mapped to the wrong SQL
  symbols (e.g. `lt` produced `>`); they now produce the correct operators.
- PUT and DELETE now refuse to run without an `id`/`filter` condition instead
  of risking a full-table write.
- Ownership (`ifUpdate`) and column (`notUpdate`) policies are now enforced on
  both POST-update and PUT paths.
- Null-safety issues that produced PHP deprecation notices on normal requests
  are resolved.

### Added
- Proper HTTP status codes (200/201/400/401/403/404/405/500/503).
- Optional CORS support via `allowOrigin`, including OPTIONS pre-flight.
- `.htaccess` blocking direct access to `details.php`, SQL dumps and other
  non-public files; expanded `.gitignore`.
- `SECURITY.md` and this changelog.

### Changed
- Sample data (`mysql-jsonify.sql`) uses InnoDB + utf8mb4, hashed passwords and
  integer authority levels (0 = admin, 1 = user).
- Demo pages (`index.php`, `table.php`) escape all output and build the table
  with text nodes to prevent XSS; jQuery is loaded from a pinned CDN with SRI.
- Configuration template documents the authority model and secure defaults.

### Backwards compatibility
- The request/response contract is unchanged for reads: same paths, same query
  parameters, same `{ "info": ..., "data": ... }` shape.
- Writes now require authorisation. To reproduce the old open-demo behaviour,
  lower `guestLevel` (or a path's operation level) deliberately in
  `details.php`.
