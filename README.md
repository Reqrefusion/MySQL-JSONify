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
users are `Nicklas766` / `pass1` (admin) and `Steve` / `pass4`. Never use that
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

## Permissions

Every user has a level; **lower means more power** and 0 is the administrator.
Each path in `details.php` says which level is needed:

```php
"products" => array(
    "name" => "Shop_Products",       // the table
    "select" => 999, "insert" => 1, "update" => 1, "delete" => 1,
    "owner" => array("column" => "user_id", "bypassLevel" => 0),
),
```

With `owner`, everyone above `bypassLevel` can only add, change and delete rows
that carry their own user id. Add `"read" => true` to limit reading as well.
**Leaving out `select` makes a path public**; leaving out a write makes it
admin-only. Other options (`hidden`, `hashed`, `notUpdate`, `key`) are explained
in `details.php.templ`.

## API description

`api.php/openapi.json` describes the tables the caller may use, in OpenAPI 3
format. Import it into Postman, Insomnia or Swagger UI.

## Limits

- Tables whose primary key has several columns can be read and filtered, but
  not addressed by id.
- There are no joins; create a database view and offer that instead.

## Tests

```
TEST_DB=jsonify_test TEST_USER=root TEST_PASS=secret php tests/run.php
```

Use an empty database: the sample tables in it are replaced.

## License

MIT, see [LICENSE](LICENSE). Bundled: [firebase/php-jwt](https://github.com/firebase/php-jwt)
(BSD-3-Clause) and [Base62x](https://github.com/wadelau/Base62x).
