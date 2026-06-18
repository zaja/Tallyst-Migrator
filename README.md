# Tallyst Migrator — XenForo → Flarum

A two-phase toolkit for moving a **XenForo 2.x** forum to **Flarum 2.x**, including
**all content and media** (attachments, avatars), private messages, reactions,
signatures and static pages — with IDs preserved so old links can be redirected.

The two phases are decoupled by a **self-contained export set** (split-volume
`tar` + manifest, streamed JSONL). The exporter never connects to Flarum; the
importer never connects to XenForo.

```
 XenForo DB ──[ _exporter ]──▶  export set (vol_*.tar + manifest, JSONL)  ──[ _importer ]──▶ Flarum DB
   READ-ONLY                     verified, portable, resumable                WRITE (raw batched)
```

## Screenshots

<em>Click an image to view full size.</em>

| Exporter — web console | Importer — CLI |
|:---:|:---:|
| <a href="_exporter/tallyst-exporter.png"><img src="_exporter/tallyst-exporter.png" width="400" alt="Tallyst Exporter web console"></a> | <a href="_importer/tallyst-importer.png"><img src="_importer/tallyst-importer.png" width="400" alt="Tallyst Importer CLI"></a> |

## Components

| Folder | Phase | What it does |
|--------|-------|--------------|
| [`_exporter/`](_exporter/) | 1 — Export | **READ-ONLY** over XenForo. Packages data + media into a verified, split-volume export set outside the web root. Web console + token-guarded. |
| [`_importer/`](_importer/) | 2 — Import | Boots Flarum via `site.php` to borrow its DB/formatter/settings, then writes the export set with **raw batched inserts** (bypassing model events), **ID preservation + reconciliation**, and **resume**. |

Each folder has its own technical `README.md` and an admin-friendly manual
(`MANUAL_EXPORTER.md` / `MANUAL_IMPORTER.md`).

## Principles

- **Lossless export, opinionated import** — the export captures everything
  faithfully; lossy decisions (tag flattening, reactions→likes, …) happen on import.
- **ID preservation** — Flarum id = XenForo id wherever possible, so old URLs map
  cleanly (see the companion redirect extension below).
- **Resilient** — chunked processing with a time budget + SQLite state for resume
  on both sides; media travels in the export set, verified by sha256.
- **Conditional phases** — attachments / messages / likes / tags / signatures /
  pages are imported only if the matching Flarum extension is installed.

## Quick start

```bash
# Phase 1 — on the XenForo server (or with read access to its DB):
#   open _exporter/ in the browser, run the export, download the export set.
#   (admin steps: _exporter/MANUAL_EXPORTER.md)

# Phase 2 — on the Flarum server:
php _importer/run.php status        # creates flarum_import/ and prints the paths
#   upload the export set to flarum_import/incoming/
php _importer/run.php all           # verify sha256 → unpack → import everything
#   (admin steps: _importer/MANUAL_IMPORTER.md)
```

## Requirements

- **Exporter:** PHP 8.x with PDO/MySQL, read access to the XenForo database, a
  writable `exporter_data/` outside the web root.
- **Importer:** a working **Flarum 2.x** install (PHP 8.x), run from its root so
  `site.php` is reachable. Install the optional extensions you want imported
  (`fof/upload`, `flarum/messages`, `flarum/likes`, `flarum/tags`, `fof/signature`,
  `fof/pages`) **before** importing.

## Keeping old links alive (SEO)

The importer can emit a redirect map (`redirect-map`) and rewrite internal links
in content (`rewrite-links`). For live 301/410 redirects of inbound XenForo &
vBulletin URLs there is a companion premium Flarum extension,
**[tallyst/xf-redirect](https://packagist.org/packages/tallyst/xf-redirect)**,
which consumes that map.

## Status

Built and run end-to-end on a production migration. See each component's README
for the full phase list and the audit of lossy transformations.

## License

[MIT](LICENSE) © 2026 Tallyst — the migrator is free to use, modify and redistribute.
The companion redirect extension is a separate commercial, source-available
product (gated at runtime by a domain license).
