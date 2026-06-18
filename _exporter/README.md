# XenForo &rarr; Flarum Migrator

![Tallyst Exporter](tallyst-exporter.png)

A two-phase migrator (Export &rarr; Import) for moving a XenForo 2.x forum to Flarum.
**Phase 1 (this code): a rock-solid, READ-ONLY exporter** that packages XenForo data +
**all media files (attachments + avatars)** into a **self-contained
split-volume export set** which is moved to the Flarum server without any further
connection back to the exporter.

> **Administrator?** For simple step-by-step instructions (setup, token,
> web console, downloading the package) see **[MANUAL.md](MANUAL.md)**. This README
> is the technical reference document.

## Principles

- **READ-ONLY**: only `SELECT/SHOW/DESCRIBE/EXPLAIN` statements are run against the XenForo database.
  An application-level guard (`src/Database.php`) blocks every mutation before it executes.
- **Lossless exporter, opinionated importer**: the export captures everything faithfully; all
  lossy decisions (flattening the hierarchy, likes vs reactions, ...) are deferred to import.
- **Resource-resilient**: chunked processing with a time budget + SQLite state for resume.
- **Security (Nginx)**: all sensitive output goes to `exporter_data/` OUTSIDE the web root.
  The web interface is protected by an access token.

## Structure

```
_exporter/                       (code — web-accessible)
├── index.php                    dashboard (env + schema validation)
├── bootstrap.php                constants, paths, autoloader
├── src/
│   ├── Config.php               reads XF DB credentials (read-only)
│   ├── Database.php             READ-ONLY PDO wrapper
│   ├── State.php                SQLite state (resume, settings, logs)
│   ├── Schema.php               XenForo schema mapper + validation
│   ├── Environment.php          checks PHP/extensions/writability
│   ├── Security.php             token guard for web access
│   ├── Export/                  exporters (one per table) + Engine/Manager/AuditFile
│   ├── Bbcode/                  BBCode -> Markdown (posts/PM/signatures)
│   ├── Html/                    HTML -> Markdown (for pages, import-side; same contract as Bbcode)
│   ├── Jsonl/                   append-safe JSONL writer (idempotent resume)
│   ├── Integrity/               pre-export integrity validator
│   └── Blob/                    Builder: split-volume export set + manifests
├── tests/                       smoke tests (bbcode_test.php, html_test.php)
└── README.md

exporter_data/                   (OUTSIDE the web root — generated automatically)
├── state/   (SQLite + .access_token)
├── export/
│   ├── current/                 working output: *.jsonl + files/ bundle (hardlink)
│   ├── build/                   temporary during set build (resume)
│   └── xf_export_{ts}_{hash}/   FINISHED export set (move THIS to Flarum)
│       ├── export_manifest.json TOC: volumes + sha256 + import contract
│       ├── vol_000_meta.tar     all JSONL + manifests
│       └── vol_NNN_media.tar    files/ bundle, <= volume_bytes (default 2 GB)
├── logs/
└── tmp/
```

## Export format (export set)

The finished set is **self-contained**: it holds both metadata and media. The importer needs
no connection to the exporter nor to the original XF folder structure.

- **Packaging**: split-tar volumes, *store* (the media are JPG/PNG &mdash; compression
  is pointless). A single file never crosses a volume boundary.
- **Verification**: `export_manifest.json` has a per-volume sha256.
- **Extraction (import server)**: `for v in vol_*.tar; do tar xf "$v" -C work/; done`
  &rarr; reconstructs all JSONL at the root + the `work/files/` bundle.
- **Linking files &rarr; post/user** (without the original structure):
  - attachment: `attachments.jsonl.attachment_id == files_attachments.jsonl.attachment_id` &rarr; `staged_path` (relative to `files/`)
  - avatar: `files_avatars.jsonl.user_id` &rarr; `staged_path`
  - inline position: placeholder `[[XF_ATTACH:id]]` in `posts.jsonl`
- **Content format**:
  - `posts.jsonl` / `conversation_messages.jsonl`: `content` is **Markdown source**
    (BBCode &rarr; Markdown); import passes it through the Flarum TextFormatter (parse).
  - `pages.jsonl`: `content` is **RAW HTML** (`content_format: "html"`, lossless) &mdash;
    both XF and FoF/Pages work with HTML. HTML &rarr; Markdown is a one-way lossy
    conversion, so it is **deferred to import** (`src/Html/Markdown.php` is available
    import-side if fof/pages is not in HTML mode).
  - `audit.jsonl` (posts, pages channels): posts = lossy conversions; pages =
    **informational** signals (script/ads/`<xf:>`/embed/callback).
- **Pages (pages.jsonl)**: XF "Page" nodes; the ID is preserved (`node_id`),
  `node_name` = slug. Import target: **FriendsOfFlarum/Pages**.
- **Transfer**: copy the entire `xf_export_{ts}_{hash}/` folder (scp/rsync, or
  download the volumes via `download.php` &mdash; supports Range/resume).

## First run (installation)

Upload `_exporter/` to the web root where XenForo lives (alongside XF's `index.php`/`src/`).
Nothing is configured by hand — the DB credentials are read from XF's `src/config.php`.

On the **first call to any entry point** (web or CLI):

1. **`bootstrap.php` creates the folder structure.** The `exporter_data` location =
   `dirname(web_root)/exporter_data`, i.e. **one level ABOVE the web root**
   (e.g. `/home/<user>/htdocs/exporter_data`, next to the site folder — NOT inside
   `_exporter/`). It creates `state/ export/ logs/ tmp/` (0750).
   - **Fallback**: if the php-fpm user cannot write above the web root, it falls back to
     `_exporter/_data` (INSIDE the web root) and the dashboard warns "INSIDE the web root!".
     In that case, check the ownership/permissions on `htdocs/`.
2. **`Security` generates an access token.** If `state/.access_token` does not exist,
   it creates `random_bytes(24)` (48 hex characters), chmod 0600.

**How to find the token (first time):** the token is NOT shown in the browser (security) —
opening the console without a token returns 403 with the file path. Find it like this:
```
php _exporter/index.php        # CLI is exempt from the token; prints the token + data dir
```
or read `exporter_data/state/.access_token` (SSH/SFTP/file manager).

## Running

**CLI (recommended for checks):**
```
php _exporter/index.php
```

**Browser:** open `/_exporter/?token=<TOKEN>` (dashboard) or
`/_exporter/console.php?token=<TOKEN>` (console).
The token is printed at the end of the CLI output or in `exporter_data/state/.access_token`.

## Running the export

**CLI:**
```
php _exporter/run.php start      # fresh run (reset current/build then export; KEEPS sets)
php _exporter/run.php            # resume
php _exporter/run.php reset      # full reset: current/build + delete ALL sets (blobs), no export
php _exporter/run.php status     # phase status
```

**Browser (AJAX heartbeat):** `/_exporter/run.php?token=...&action=slice`
(`action=start|reset|slice|status|logs`). Output: `exporter_data/export/current/*.jsonl`
+ `files/` bundle (avatars + attachments, hardlink).

> **start vs reset:** both do a full reset of the working state &mdash; they clear `current/`,
> `build/` and the **contents of the state database** (`resetAll`: tasks/settings/audit/logs).
> The `state.sqlite` file and the access token (`state/.access_token`) **remain**.
> The difference: `reset` additionally **irreversibly deletes all built sets (blobs)**
> (`xf_export_*`, only folders that exactly match `xf_export_{ts}_{hash}`),
> whereas `start` **keeps** them.

## Building the export set (split volumes)

**CLI:**
```
php _exporter/build.php start      # fresh build (reset build/ then build)
php _exporter/build.php            # resume (per volume)
php _exporter/build.php status     # build status
```

**Browser (heartbeat):** `/_exporter/build.php?token=...&action=slice`
(`action=start|plan|slice|status`). One call = one volume (no timeout).
Output: `exporter_data/export/xf_export_{ts}_{hash}/`.

## Web console (recommended interface)

Open: `/_exporter/console.php?token=<TOKEN>`

- Progress bars per phase + overall + ETA
- Buttons: **Start export / Resume / Pause / Reset** (buttons driven by a single
  state: locked during export/build/integrity/reset; "Resume" is grayed out while an
  action is running or when all phases are done)
- **Reset** = full reset: clears `current/`, `build/`, the **contents of the state database**
  (progress/audit/logs; `state.sqlite` + token remain) **and all built sets
  (blobs)** &mdash; asks for confirmation and prints the number of deleted sets
- **Check integrity** (pre-export report)
- **Build set (volumes)** &mdash; builds volume-by-volume + lists and **downloads** sets
- Live log

Helper endpoints: `validate.php` (integrity), `build.php` (split-volume set),
`download.php` (set listing / volume stream with Range). All require `?token=`.

## Development status (Phase 1 &mdash; v0.1.3)

- [x] Scaffolding, bootstrap, autoloader
- [x] Security (token guard, data outside the web root)
- [x] Config loader (XF credentials read-only)
- [x] Database (read-only guard)
- [x] State (SQLite)
- [x] Schema mapper + validation
- [x] Dashboard (env + schema)
- [x] Chunked exporter engine (heartbeat, time/mem budget, idempotent resume)
- [x] BBCode &rarr; Markdown parser (AST) for posts/PM/signatures; HTML &rarr; Markdown (DOM) available import-side for pages; shared aggregated `audit.jsonl` (AuditFile, posts+pages channels)
- [x] Exporters: groups, users (bcrypt/vBulletin/NoPassword; avatar metadata + signatures BBCode &rarr; Markdown)
- [x] Exporters: nodes + node_access (visibility/private forums)
- [x] Exporter: pages (XF "Page" nodes -> pages.jsonl; **raw HTML** from _page_node.N, lossless, content_format:html; informational audit channel: pages; HTML->Markdown is done at import; target: FoF/Pages)
- [x] Exporters: threads, posts (1M, BBCode &rarr; Markdown)
- [x] Exporter: attachments (meta: attachment_id &rarr; post, exists_on_disk)
- [x] Exporter: avatars (meta: user_id &rarr; avatar, all sizes; original for bundle)
- [x] Exporters: conversations, conversation_messages, conversation_recipients (PM)
- [x] Exporters: reaction_types, reactions (305k, 6 types)
- [x] File stagers: avatars + attachments hardlinked into a normalized `files/` bundle (idempotent)
- [x] Integrity validator (pre-export report)
- [x] Builder: self-contained **split-volume export set** (tar/store, sha256, resume) + import contract
- [x] Web console: progress bars + Start/Pause/Resume/Reset + integrity + set-build + live log
      (buttons driven by a single state: locked during export/build/integrity/reset; "Resume" grayed out while an action is running or when all phases are done)
- [x] Reset (run.php?action=reset): full reset of the state database (`State::resetAll` — tasks/settings/audit/logs) + `current/` + `build/` + deletion of all sets (`Manager::purgeSets`); the `state.sqlite` file and `.access_token` remain; `start` keeps the sets
- [x] download.php: set listing + volume stream with Range/resume
- [ ] SEO package (.htaccess/nginx + redirect.php) &mdash; a separate phase after import
- [ ] PHASE 2: Flarum importer (TextFormatter parse, batch insert, ID preservation)
