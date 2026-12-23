# Operation

## Passwords

Logins last up to 400 days (the longest browsers keep a cookie). Each login stays tied to the password that was used for it.

- **Add a password:** append its hash (from `app/bin/hash-password`) to the list in `config.php`.
- **Change a password without locking anyone out:** add the new hash and hand out the new password. Remove the old hash once people have switched. Everyone still logged in with the old password is then logged out.
- **Change the user password regularly:** `app/bin/password-cycle 2` adds a new user password and keeps only the newest 2, so the one before still works for a while. It reads the password from stdin, so it can run from cron (`pwgen 16 1 | tee new-password | php app/bin/password-cycle 2`). It rewrites `config.php` like `rewrite-config`.
- **Revoke a leaked password at once:** remove its hash. Every login made with it stops working within 15 seconds (the config cache), and connections that are already open stop receiving live updates.
- **Log out everyone:** set `server_secret` to a new random value, for example from `php -r 'echo bin2hex(random_bytes(32)), "\n";'`.

## Pads

- By default there is no list of pads except for admins (`pad_list` in the [configuration](configuration.md#configphp) can show it to everyone logged in, or to everyone). Whoever has a pad's link can open it, as far as `access` allows. Each browser remembers the pads it has opened on the start page.
- Links carry the pad's title for readability (`/p/<id>/Sprint-planning`); only the id matters, so a link stays valid when the title changes.
- **Admins** see an "Admin" menu with "All pads" (a list with a search field for titles and text, with a delete button per pad) and "Delete this pad". If `pad_list` allows it, others get an "All pads" button on the start page and in the pad, with the same list without delete buttons, and with the search field if `pad_search` allows that too. Deleting removes the pad with its history and images, and cannot be undone. People who have the pad open see that it was deleted.
- **History:** a version is saved about a minute after someone stops typing. "History" in the toolbar shows the versions; restoring one is itself saved as a version, so it can be undone.
- **Presenting:** "Present" starts a presentation of the pad, with slides separated by a line containing only `---`. The presenter copies the viewer link for the audience; "Speaker view" opens a second window with the speaker notes (lines from `Note:` on), the next slide and a clock. The controls fade out while the mouse rests; `F` switches to fullscreen, and the arrow keys or Space change slides. Viewers follow along and can browse on their own; the "Follow presenter" checkbox brings them back. The presentation ends with "End presentation", or about 30 seconds after the presenter closes the tab.

What people can write in a pad: [Writing](writing.md).

## Updating

Pull the new version and run `make deploy` again (Docker: `docker compose pull && docker compose up -d`). Open browser tabs notice the new version and reload by themselves, after any unsaved typing has been saved; the same happens when the config changes. Database changes are applied automatically on the first request after the update. `app_data/` is never touched by a deploy.

## Backups

Back up the whole `app_data/` folder: `config.php`, `phpad.sqlite` and `uploads/` (with several tenants, those of each tenant folder).

The database may be in use while you copy it. Take a consistent snapshot with the `sqlite3` tool:

```bash
sqlite3 app_data/phpad.sqlite ".backup '/path/to/backup/phpad.sqlite'"
```

Or stop PHP-FPM first and copy `phpad.sqlite` together with any `phpad.sqlite-wal` and `phpad.sqlite-shm` files.

**Restoring:** stop PHP-FPM, put the files back into `app_data/`, start PHP-FPM again.

## What a crash can lose

With APCu, new edits wait in PHP-FPM's memory for about 2 seconds before they are written to the database together. If PHP-FPM restarts or crashes, those seconds are lost on the server. On a power cut, the database itself can also lose its last commits (up to about 30 s), because it does not force every write to disk. Open tabs get them back: after a reconnect, a tab compares its document with the server's and sends what is missing. Only edits that no open tab has any more are gone. Set `PHPAD_WRITE_BUFFER_SECONDS=0` to write every edit at once. Details: [Storage](storage.md).

Before restarting PHP-FPM yourself, let phPad write back what is waiting (the Docker container does this on its own):

```bash
curl -fsS -o /dev/null -H 'X-Phpad-Flush: 1' https://pad.example.com/api/me
```

## Troubleshooting

| Symptom                                                                                             | Cause and fix                                                                                                                                                                                                                                                              |
| --------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| "phPad is not configured correctly"                                                                 | `config.php` is missing or invalid (a syntax error names its line), or `app_data/` is not writable. The PHP error log names the exact problem.                                                                                                                             |
| Edits only appear after a reload; the status bar says "Offline, retrying"                           | Live updates are not getting through. Check that the vhost includes `snippets/nchan-sub.conf` and that `NCHAN_KEY` is set in the FPM pool. The error log shows `nchan publish ... failed, HTTP 403` for a wrong key and `HTTP 0` when nginx's publish port is unreachable. |
| "This pad does not exist"                                                                           | The pad was deleted, the database was reset, or the link is wrong.                                                                                                                                                                                                         |
| Pasting an image does nothing except a message                                                      | The message says why: uploads are switched off (`uploads.mode` is `off`, which `init-config` writes by default), the person is not logged in, or the pad is read-only for them.                                                                                            |
| Image upload fails with "larger than" or HTTP 413                                                   | Raise `uploads.max_bytes`, PHP's `upload_max_filesize`/`post_max_size` and nginx's `client_max_body_size` together.                                                                                                                                                        |
| Status bar shows "Saving…" for a while; HTTP 503 "The server is busy"                               | Many people are writing at once and the database was locked longer than 5 s. Nothing is lost: browsers keep the edits and retry.                                                                                                                                           |
| "Too many requests"                                                                                 | A rate limit was hit: 10 login attempts per 15 minutes per IP, plus limits on new pads, uploads and anonymous edits. Wait a few minutes.                                                                                                                                   |
| Everyone was logged out                                                                             | `server_secret` changed, or the password they logged in with was removed from `config.php`.                                                                                                                                                                                |
| The editor does not load after an update                                                            | Reload the page. Tabs that were open during a deploy reload by themselves the first time they need new code.                                                                                                                                                               |
| Live updates stop under load on a small Docker host; the kernel log says `nf_conntrack: table full` | Something else opens many short connections: phPad keeps one publish connection per PHP-FPM worker, and the Docker image publishes over a Unix socket. For a self-managed nginx, see [Installation](installation.md#4-php-fpm-pool).                                       |

Nothing is lost when nginx or nchan restart: every edit is saved first, and browsers catch up when they reconnect.
