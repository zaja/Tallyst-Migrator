# Advanced

You do not need this page for a normal move: follow the [guide](README.md).

- [Problems and solutions](#problems-and-solutions)
- [Export from the terminal](#export-from-the-terminal)
- [Start over](#start-over)
- [Moving to a new domain](#moving-to-a-new-domain)
- [Redirects without Composer, or later](#redirects-without-composer-or-later)
- [What is not imported](#what-is-not-imported)
- [For developers](#for-developers)

---

## Problems and solutions

### Export

**The exporter does not recognize my login.** Log in to the admin panel (`admin.php`) as a super
administrator, in the same browser. If that does not help, choose *Use an access token instead*. The page
shows which file contains the token. The file is hidden, so turn on hidden files in your FTP program.

**The export stops with "Access check needed".** Cloudflare or a similar service is checking your browser.
Reload the page and click the green button; nothing is lost. If it keeps happening, turn off *Under Attack*
mode for a while, or [export from the terminal](#export-from-the-terminal).

### Import

**"Export not found".** The files are not directly in `flarum_import/incoming/`, or
`export_manifest.json` is missing.

**"MISMATCH".** A file was damaged on the way. Upload it again.

**It runs out of memory.** Run `XFIM_MEMORY_LIMIT=1G php _importer/run.php all`

**The connection drops.** Run the import in the background:

```bash
nohup php _importer/run.php all > import.log 2>&1 &
```

**Is it finished, and what was skipped?** Run `php _importer/run.php status`. Every step should say `done`.
The notes below the table say what was skipped and why.

### After the import

**My admin account is there twice.** The accounts are merged only if the Flarum admin has the same username
as an administrator in XenForo. Set the username before the import, or [start over](#start-over).

**A private forum is visible only to admins.** In XenForo, some members were blocked from it individually,
which Flarum cannot do. Choose who sees it in the Flarum admin under **Permissions**.

**An old link does not work.** See what the forum does with it:

```bash
php flarum redirect:test "/threads/some-title.123/"
```

**Files from private messages disappeared.** Do not run `php flarum fof:upload --cleanup`. It checks only
posts, so it deletes files that are used only in private messages.

---

## Export from the terminal

Best for large forums: it does not need an open browser. In the XenForo folder, as the user who owns the
forum files (not root), run:

```bash
php _exporter/run.php
```

If it is interrupted, run it again and it continues. At the end it shows the folder with the files to copy.

---

## Start over

For example, if you forgot to turn on an extension. Turn it on, then empty the forum and import again:

```bash
php _importer/run.php reset-flarum --yes
php _importer/run.php all
```

> ⚠️ `reset-flarum` deletes **all** posts, files and users except the first admin. Settings stay.

---

## Moving to a new domain

1. Look at the output of `php _importer/run.php links`. If the old domain is not listed under
   *Known domains*, add it:

   ```bash
   php _importer/run.php links old-forum.com
   ```

   If the forum was in a folder, include it: `old-forum.com/community`
2. Keep the old domain and point it to the new server, with a valid certificate. Otherwise its links have
   nowhere to go.

---

## Redirects without Composer, or later

Without the extension, `links` still fixes the links inside posts. Only links from Google and other sites
do not work.

You can add the extension later. Then load the old addresses with this command, which does not touch posts:

```bash
php _importer/run.php redirect-map
```

It needs the `flarum_import` folder, so do this before cleaning up.

**Do not run `links` on a forum that is already open.** It rewrites posts from the export, so if a member
has edited a post that contains an old link, the edit is lost.

---

## What is not imported

- Private messages if only one of the two people ever wrote, and conversations with more than two people.
  All messages between the same two people become one conversation.
- Profile posts, polls and trophies
- Negative and neutral reactions. Positive ones become likes.
- Passwords from very old accounts, such as those imported into XenForo from vBulletin. Those members use
  *Forgot password* once.
- Permissions other than who can see a forum

Forums nested three or more levels deep become two levels.

---

## For developers

- Technical notes: [exporter](https://github.com/zaja/Tallyst-Migrator/blob/main/_exporter/README.md), [importer](https://github.com/zaja/Tallyst-Migrator/blob/main/_importer/README.md),
  [redirect extension](https://github.com/zaja/Tallyst-Migrator/blob/main/_redirect/README.md)
- [Local development environment](https://github.com/zaja/Tallyst-Migrator/blob/main/dev/README.md)
