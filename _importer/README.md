# XenForo &rarr; Flarum Importer (Phase 2)

![Tallyst Importer](tallyst-importer.png)

The importer takes the unpacked export set (Phase 1, `_migrator/`) and writes it into
the **Flarum v2** database. Unlike the exporter (READ-ONLY over XF), the importer **WRITES**
to the Flarum database. **Standalone CLI** — it boots the Flarum container via `site.php` to
borrow the DB connection, TextFormatter and Settings.

## Principles

- **Raw batched insert** via the query builder (NOT Eloquent models) — bypasses
  model events (notifications, mail, reindex) on a million+ rows. Counters are
  recomputed separately in the `recount` phase.
- **ID preservation + reconciliation**: Flarum id = XF id, except when a match
  exists with an existing Flarum record (it is mapped instead of duplicated).
- **Resume**: SQLite state tracks progress per phase (`cursor`), `xf_id → flarum_id`
  maps, attachmap and audit. An interrupted phase resumes from the cursor.

## Required Flarum extensions (per phase)

Core phases (groups, users, avatars, discussions, posts, recount) need only Flarum
core. The phases below are **conditional** — each is **skipped automatically** (with a
log line) if its extension is not installed/enabled, so the rest of the import still
completes:

| Phase / content | Requires |
|-----------------|----------|
| `attachments` (files) | `fof/upload` |
| `dialogs` (private messages) | `flarum/messages` |
| `likes` | `flarum/likes` |
| `tags` (forums → tags) | `flarum/tags` |
| `signatures` | `fof/signature` |
| `pages` (static pages) | `fof/pages` |

> Install the extensions you need **before** running the import (or install later and
> re-run `all` — only the missing phases will run). `tags` is effectively required for
> a normal forum (discussions need a primary tag); the others are optional by content.

## Single import folder (`flarum_import/`)

Everything goes through **one** root outside the web root (`XFIM_HOME`, default
`dirname(web_root)/flarum_import`):

```
flarum_import/
├── incoming/   # admin uploads HERE: vol_*.tar + export_manifest.json
├── blob/       # unpacked working content: *.jsonl + files/ bundle  (= XFIM_BLOB_DIR)
├── state/      # import.sqlite (resume, idmap, attachmap, audit)
└── logs/
```

Override: `XFIM_HOME` (root) or `XFIM_BLOB_DIR` (separate working disk).
`bootstrap.php` auto-creates the structure (0750).

## Workflow

```bash
# 1) initialize the structure (creates flarum_import/ and prints the paths):
php _importer/run.php status
# 2) upload the export set to flarum_import/incoming/  (vol_*.tar + export_manifest.json)
# 3) (optional) clean wipe if re-importing:
php _importer/run.php reset-flarum --yes
# 4) run everything — auto-verifies sha256, unpacks to blob/, then imports:
php _importer/run.php all
```

**Auto pre-check**: every import phase (incl. `all`) checks whether the blob is
ready before running. If it is not and the volumes are in `incoming/` → it automatically
**verifies the sha256 (from the manifest) and unpacks** to `blob/`. If `incoming/` is empty → it prints instructions and
waits for Enter (interactive) or exits (non-TTY, e.g. `nohup`). The manual `tar`
step is no longer needed.

**Progress bar**: in an interactive terminal each phase shows a live colored bar
(progress, %, throughput, ETA — `Support/Progress.php`). Outside a TTY (e.g. `nohup`,
redirected output) the bar is a no-op so the log stays clean (plain lines, no ANSI/`\r`).
Respects `NO_COLOR`.

Long run over SSH: `nohup php _importer/run.php all > flarum_import/logs/all.log 2>&1 &`
(or `tmux`), then `php _importer/run.php status` to track it. Under `nohup` auto-extract
still works (if the volumes are in `incoming/`); only if `incoming/` is empty does the phase
print instructions and exit (no interactive prompt without a TTY).

> **Back up the database before the write phases!** (`mysqldump`). The importer is additive, but
> still. `reset-flarum` is destructive.

## Commands (`php _importer/run.php <cmd>`)

| Command | Description |
|---------|-------------|
| `status` | progress of all phases + audit + blob detection |
| `all` | run the entire sequence in order (skip completed, stop on error) |
| `groups` … `recount` | a single phase (see ordering below) |
| `reset` | clear import state (does NOT touch the Flarum database) |
| `reset-posts` | TRUNCATE posts + reset the posts phase (idmap/attachmap remain) |
| `reset-flarum --yes` | DESTRUCTIVE: deletes all content + all users except id=1, media, state. Keeps settings/groups/permissions/api_keys/schema |
| `redirect-map [old-domains]` | emits `flarum_import/redirects.jsonl` (the map for the premium redirect extension). On a domain change, specify the old domains, e.g. `redirect-map old.com` |
| `rewrite-links` | rewrites INTERNAL links (XF paths **and vB legacy** `showthread.php?t/p`, `forumdisplay.php?f`, `member.php?u`) in posts, PMs and signatures to Flarum URLs (reads domains from `redirects.jsonl`). Idempotent; run after `redirect-map` |

### Phase ordering (dependencies)

```
groups → users → avatars → signatures → tags → pages → discussions → attachments → posts → dialogs → likes → recount
```

avatars/signatures after `users`; attachments BEFORE `posts` (they embed uuid/url);
dialogs/likes after `posts`; recount last.

## Phases (all implemented)

- **groups** — `user_groups.jsonl` → Flarum groups. Reserved maps (XF 1→Guest,
  2→Member, 3→Admin, 4→Mod); others are new with reconciliation by name (idempotent).
- **users** — reconciliation by username (superadmin `zaja` → Flarum id=1; inherits
  XF email/bcrypt/join). Username sanitized, original → `nickname`. bcrypt
  passthrough; vBulletin/none → empty (reset required). Ban → `suspended_until`.
- **avatars** — `files_avatars.jsonl` → `public/assets/avatars/{uuid}.{ext}`,
  sets `users.avatar_url` (Flarum regenerates sizes). Joined by idmap.
- **signatures** — `users.signature` (Markdown) → `users.signature`, parsed through
  **`fof-signature.formatter`**. Runs ONLY if fof/signature is enabled.
- **tags** — `nodes.jsonl` → tags (flatten 3→2 levels, colors, Page skip).
- **pages** — `pages.jsonl` → fof/pages (`pages` table), conditional (only if fof/pages
  is installed). `id=node_id`, slug=node_name. `content_format=html` → **`is_html=1`** (Enable
  HTML) + raw HTML (parse→unparse round-trip); older markdown format → ContentRenderer +
  `is_html=0`. Callback (PHP) pages → skip+audit.
- **discussions** — `threads.jsonl` → discussions (tag = forum; first/last NULL →
  backfill in posts; redirect/empty threads skip).
- **attachments** — the source is the `files/` bundle (`files_attachments.jsonl` →
  `staged_path`); copies to `public/assets/files/...` + `fof_upload_files` + attachmap
  (for embedding in posts/dialogs). MUST run before `posts`.
- **posts** — TextFormatter parse + placeholders (`[[XF_USER]]`→mention,
  `[[XF_ATTACH]]`→fof bbcode, `[[XF_MEDIA]]`→link); `number` per discussion; soft-deleted
  → `hidden_at`; discussion backfill.
- **dialogs** — PM → flarum/messages (DM model, 1-on-1). Imports ONLY conversations with
  **≥1 reply** (`reply_count>0`); 1 dialog = 1 XF conversation; `number` per dialog.
- **likes** — positive reactions (`is_positive`, types Like/Volim/Haha) on posts
  → core `post_likes`. Negative and non-post reactions skip+audit.
- **recount** — recompute counters per core/extension semantics: discussions
  (comment/participant count, first/last), users (comment/discussion count), tags
  (discussion_count, last_posted_*). + Flarum cache flush.

## Keeping old links working (SEO)

Two complementary mechanisms, explained admin-friendly in `MANUAL_IMPORTER.md` (Step 7):

- **Links inside your content** (posts/PMs/signatures) → fixed for free by
  `redirect-map` + `rewrite-links`. Rewrites XenForo and vBulletin URLs straight to
  Flarum URLs. **Same domain**: just run the two commands (new domain auto-detected).
  **Domain change**: pass the old domain to `redirect-map old-domain.com` first.
- **Links from outside** (Google, bookmarks, other sites) → handled live by the
  **XF → Flarum Redirect** premium extension (301/410), which consumes `redirects.jsonl`.
  See `_redirect/` (premium, offered separately).

## Content / rendering (`Support/ContentRenderer.php`)

Shared by posts and dialogs. In addition to placeholders it also handles:
- **linked image** `[![](img)](link)` → `![](img)` (Litedown does not render a linked
  image; the image is kept, lightbox/fancybox provides zoom).
- **de-indent image lines** — lines that are just an image get the leading
  indent removed (4+ spaces would otherwise become a code block, so the image would render as text).

## Structure

```
_importer/
├── bootstrap.php               XFIM_HOME and derived paths, autoloader
├── run.php                     CLI entry point (all commands above)
├── src/
│   ├── FlarumApp.php           boot the Flarum container (db/formatter/settings)
│   ├── State.php               SQLite: tasks, idmap, attachmap, audit, settings
│   ├── BlobReader.php          streaming JSONL reader (memory-safe, resume)
│   ├── Support/{Username,Slug,Uuid,ContentRenderer}.php
│   └── Import/
│       ├── AbstractImporter.php
│       ├── GroupsImporter.php      UsersImporter.php       AvatarsImporter.php
│       ├── SignaturesImporter.php  TagsImporter.php        DiscussionsImporter.php
│       ├── AttachmentsImporter.php PostsImporter.php       DialogsImporter.php
│       ├── LikesImporter.php       RecountImporter.php
└── README.md
```

## Reference

- Export set format + contract: `_migrator/` (README, `export_manifest.json`).
- Audit of lossy transformations: `audit.jsonl` in the set + `status` output.
