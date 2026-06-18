# Administrator's Manual — Flarum Importer

Quick instructions on how to import your whole forum into Flarum: from setting up
the tool to checking the result. The importer runs in the **terminal (SSH)** — the
same access you already use to install and run Flarum.

> **What this tool does:** it takes the export package produced by the exporter
> (users, threads, posts, attachments, avatars, messages, pages, reactions…) and
> **writes it into your Flarum database**. Unlike the exporter (which only reads),
> the importer **writes** — so back up your database first (see below).

> **One command does it all:** `php _importer/run.php all` verifies the package,
> unpacks it, and imports every phase in order. The steps below explain the setup
> around that.

---

## Before you start

- **A working Flarum 2 site** (the importer borrows its database, formatter and
  settings — it needs Flarum installed and configured).
- **Shell (SSH) access** to the server.
- **The export package** from the exporter: `vol_*.tar` files + `export_manifest.json`.
- **A database backup** (the importer writes to Flarum):
  ```bash
  mysqldump -u USER -p YOUR_DB | gzip > backup_before_import.sql.gz
  ```
- **Optional Flarum extensions** for richer content (each matching phase is skipped
  automatically if its extension isn't installed):

  | Content | Needs extension |
  |---------|-----------------|
  | Attachments | `fof/upload` |
  | Private messages | `flarum/messages` |
  | Likes | `flarum/likes` |
  | Tags / categories | `flarum/tags` |
  | Signatures | `fof/signature` |
  | Static pages | `fof/pages` |

---

## Step 1 · Set it up on the server

1. Unzip the downloaded **ZIP** — you'll get a folder called `_importer`.
2. Move the entire `_importer` folder into your **Flarum web root** — the folder that
   contains `site.php` (the same place Flarum itself lives). Use FTP, the cPanel file
   manager, `scp`, etc.
3. That's it — nothing to configure by hand. The tool finds the database and settings
   on its own from Flarum.

> The first time you run any command, the tool automatically creates a single
> **`flarum_import`** folder (one level above the web root) with these subfolders —
> **out of reach of the web**, for security:
>
> ```
> flarum_import/
> ├── incoming/   # you upload the export package here
> ├── blob/       # the unpacked working content (created automatically)
> ├── state/      # progress database (so it can resume)
> └── logs/
> ```

---

## Step 2 · Initialize and see the paths

Open a terminal (SSH), go to the Flarum web root, and run:

```bash
php _importer/run.php status
```

This creates the `flarum_import` folder and prints the exact paths, including where
to upload the export. There is **no password/token** — the importer is CLI-only and
relies on your normal shell access.

---

## Step 3 · Upload the export package

Put **all** the export files into the `incoming/` folder shown by `status`:

```
flarum_import/incoming/
├── export_manifest.json
├── vol_000_meta.tar
├── vol_001_media.tar
└── …
```

Use `scp` / `rsync` (or FTP / file manager). The media volumes can be several GB, so
allow time for the transfer.

---

## Step 4 · (Optional) Clean wipe for a fresh import

If you're **re-importing** into a forum that already has imported content, wipe it
first for a clean slate:

```bash
php _importer/run.php reset-flarum --yes
```

> ⚠️ **Destructive.** This deletes **all content and all users except `id=1`** (your
> admin), plus imported media. It **keeps** your settings, groups, permissions, API
> keys and database schema. Back up first. Skip this step on a first-time import into
> an empty forum.

---

## Step 5 · Run the import

```bash
php _importer/run.php all
```

This single command:

1. **Verifies** the package (sha256 from the manifest) — aborts on a corrupt upload.
2. **Unpacks** the volumes into `blob/` (no manual `tar` needed).
3. **Imports every phase in order**, skipping any already finished.

While it runs in an interactive terminal you'll see a **live colored progress bar**
per phase (progress, %, throughput, ETA). The big phases (posts, attachments) take
the most time — a full import is typically **~30 minutes** depending on forum size.

> **Long runs over SSH** — so it survives a disconnect, run it in the background and
> watch from another session:
> ```bash
> nohup php _importer/run.php all > flarum_import/logs/all.log 2>&1 &
> php _importer/run.php status     # track progress
> tail -f flarum_import/logs/all.log
> ```

> **Interrupted? Just run it again.** `all` **resumes** — finished phases are skipped
> and the interrupted one continues where it stopped. It also **stops on the first
> error** so nothing is half-done silently.

---

## Step 6 · Check the result

```bash
php _importer/run.php status
```

Shows every phase as `done` plus an **audit** summary (what was skipped and why — e.g.
deleted threads, group PMs, reactions by deleted users). These notes are normal and
expected.

Then open your Flarum site and spot-check:

- posts and **images** render,
- **@mentions** and links work,
- **avatars** show,
- **private messages** (under the user menu),
- **likes**, **tags**, and **static pages** (`/p/...`).

---

## Step 7 · (Optional but recommended) Keep your old links working

After a migration, the **web addresses (URLs) of your content change** — an old
XenForo thread like `…/threads/my-topic.123/` becomes a Flarum address like
`…/d/123`. There are two kinds of "old links" to think about, and they're handled in
two different ways.

### a) Links **inside** your forum — handled by the importer (free)

Your members pasted lots of links into posts, private messages and signatures that
point to other threads, forums or profiles on your own forum. After migration those
would point to the old, now-defunct addresses.

One command updates them all to the correct new Flarum addresses:

```bash
php _importer/run.php redirect-map      # add the old domain only if it changed (below)
php _importer/run.php rewrite-links
```

This rewrites both **XenForo** links (`/threads/…`, `/forums/…`, `/members/…`) and
older **vBulletin** ones (`showthread.php?t=…`, etc.) straight to their new Flarum
page — so clicking them lands directly on the right content. Links to **other**
websites are left alone, and links to content that no longer exists are skipped.

> **Same domain?** (Your forum stays at, say, `myforum.com`.) Nothing extra to do —
> just run the two commands above. The new domain is detected automatically, and the
> links are updated from the old format to the new one on the same address.
>
> **New / different domain?** Tell it the old domain so it recognizes those links:
> ```bash
> php _importer/run.php redirect-map old-forum.com
> php _importer/run.php rewrite-links
> ```

### b) Links from **outside** your forum — the redirect add-on (premium, coming soon)

This is the part most owners worry about: all the links to your forum that live
**outside** it — Google search results, bookmarks, links posted on other sites. The
importer can't reach those (they're not in your content), so without help they'd hit
a "page not found" and you'd lose that traffic and your Google ranking.

For this we offer a premium add-on — **XF → Flarum Redirect** — that you install on
your Flarum. It quietly and **permanently** sends any visitor arriving on an old
address straight to the matching new page, so:

- **You keep your Google ranking** and the search traffic you built over the years.
- **Old bookmarks and external links keep working** — visitors never see a broken page.
- It works on **any web server** and even through a **domain change**, with no server
  config to edit.

> 🔜 **Coming soon.** The redirect add-on will be offered separately — ask us about it
> if you're migrating an established forum where search traffic matters. (The free
> link-rewrite above already takes care of links inside your own content.)

---

## Command reference

| Command | What it does |
|---------|--------------|
| `status` | Progress of all phases + audit + whether the package is unpacked |
| `all` | Run the whole import in order (verify → unpack → import; skips finished, stops on error) |
| `groups` … `recount` | Run a single phase (see ordering below) |
| `redirect-map [old-domains]` | Emit `redirects.jsonl` for the redirect extension |
| `rewrite-links` | Rewrite internal old-forum links in content to Flarum URLs |
| `reset` | Clear import progress only (does NOT touch the Flarum database) |
| `reset-posts` | Empty posts and reset just the posts phase (keeps id maps) |
| `reset-flarum --yes` | ⚠️ Wipe all content + all users except id=1 + media (keeps settings/groups/schema) |

### Phase ordering

```
groups → users → avatars → signatures → tags → pages → discussions →
attachments → posts → dialogs → likes → recount
```

`avatars/signatures` after `users`; `attachments` before `posts`; `dialogs/likes`
after `posts`; `recount` (counters + cache refresh) last. Phases whose extension is
missing (e.g. pages without `fof/pages`) are skipped automatically.

---

## Frequently asked questions

**Do I need a password/token like the exporter console?**
No. The importer is terminal-only and uses your normal SSH access — there is no web
console and no token.

**It says "Export not found" and asks me to upload.**
The `incoming/` folder is empty (or missing the manifest). Upload `vol_*.tar` +
`export_manifest.json` into `flarum_import/incoming/` and run the command again.

**The import stopped / the connection dropped.**
No problem — run `php _importer/run.php all` again. It resumes from where it stopped.

**Can I run a single phase?**
Yes — e.g. `php _importer/run.php posts`. But mind the ordering above (dependencies).

**Some content didn't import (PMs, pages, likes…).**
That phase's extension probably isn't installed/enabled. Install it (see the table at
the top), then run `php _importer/run.php all` again — only the missing phases run.

**Out-of-memory error.**
The importer raises its own memory limit automatically. If your host enforces a very
low hard cap, set a higher one: `XFIM_MEMORY_LIMIT=1G php _importer/run.php all`.

**Will it create duplicates if I run it twice?**
No. IDs are preserved and each phase is resume-aware, so re-running continues rather
than duplicating. For a truly clean restart use `reset-flarum --yes` first.

**Is the original export package safe?**
Yes. The importer only reads from `incoming/` / `blob/`; it never modifies the export.

---

## A typical full run from the shell

```bash
php _importer/run.php status            # 1) initialize, see paths
# 2) upload vol_*.tar + export_manifest.json  ->  flarum_import/incoming/
mysqldump -u USER -p DB | gzip > backup.sql.gz   # 3) back up the database
php _importer/run.php reset-flarum --yes  # 4) (only when re-importing) clean wipe
php _importer/run.php all                 # 5) verify + unpack + import everything
php _importer/run.php status              # 6) confirm + read the audit
```

Then (optional) preserve old links:

```bash
php _importer/run.php redirect-map old-domain.com
php _importer/run.php rewrite-links
```
