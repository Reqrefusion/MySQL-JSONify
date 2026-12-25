# MySQL-JSONify

Turns a MySQL or MariaDB database into a JSON API, with a small admin screen.
Plain PHP, no framework and no Composer, so it also runs on shared hosting.

[Türkçe kısa anlatım](README.tr.md)

## Setup

Needs PHP 7.4+ with PDO MySQL, and MySQL 5.7+ or MariaDB 10.3+.

```
php tools/setup.php              # asks for your database, writes details.php
php -S 127.0.0.1:8000            # try it locally
```

Open `http://127.0.0.1:8000/index.php` for the admin screen, or
`api.php/<table>` for JSON. Without a command line, copy `details.php.templ` to
`details.php` and edit it. For the demo, import `mysql-jsonify.sql` first; its
users are `Nicklas766` / `pass1` (admin), `Jessica` / `pass3` (editor) and
`Steve` / `pass4` (user). Never use that
demo data on a public site.

The configuration can live outside the web folder: point the environment
variable `JSONIFY_CONFIG` at it. `.htaccess` protects private files on Apache.
**nginx ignores it**, so deny `details.php`, `*.sql`, `*.templ`, `.git`, `tests`
and `tools` there yourself.

## Reading

| Request | Result |
| --- | --- |
| `GET api.php/products` | all rows, up to `maxLimit` |
| `GET api.php/products/5` | one row, 404 if missing |
| `?select=product_name,price` | only these columns |
| `?order=price,desc;id` | sorted; `order=desc` alone means by id |
| `?limit=20&page=2` or `&offset=20` | one page |
| `?search=laptop` | text in any column |
| `?where[category]=Laptop&where[price][gt]=500` | all conditions must match |
| `?filter=Laptop,category,eq,AND;500,price,gt` | compact filter |

```json
{ "info": { "rowCount": 10, "tableRows": ["id", "price"], "page": 1, "limit": 2, "numberOfPages": 5, "id": "id" },
  "data": [ { "id": 1, "price": 600 }, { "id": 2, "price": 450 } ] }
```

Operators for `where` and `filter`:

| | | | |
| --- | --- | --- | --- |
| `eq` `neq` | equal, not equal | `cs` `ncs` | contains, does not |
| `lt` `le` `gt` `ge` | less, greater | `sw` `ew` | starts, ends with |
| `bt` `nbt` | between two values | `lk` `nlk` | LIKE with your own `%` |
| `in` `nin` | in a list | `is` `nis` | is NULL, is not NULL |

In `filter`, each part is `value,column,operator`. The `AND`, `OR` or `XOR`
that joins two parts goes at the end of the first one; `OR` is the default.
Prefer `where` or `search` for text typed by people: in `filter`, commas,
semicolons and words such as `and` have a meaning.

## Logging in

```
POST api.php/login      {"username": "...", "password": "..."}
```

Send the token from `info.login.token` with later requests:
`Authorization: Bearer <token>`. The older `POST api.php/users?statement=login`
and `?token=` still work, but tokens in URLs end up in server logs.

Changing or deleting a user, or their password, takes effect immediately.

## Writing

| Request | Result |
| --- | --- |
| `POST api.php/products` | add a row, answers 201 with the row |
| `PATCH api.php/products/5` | change the fields you send (`PUT` does the same) |
| `DELETE api.php/products/5` | delete the row |

Bodies are JSON or form data. JSON `null` empties a field. Instead of an id you
can use `where` or `filter` to change several rows; without any condition the
request is refused. If your host blocks PATCH and DELETE, use
`POST api.php/products?statement=update` (or `delete`) with the id in the body.
Fields that were not written are listed in `info.ignored`.

Errors look like `{"error": "message"}` with status 400, 401, 403, 404, 405,
409 (duplicate or still in use), 429 (too many logins), 500 or 503.

## Related tables

Relations are read from the foreign keys; relation tables are not listed as
paths. One row of a path brings what belongs to it:

| In the database | In the API and admin screen |
| --- | --- |
| relation table (`product_categories`: two foreign keys that form its key) | a list of names on both sides |
| table that hangs on one row (`prices.product_id`, unique) and is not a path | fields of that row |
| other foreign key | the id, shown by name in the admin screen |

```json
{ "id": 3, "name": "Apple iPhone 6", "price": "630.00", "categories": ["Apple", "Mobile Phone"] }
```

Send the same fields to write them: `{"categories": ["Laptop"], "price": 500}`.
Lists take names, or ids as numbers, and replace what was there.
`where[categories]=Laptop` means "has this category". Deleting needs
`ON DELETE CASCADE` on the foreign keys. A list is only shown to somebody who
may read those names. In `details.php`, `fields` renames or describes a
relation by hand, and `"auto" => false` switches it off for a path.

## Permissions

Permissions are built from the same kind of tables as everything else. Nothing
is allowed without a rule.

| Table | Holds |
| --- | --- |
| `resources` | the sections (path names, `*` for all) |
| `fields` | the fields of a section (`*` for all); a field cannot exist without it |
| `permissions` | a rule: one field, and `select`, `insert`, `update`, `delete` |
| `role_permissions` | which roles have the rule |
| `user_permissions` | which single users have the rule |

Each action is `no`, `own`, `all`, or NULL ("this rule does not say"). Users get
roles through `user_roles`. In the admin screen a rule is one form: choose the
field, tick the roles and users, set the four actions. Sections and fields are
filled in by the program when the screen loads.

Everybody has the role `everyone`, and `logged_in` after signing in.

**Which rule wins.** A rule for the user beats rules for their roles, which
beat `logged_in`, which beats `everyone`. About the same role, a named path
beats `*` and then a named field beats `*`; of two equal rules the stricter one
counts. With several roles the most generous one counts.

**`own`** needs to know whose a row is: `"owner" => "user_id"` (a column), or a
relation table:

```php
"owner" => array("through" => "user_products", "here" => "product_id", "user" => "user_id"),
```

**Details worth knowing**

- A field with `select` = `own`, next to fields with `all`, is missing from
  other people's rows and cannot be used to filter, sort or search.
- If one field in an update is `own`, the whole request only touches own rows.
- Deleting is about rows: only rules with field `*` count.
- Fields that give roles or ownership are never covered by `own`, and an "every
  field" rule on one path does not include them. Name them to allow them.
- Deleting the last administrator rule locks everyone out of the rules.

## Change log

Every change made through the API is written to `logs` in the same
transaction: who, when, table, row, old and new values, including relation
rows, rules, and rows removed by cascade. Passwords and `hashed` fields appear
as `***`. The log is read only through the API, for administrators unless a
rule says otherwise. Changes made directly in the database are not logged.

## API description

`api.php/openapi.json` describes the tables the caller may use, in OpenAPI 3
format. Import it into Postman, Insomnia or Swagger UI.

## Limits

- Tables whose primary key has several columns can be read and filtered, but
  not addressed by id.
- Relations over keys made of several columns are not read.

## Tests

```
TEST_DB=jsonify_test TEST_USER=root TEST_PASS=secret php tests/run.php
```

Use an empty database: the sample tables in it are replaced.

## License

MIT, see [LICENSE](LICENSE). Bundled: [firebase/php-jwt](https://github.com/firebase/php-jwt)
(BSD-3-Clause) and [Base62x](https://github.com/wadelau/Base62x).
