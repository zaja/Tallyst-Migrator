# Importer: technical notes

> Moving a forum? Use the [guide](../README.md). This page is for developers.

A command-line tool, not a Flarum extension. It loads Flarum through `site.php` to use its database
connection, text formatter and settings, and writes with batched raw inserts. Model events do not
run, so no notifications or emails are sent.

## Commands

`php _importer/run.php <command>`

| Command | What it does |
|---|---|
| `status` | Progress, notes and folder paths |
| `all` | Verify, unpack and import everything. Skips finished phases, stops on the first error |
| `links [old-address …]` | `redirect-map` + `rewrite-links` |
| `redirect-map [old-address …]` | Write `redirects.jsonl` and load it into `tallyst/xf-redirect` if enabled |
| `rewrite-links` | Rewrite old links in posts, messages and signatures, re-rendering them from the export |
| `groups` … `recount` | Run one phase |
| `reset` | Forget the progress; Flarum is not touched |
| `reset-posts` | Empty the posts and that phase only |
| `reset-flarum --yes` | Delete all content, files and users except id 1 |

## Phases

`groups → users → avatars → signatures → tags → pages → discussions → attachments → posts → dialogs → likes → recount`

| Phase | Notes |
|---|---|
| groups | XenForo groups 1–4 map to Flarum's built-in groups; others are matched by name or created |
| users | Merged with a Flarum user of the same username, otherwise created. A Flarum admin is merged only with a XenForo admin. Rejected and disabled accounts are suspended. Bcrypt passwords carry over, others need a reset. Bans keep their end date. Only real XenForo admins become Flarum admins |
| tags | Three forum levels become two. A forum not visible to everyone becomes a restricted tag, visible to the same groups. Access given to individual members must be set by hand. Needs `flarum/tags`; the importer refuses to run without it, because private forums would become public |
| pages | Pages with a PHP callback are skipped |
| discussions, posts | Deleted → hidden. Moderated → awaiting approval, or hidden without `flarum/approval` |
| attachments | Copied to `public/assets/files/migrated/`. Runs before posts, which embed them |
| posts | Attachments that were not placed in the text are added at the end of the post |
| dialogs | All messages between the same two people become one conversation, if both ever wrote. One-way messages and group conversations are skipped. Titles are shown above the message where the subject changes |
| likes | Positive reactions on posts only |
| recount | Counters, last posts, cache |

## IDs

Flarum ids equal XenForo ids, which is what makes redirects simple. Exceptions:

- A XenForo user whose id already belongs to a different Flarum user gets a new id (`idmap` in the state database).
- An existing tag that uses a needed id, such as the default *General*, is moved.

## Files

Everything lives in `flarum_import/`, next to the Flarum folder. Change it with `XFIM_HOME`.

| Folder | Content |
|---|---|
| `incoming/` | The uploaded export |
| `blob/` | The unpacked export (`XFIM_BLOB_DIR` to move it) |
| `state/` | SQLite: progress, id map, attachment map, notes |
| `logs/` | Logs |

## Test

See [dev/README.md](../dev/README.md).
