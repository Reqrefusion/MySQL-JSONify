# Security

Please report vulnerabilities privately to the maintainer, not in an issue.

## Before going live
1. Use HTTPS. Passwords and tokens are readable without it.
2. Check that `details.php` cannot be opened in a browser. `.htaccess` handles
   this on Apache only.
3. Go through `permissions`, above all the rules for `everyone`,
   `logged_in` and `*`.
4. Give the API its own MySQL account, limited to the tables it needs.
5. Do not use the sample users, and do not create a `.debug` file.
6. Delete `index.php` if you do not need the admin screen.

## Known limits
- Only wrong logins are limited, not other requests. Counters live in the temp
  folder of one server, per IP address. Behind a proxy, all visitors may share
  one address unless the web server restores the real one.
- A token works until it expires (6 hours by default); logging out only removes
  it from the browser. Changing the password ends all sessions.
- The optional server header pair does not expire. Change `serverKey` to
  replace it.
- This code has automated tests but has not had an independent security review.
