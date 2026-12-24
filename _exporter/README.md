# Exporter: technical notes

> Moving a forum? Use the [guide](../README.md). This page is for developers.

Reads a XenForo 2 forum and writes a self-contained package. It finds the database through
XenForo's `src/config.php`. `src/Database.php` allows only `SELECT`, `SHOW`, `DESCRIBE` and `EXPLAIN`.

Output goes to `exporter_data/`, one level above the forum folder. If that is not writable, it falls
back to `_exporter/_data` and the console warns that this is inside the web root.

Work is done in short steps with the progress in SQLite, so it can be paused and resumed.

## Access

`login.php` lets in whoever is logged in to the XenForo admin panel as a super administrator. It is
the only file that loads XenForo. The login is checked again whenever the console is opened, and it
expires after an hour without use. The fallback is a token in `exporter_data/state/.access_token`.
Scripts can pass it as `?token=`.

## Command line

An alternative to the web console. No login is needed. Run it as the owner of the forum files, not as
root, and do not run it while the console is working.

| Command | What it does |
|---|---|
| `php _exporter/index.php` | Check the environment, print the token and paths |
| `php _exporter/run.php` | Export and create the package, or continue if interrupted |
| `php _exporter/run.php start` | Export everything again; finished packages are kept |
| `php _exporter/run.php status` | Show progress |
| `php _exporter/run.php reset --yes` | ⚠️ Delete all output, **including finished packages** |
| `php _exporter/validate.php` | Integrity report. Most accurate after the export |
| `php _exporter/build.php start` | Create the package again from a finished export |

The package is `exporter_data/export/xf_export_{time}_{hash}/`.

## Package format

| File | Content |
|---|---|
| `export_manifest.json` | List of volumes with sha256, and the import contract |
| `vol_000_meta.tar` | One `.jsonl` file per content type, and `manifest.json` |
| `vol_NNN_media.tar` | `files/`: attachments and avatars, up to 2 GB per volume |

- Attachments join on `attachment_id`, avatars on `user_id`. `staged_path` is relative to `files/`.
- Posts, messages and signatures are Markdown, converted from BBCode. Pages stay raw HTML.
- Placeholders resolved by the importer: `[[XF_ATTACH:id]]`, `[[XF_USER:id|name]]`, `[[XF_MEDIA:site:id]]`.
- `manifest.json → source` holds the old forum address and posts per page, used for redirects.
- `audit.jsonl` lists everything that could not be converted exactly.

## Tests

`tests/bbcode_test.php` and `tests/html_test.php` print conversions for review; they do not assert.
