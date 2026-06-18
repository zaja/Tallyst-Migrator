# Administrator's Manual — XenForo Exporter

Quick instructions on how to export your whole forum: from setting up the tool to
downloading the finished package. No technical background needed — just follow the
steps in order.

> **What this tool does:** it safely reads your entire XenForo forum (users,
> threads, posts, attachments, avatars, messages, pages…) and packages it into a
> bundle that is later imported into Flarum. **It only reads** — it changes nothing
> in the forum.

---

## Step 1 · Set it up on the server

1. Unzip the downloaded **ZIP** — you'll get a folder called `_exporter`.
2. Move the entire `_exporter` folder to your server, into the **same folder where
   XenForo lives** (where the forum's `index.php` is). Use FTP, the cPanel file
   manager, or similar.
3. That's it — nothing to configure by hand. The tool finds the database access on
   its own from the XenForo settings.

> The first time you open it, the tool automatically creates a `exporter_data`
> folder (one level above the forum) where it stores all output — **out of reach of
> the web**, for security.

---

## Step 2 · Access token (the console password)

The console is protected by a secret token so that not just anyone can access it.

**How to find it (pick one):**

- **Simplest:** open the file `exporter_data/state/.access_token` (via FTP / file
  manager). Inside is a string of characters — that is your token.
- **If you have SSH access:** run `php _exporter/index.php` — the token is printed
  on screen.

> If you open the console without a token, you'll get a "403" message with the path
> to that file — that's normal, just fetch the token as described above.

---

## Step 3 · Open the web console

In your browser, open:

```
https://your-forum.com/_exporter/console.php?token=PASTE-YOUR-TOKEN-HERE
```

A dashboard will open with buttons, progress bars, and a live log.

---

## Step 4 · Start the export

1. Click **Start export**.
2. The tool works in short steps and refreshes the progress — watch the per-phase
   bars, the overall percentage, and the estimated time (ETA).
3. **Keep the browser tab open** while it runs.
4. You can **Pause** at any time and **Resume** later — it picks up exactly where it
   left off (nothing is lost).

> While the export is running, the other buttons are grayed out (locked) so actions
> don't get mixed up. That's fine — just wait for the phase to finish.

---

## Step 5 · Check integrity (after the export, before packaging)

When the export finishes, click **Check integrity**. You'll get a report on the
state of the data (e.g. threads with no posts, users with no email, attachments or
avatars with no physical file). This **changes nothing** — it's just an overview.

> **Why now and not before the export:** most checks work at any time, but two —
> *"Attachments with no physical file"* and *"Avatars with no physical file"* —
> show the **exact count only after the export** (they depend on what the export
> found on disk). So it's best to run the check **after the export and before
> packaging**. You can run it earlier for a quick look, but those two items won't be
> complete yet.

---

## Step 6 · Build the download package

When the export finishes, click **Build set (volumes)**.

The tool packages **everything together** — data + images, attachments, and avatars
— into one package split into parts ("volumes"). It has its own progress bar.

> Splitting into several parts is deliberate: it allows reliable transfer of large
> amounts of data and resuming if a download is interrupted.

---

## Step 7 · Download the package

In the **Export sets (download)** tab, your set will appear with a list of parts.
Click **Download** for:

- `export_manifest.json` (the list and verification of parts), and
- each part (`vol_000_…`, `vol_001_…`, etc.).

Save **all the files into the same folder** on your computer or Flarum server.

> **Format:** the parts are `.tar` files (not a single `.zip`). Downloading each
> part can be resumed if interrupted — just click **Download** again.

---

## Step 8 · Transfer to Flarum

Move the whole set folder to the Flarum server (by upload, or `scp`/`rsync` if you
have access). There it gets unpacked and imported — that is the **next phase** (the
importer), a separate tool.

---

## Console buttons — quick reference

| Button | What it does |
|------|----------|
| **Start export** | Starts a fresh export. Deletes the previous working output, but **keeps** finished packages. |
| **Resume / Pause** | Pauses or resumes an export that's in progress. |
| **Check integrity** | A report on the state of the data — best **after the export, before packaging** (changes nothing). |
| **Build set (volumes)** | Packages the finished export into a download package. |
| **Reset** | ⚠️ Deletes **everything** — the working output **and all finished packages** — and starts from scratch. Asks for confirmation. |

---

## Frequently asked questions

**I'm getting "403 / access denied".**
The token is wrong or missing. Make sure you pasted the **correct** token from the
file `exporter_data/state/.access_token`.

**It shows the warning "INSIDE the web root".**
The server can't write above the forum folder (a permissions issue). The export will
still work, but let your technical person know to check the folder permissions.

**I closed the browser in the middle of the export.**
No problem — reopen the console and click **Resume**. It picks up where it left off.

**Can I run the export again?**
Yes. **Start export** starts over (keeping previously built packages). **Reset**
deletes absolutely everything, including the packages — use it only when you want a
completely clean start.

**Will this break anything on the forum?**
No. The tool **only reads** the forum; it doesn't change a single post or setting.

---

## Advanced — CLI commands

> For technical users with shell (SSH) access. The web console covers everything most
> admins need — this is an alternative for automation, headless servers, or debugging.
> **CLI commands do not require the access token** (the token only protects web access).
> Run them from the forum's web root.

### Dashboard & checks

| Command | What it does |
|---------|--------------|
| `php _exporter/index.php` | Environment + database/schema check. Also **prints the access token** and the data directory path. |
| `php _exporter/validate.php` | Integrity report (read-only). Exit code `0` = clean / warnings, `2` = errors that need a decision. |

### Export

| Command | What it does |
|---------|--------------|
| `php _exporter/run.php` | Continue / resume the export where it left off. |
| `php _exporter/run.php start` | Fresh export — resets the working output (keeps finished packages), then runs to the end. |
| `php _exporter/run.php status` | Show the status of each export phase. |
| `php _exporter/run.php reset` | ⚠️ Full reset — clears the working output, the build folder, the state database, **and deletes all finished packages**. Does not export. |

### Build the download package

| Command | What it does |
|---------|--------------|
| `php _exporter/build.php` | Continue / resume building the package (one volume per call). |
| `php _exporter/build.php start` | Fresh build — resets the build folder, then packages everything. |
| `php _exporter/build.php status` | Show build progress (volumes done / total). |

### Converter self-tests (development)

| Command | What it does |
|---------|--------------|
| `php _exporter/tests/bbcode_test.php` | Smoke test of the BBCode → Markdown converter (posts / PMs / signatures). |
| `php _exporter/tests/html_test.php` | Smoke test of the HTML → Markdown converter (pages). |

### A typical full run from the shell

```
php _exporter/index.php        # check the environment + get the token/paths
php _exporter/run.php start    # run the export to the end
php _exporter/validate.php     # integrity report
php _exporter/build.php start  # package into the downloadable set
```

The finished set lands in `exporter_data/export/xf_export_{timestamp}_{hash}/`.
Transfer that whole folder to the Flarum server (e.g. `scp` / `rsync`), or download
the volumes from the web console.

> **Note:** `download.php` has no CLI mode — package download is done through the web
> console (or by copying the set folder directly with `scp` / `rsync`).
