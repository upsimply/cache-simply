# Valkey Simply

A small, self-hosted web UI for Redis and Valkey, built to sit next to a hosting control panel the way phpMyAdmin does: the panel signs the user in with a one-time link, and the session can only ever reach the one instance that link was issued for.

- Browse and search keys with `SCAN` (text or glob patterns, type filter)
- View and edit strings, hashes, lists, sets, sorted sets and streams
- JSON and PHP-serialized values are decoded for reading (classes are never instantiated); binary data is shown and edited as base64
- Rename, set or remove TTLs, delete one key, a selection, or everything matching a pattern
- Export to JSON (re-importable) or a `redis-cli` script; import JSON, skipping or replacing existing keys
- Server overview: memory, hit rate, evictions, keys per database
- The URL records the search, type filter, database, open key and its page, so a reload lands on the same view, and every tab can work in a database of its own
- No build step, no runtime dependencies: plain PHP 8.3+, phpredis, and a vendored copy of Alpine.js (its CSP build)

## Requirements

- PHP 8.3 or newer with the `redis` (phpredis), `mbstring`, `session` and `sodium` extensions
- Redis 6.2+ or Valkey 7+
- A web server that serves only the `public/` directory

## Install

Download the zip from the [latest release](https://github.com/upsimply/valkey-simply/releases/latest). It holds only the files a server needs, inside a single `valkey-simply/` directory:

```sh
version=1.0.0
curl -fsSLO "https://github.com/upsimply/valkey-simply/releases/download/v${version}/valkey-simply-${version}.zip"
curl -fsSLO "https://github.com/upsimply/valkey-simply/releases/download/v${version}/valkey-simply-${version}.zip.sha256"
sha256sum -c "valkey-simply-${version}.zip.sha256"
unzip -q "valkey-simply-${version}.zip" -d /var/www
cd /var/www/valkey-simply && cp .env.example .env
```

Cloning the repository works too, but brings the tests and CI files along.

### With Composer

The app doesn't need Composer, but it can be installed with it:

```sh
composer create-project upsimply/valkey-simply /var/www/valkey-simply
```

This installs the runtime files and leaves out the tests, examples and CI files, like the release zip. It also copies `.env.example` to `.env`, sets the storage directories to `0700`, and generates `vendor/autoload.php`. When that file exists, `bootstrap.php` uses it instead of its own autoloader, so any package you add with `composer require` is also available in `config.php`. `vendor/` sits outside `public/`, so the web server never serves it.

Composer checks the PHP extensions of the CLI PHP. If only PHP-FPM has phpredis, add `--ignore-platform-req=ext-redis`. The app checks its requirements again when it runs.

`create-project` doesn't update an existing install. To upgrade, install the new version into a fresh directory, copy `.env`, `config.php` (if you have one) and `storage/sessions/` across, then swap the two directories.

### As a Composer dependency

To pin Valkey Simply alongside other packages, for example in your control panel's repository, require it instead:

```sh
composer require upsimply/valkey-simply
```

Composer replaces the whole `vendor/upsimply/valkey-simply/` directory on every update, so keep your configuration and state outside it. Set `VALKEY_SIMPLY_HOME` in the real environment (the PHP-FPM pool's `env[...]`, see [`examples/php-fpm.conf`](examples/php-fpm.conf)) to a directory that holds `.env`, `config.php` and `storage/`:

```sh
mkdir -p /etc/valkey-simply/storage/sessions /etc/valkey-simply/storage/sso-tokens
cp vendor/upsimply/valkey-simply/.env.example /etc/valkey-simply/.env
```

`VALKEY_SIMPLY_HOME` can't be set in `.env`, because it decides where `.env` is read from. Point the web server at `vendor/upsimply/valkey-simply/public`, and apply the permissions below to `/etc/valkey-simply/storage`. Composer doesn't run a dependency's scripts, so none of the `create-project` setup happens here.

### Permissions

Whichever way you installed it, make the storage directories writable by the PHP-FPM pool user and nobody else:

```sh
chown -R www-data:www-data storage
chmod 700 storage/sessions storage/sso-tokens
```

Point the web server at `public/`. There are examples for nginx and PHP-FPM in [`examples/`](examples).

## Configure

Configuration comes from three layers, each overriding the one before:

1. the defaults in `src/Config.php`
2. `VALKEY_SIMPLY_*` environment variables, read from `.env` and the real environment (the real environment wins)
3. `config.php`, if present (copy `config.example.php`)

The app was called Redis Simply until 2.0, and every variable is still read under its old `REDIS_SIMPLY_*` name where the new one is not set, so an existing `.env` keeps working. It connects to Redis exactly as before.

Most installs only need `.env`. The settings that matter:

| Variable | Purpose |
| --- | --- |
| `VALKEY_SIMPLY_SOCKET` | Unix socket to connect to. `{target}` is replaced by the target named in the sign-on token, e.g. `/run/valkey-simply/{target}.sock`. |
| `VALKEY_SIMPLY_HOST`, `VALKEY_SIMPLY_PORT` | Used when no socket is set. |
| `VALKEY_SIMPLY_TOKEN_DIR` | Where the control panel drops sign-on tokens. Defaults to `storage/sso-tokens`. |
| `VALKEY_SIMPLY_TOKEN_TTL` | Seconds a token stays valid. Default 60. |
| `VALKEY_SIMPLY_SSO_ISSUE_URL` | The panel page `sso.php?start` sends the browser to, for a token bound to it. See below. |
| `VALKEY_SIMPLY_SSO_REQUIRE_BINDING` | `true` refuses tokens that are not bound to a browser. Default `false`. |
| `VALKEY_SIMPLY_SSO_MAX_ATTEMPTS`, `VALKEY_SIMPLY_SSO_ATTEMPT_WINDOW` | Sign-on attempts that may fail from one address within the window before it is answered 429. Default 20 in 300 seconds; 0 switches the limit off. A browser that holds a sign-on proof and brings a token may still try it. |
| `VALKEY_SIMPLY_PANEL_URL` | Linked from the signed-out page. |
| `VALKEY_SIMPLY_SESSION_SECURE` | Keep `true` in production; `false` only for local HTTP. |
| `VALKEY_SIMPLY_CONCURRENT_REQUESTS`, `VALKEY_SIMPLY_CONCURRENT_EXPORTS` | Requests one account may have running at once: the page's own short ones (default 3), and exports (default 1). One more is answered 429 with `Retry-After`; the page waits and sends it again. 0 switches a limit off. |
| `VALKEY_SIMPLY_EXPORT_BUDGET` | Seconds an export may run. Default 600; 0 for as long as it takes. An export that runs out of time ends at the key it got to and says so: the JSON stays valid and carries `"incomplete": true`, the `redis-cli` script ends in a comment. |
| `VALKEY_SIMPLY_LOCK_DIR` | Where the lock files that count an account's requests are kept, a handful per account. Defaults to `storage/locks`. |
| `VALKEY_SIMPLY_SESSION_SLOTS` | `true` keeps one session per account under `/s/<slot>/`, so two accounts open in two tabs do not replace each other. Needs a rewrite in the web server. Default `false`. See "One instance for many servers". |

See [`.env.example`](.env.example) for all of them.

## Signing users in

There is no login form. Your control panel authorises the user, writes a token file and redirects them. Each token is bound to the browser that asked for it, so a link can only be used by the person it was issued to:

1. The panel's "Open Redis" button sends the browser to `https://redis.example.com/sso.php?start`, with any parameters the panel needs to know which account is meant (`&account=42`).
2. Valkey Simply gives the browser a random proof in a cookie and sends it on to `VALKEY_SIMPLY_SSO_ISSUE_URL` with those parameters and `binding=<hash of the proof>`.
3. The panel checks that the user is signed in to the panel and that the account is theirs, then writes a token:
   1. Generate a random token: 32–64 bytes, hex-encoded.
   2. Write `<token-dir>/<token>` containing JSON, readable by the PHP-FPM pool:

      ```json
      {
        "target": "h42",
        "user": "panel",
        "password": "…",
        "db": 0,
        "prefix": "wp_abc:",
        "label": "example.com",
        "account": "42",
        "binding": "<the binding it was sent>"
      }
      ```

      | Field | |
      | --- | --- |
      | `target` | Required. `[A-Za-z0-9_-]{1,64}`. Substituted into `VALKEY_SIMPLY_SOCKET`. |
      | `user`, `password` | Redis ACL credentials. Omit `user` to authenticate with a password only. |
      | `db` | Database to open. |
      | `prefix` | Optional: open the key list filtered to keys starting with this. It is a starting filter, not a limit: see the security notes. |
      | `label` | Shown in the header. |
      | `account` | Optional. `[A-Za-z0-9_.-]{1,64}`: the account's lasting identity in the panel, such as its id. When present, the session slot and the account's request limit go by it alone. A token whose `account` is malformed is refused. |
      | `binding` | The `binding` parameter, exactly as received. The token is then spent only by the browser holding the proof. |

4. The panel redirects the browser to `https://redis.example.com/sso.php?token=<token>`. Never show the link or let it be copied.

The token is spent on first use, whoever opens it, and expires after `VALKEY_SIMPLY_TOKEN_TTL` seconds either way. The connection details stay in the server-side session. Nothing the browser sends can change which instance or socket a request uses.

Without the binding, anyone given a link can open it, and whoever issued it can sign someone else into their own instance. A token without `binding` is still accepted, so a panel can move to bound tokens at its own pace; once it binds every token, set `VALKEY_SIMPLY_SSO_REQUIRE_BINDING=true` to refuse any that are not.

[`examples/issue-token.php`](examples/issue-token.php) shows the panel side. If it is reached without a `binding`, it sends the browser to `sso.php?start` first, so the panel's existing button can keep pointing at it.

## One instance for many servers

By default one install sits on the server whose instances it opens. A single install can instead sit in front of many servers, without being able to reach any of them over the network: something else (an SSH tunnel manager, say) opens a Unix socket per sign-on, and the token's `target` says which one.

- Set `VALKEY_SIMPLY_SOCKET` to a path with a directory per sign-on, such as `/run/tunnels/valkey/{target}/valkey.sock`. A target is an identifier (`A-Z a-z 0-9 _ -`), never a path.
- Set `VALKEY_SIMPLY_SESSION_SLOTS=true`, so a person with two accounts open has a session for each. Sessions then live under `/s/<slot>/`, and the web server strips that prefix before PHP sees the path (`rewrite "^/s/[0-9a-f]{16}/(.*)$" /$1 last;` in nginx, see [`examples/nginx.conf`](examples/nginx.conf)). The slot comes from the token's `account`, so send one with every token: the account's id in the panel. Without it the slot comes from the token's `user` and `label`, and two accounts with the same label would share a session. The same account opened again takes the place of its earlier session. With this on, a session whose socket is gone has ended, and is told to open the app again from the panel.
- Set `VALKEY_SIMPLY_SSO_REQUIRE_BINDING=true`: with one hostname for every account, a sign-on link that worked in any browser would be worth stealing.
- Give the pool at least a few more workers than one account can hold: by default 4 (`VALKEY_SIMPLY_CONCURRENT_REQUESTS` and one export). With a session per account, an account is its slot, so every sign-on of one account shares the same places, whatever its target.
- Where the code is read-only, point everything that is written at a directory that is not: `VALKEY_SIMPLY_SESSION_PATH`, `VALKEY_SIMPLY_TOKEN_DIR`, `VALKEY_SIMPLY_SSO_THROTTLE_DIR` and `VALKEY_SIMPLY_LOCK_DIR`.
- Run the PHP-FPM pool with no network access at all (systemd's `RestrictAddressFamilies=AF_UNIX` and `IPAddressDeny=any`). The sockets are then the only thing it can reach, and each still asks for its account's password.

## Security notes

- There is no password form and no other way in than a token the panel wrote: set `VALKEY_SIMPLY_SSO_REQUIRE_BINDING=true` and every sign-on also has to come from the browser the panel issued it to. An address whose sign-on attempts keep failing is turned away for a few minutes (`VALKEY_SIMPLY_SSO_MAX_ATTEMPTS`); the address is the one the web server reports, so behind a proxy of your own pass the client's on. A request another site makes the browser send (an image, a script) is refused and not counted, and a browser holding a sign-on proof may still try its token from an address that is held back, so the limit cannot be used to lock someone else out. It then no longer stops a client that sends a proof cookie of its own with every guess: put a request limit on `sso.php` in the web server as well (`limit_req` in nginx).
- **Scope the Redis user.** The app never exposes a raw command console. Even so, give it an ACL user that cannot reconfigure the server, for example:
  `ACL SETUSER panel on >secret ~* &* +@all -@admin -@dangerous +info`
  That user can do everything this app does, but can't run `CONFIG`, `ACL`, `FLUSHALL`, `KEYS`, `DEBUG` or `SHUTDOWN`. Leave out `+info` and the server overview is hidden; the key browser works either way.
- **Give each account an instance of its own, or an ACL user of its own.** With `VALKEY_SIMPLY_SOCKET`, each token's `target` picks an instance, and a session reaches that one only. Without it, every session connects to the same `VALKEY_SIMPLY_HOST`, and the ACL user in the token is all that keeps accounts apart: give each account its own user limited to its own keys (`~acct42:*` rather than `~*`). A session can switch to any database number on its instance, and `prefix` only filters the key list it opens on, so neither separates accounts.
- The password is kept in the server-side session encrypted, under a key held only in a cookie of its own. The session file alone does not reveal it.
- Over HTTPS the session cookies carry the `__Host-` prefix and no domain, so a site on a sibling subdomain (another account's, on a shared server) cannot plant a session in the user's browser.
- The PHP-FPM pool is usually shared by every account on a server, so no account holds more than a few workers, or any of them for long: an account has one export running at a time, which ends after `VALKEY_SIMPLY_EXPORT_BUDGET` seconds wherever it got to, and three other requests (`VALKEY_SIMPLY_CONCURRENT_REQUESTS`), with one more answered 429 before it has done anything; an import is sent a batch of keys at a time, and a bulk delete works in short requests. An account is the session's slot where there is one per account, otherwise the token's `account`, and without one the token's `target`, `user` and `label` together. The export's time is looked at between keys, so a single key that takes longer is still written whole. Set `request_terminate_timeout` on the pool as a backstop (see [`examples/php-fpm.conf`](examples/php-fpm.conf)).
- Nothing read from Redis is ever passed to `unserialize()`. Serialized PHP values are shown by reading the format itself, so nothing in them is instantiated.
- Tokens are single-use, short-lived, bound to the browser that asked for them, and never logged by the app. Pages are sent with `Referrer-Policy: no-referrer`, so the token URL doesn't leak to other sites.
- Every change needs the session's CSRF token. Sessions end after `VALKEY_SIMPLY_SESSION_IDLE_TIMEOUT` seconds of inactivity, or after `VALKEY_SIMPLY_SESSION_LIFETIME` seconds regardless of activity.
- The Content-Security-Policy allows scripts only from this origin and has no `'unsafe-eval'`: the bundled Alpine.js is its CSP build (`@alpinejs/csp`), which never turns a string into code. Values are only ever rendered as text.

## Development

```sh
php -S 127.0.0.1:8080 -t public     # with VALKEY_SIMPLY_SESSION_SECURE=false in .env
php tests/run.php                   # unit tests only; CI also runs them against Redis 6.2–8 and Valkey 8
VALKEY_SIMPLY_TEST_SOCKET=/tmp/redis.sock php tests/run.php   # plus Redis integration tests
```

The Redis tests flush the database they use (`VALKEY_SIMPLY_TEST_DB`, default 15). Never point them at an instance that holds data you care about.

To get a session locally, drop a token into `storage/sso-tokens/` and open `/sso.php?token=…`:

```sh
t=$(php -r 'echo bin2hex(random_bytes(32));'); echo '{"target":"local"}' > storage/sso-tokens/$t; echo "http://127.0.0.1:8080/sso.php?token=$t"
```

## Releasing

Set the new version in `VERSION`, commit, then push a tag:

```sh
git tag v1.0.0 && git push origin v1.0.0
```

The release workflow runs the test suite, then builds `valkey-simply-<version>.zip` with `build/release.sh`: `bootstrap.php`, `src/`, `public/`, empty `storage/` directories, the example config, the README and the license. It refuses to publish if git files, tests or other development files end up in the archive. It attaches the zip and its SHA-256 checksum to a GitHub release. Tags with a suffix, such as `v1.1.0-rc.1`, are published as prereleases. You can build the same archive locally with `build/release.sh 1.0.0`.

## License

MIT. Alpine.js is bundled under its own MIT license, see `public/assets/vendor/alpine.LICENSE.md`.
