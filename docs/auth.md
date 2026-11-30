# Auth and rate limits

## Access

- There is one access level for the whole installation (`access` in the config):
    1. `public`: anyone can read and edit
    2. `public-read`: anyone can read, writing needs a login
    3. `private`: reading also needs a login
- There are two roles, `user` and `admin`. Each role has its own list of valid passwords. Admins can do everything users can, plus list and delete all pads.
- Several passwords per role are valid at the same time, which allows rolling password changes.
- Uploading images always needs a login, whatever the access level.
- Each person enters a display name, which is stored in `localStorage`. Names are not verified.

## Login cookie

`app/src/Auth.php`. There are no sessions.

- Logins use a long-lived cookie (up to 400 days, the longest browsers keep one). It is not a PHP session.
- Cookie payload: `role.key_id.issued_at.mac`.
    - `key_id` is a short fingerprint of the password hash that was used to log in.
    - `mac = HMAC-SHA256(server_secret, role | key_id | issued_at | password_hash)`; with [several sites](configuration.md#several-sites-on-one-installation) the tenant's tag comes first, so a cookie is valid only on the site that issued it, even when two tenants share the secret and a password (a copied `config.php`)
- On each request, the password hash is looked up by `key_id` in the current config and the MAC verified. No database lookup, no stored sessions.
- Removing a password from the config invalidates every cookie created with it (within the 15 s config cache), and the access generation in the channel names stops live updates on connections opened with it (see [Live sync](sync.md#nchan)). Rotating `server_secret` logs out everyone.
- Cookie flags: `HttpOnly`, `SameSite=Lax`, and `Secure` when the request came over HTTPS (directly or `X-Forwarded-Proto: https`), so a container also works over plain HTTP on a LAN.
- CSRF token: derived from the cookie, `HMAC(server_secret, "csrf" | mac)`. It is sent in the `X-CSRF-Token` header and checked with `hash_equals`.

## Rate limits

`app/src/Counter.php`. All limits are per client IP, with fixed time windows. Too many requests are answered with `429`.

| What                                                              | Limit                                                  |
| ----------------------------------------------------------------- | ------------------------------------------------------ |
| login attempts                                                    | 10 per 15 min                                          |
| new pads                                                          | 60 per hour                                            |
| updates from anonymous users (only possible with access `public`) | 600 per minute                                         |
| cursor/presence messages                                          | 3000 per minute (a browser sends at most 4 per second) |
| image uploads                                                     | 60 per hour                                            |

- With APCu (recommended for more than a handful of users), the counters live in APCu. Without it they live in the SQLite table `counters`, so the limits work either way. There, the high limits (cursor updates, anonymous edits) are counted by sampling: only every 10th request writes, adding 10, so they cost a tenth of the SQLite writes; logins and the other small limits are counted exactly.
- Housekeeping deletes expired counters.
- `rate_limits => false` switches them off; only the end-to-end tests do that, because all their requests come from one IP.
