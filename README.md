# Tallyst Migrator: XenForo → Flarum

Moves a **XenForo 2** forum to **Flarum 2**: members, threads, posts, images, private messages,
likes and more. Your XenForo forum is only read, never changed, so you can safely try it out.

**You need:** XenForo 2 on PHP 8, and a working Flarum 2 with terminal (SSH) access and Composer.

**To begin:** [download the migrator](https://github.com/zaja/Tallyst-Migrator/releases/latest/download/Tallyst-Migrator.zip)
and unzip it. Inside are two folders, `_exporter` and `_importer`, and this guide.

| 1. Prepare | 2. Export | 3. Import | 4. Old links | 5. Check | 6. Clean up |
|:---:|:---:|:---:|:---:|:---:|:---:|
| [Flarum](#1-prepare-flarum) | [XenForo](#2-export-from-xenforo) | [Flarum](#3-import-into-flarum) | [Flarum](#4-keep-old-links-working) | [Flarum](#5-check-the-forum) | [both](#6-clean-up) |

---

## 1. Prepare Flarum

In the Flarum folder, run:

```bash
composer require fof/upload fof/pages "fof/signature:^2.0@beta"
```

Then open the Flarum admin and turn on these extensions:

| Turn on | To bring over |
|---|---|
| **Tags** (required) | Forums and categories |
| FoF Upload | Images and other attachments |
| Messages | Private messages |
| Likes | Likes |
| Nicknames | Usernames with spaces or special characters |
| Suspend | Bans |
| Sticky, Lock, Approval | Pinned, locked and unapproved threads |
| FoF Signature | Signatures |
| FoF Pages | Static pages |

Whatever you leave off is not imported.

---

## 2. Export from XenForo

1. Copy the `_exporter` folder to your XenForo server, next to the forum's `index.php`.
2. Log in to the XenForo **admin panel**: `https://your-forum.com/admin.php`
   (being logged in to the forum is not enough).
3. In the same browser, open `https://your-forum.com/_exporter/console.php`
4. Click **Start export** and keep the page open.
5. When it says **Your package is ready to download**, click **Download all files**.
   If the browser asks, allow it to download several files.

<img src="_exporter/tallyst-exporter.png" width="700" alt="The exporter when the package is ready">

> ⚠️ The files contain email addresses, password hashes and private messages. Keep them safe.

---

## 3. Import into Flarum

If your Flarum forum already has content, back up its database first.

1. Copy the `_importer` folder into the Flarum folder, next to `site.php`.
2. In the Flarum folder, run:

   ```bash
   php _importer/run.php status
   ```

   This creates a folder named `flarum_import` and shows where it is.
3. Upload **all** the downloaded files to `flarum_import/incoming/`
4. Start the import:

   ```bash
   php _importer/run.php all
   ```

A large forum can take an hour or more. If it stops, run the same command again and it continues.

---

## 4. Keep old links working

Do this **before you open the forum to members**. In the Flarum folder, run:

```bash
composer require "tallyst/xf-redirect:^1.0"
php flarum extension:enable tallyst-xf-redirect
php _importer/run.php links
```

Links from Google and other sites now open the right page, and links inside posts lead to the new forum.

**Is the forum moving to a new domain?** Read [this](ADVANCED.md#moving-to-a-new-domain) too.

---

## 5. Check the forum

- [ ] Posts, images and avatars are shown
- [ ] You can log in with your XenForo password
- [ ] Private forums are **not** visible when you are logged out
- [ ] An old address opens the right page, for example `/threads/some-title.123/`

Members with very old accounts have to use *Forgot password* once.

---

## 6. Clean up

When everything looks right, delete:

- on the Flarum server: `_importer` and `flarum_import`
- on the XenForo server: `_exporter` and `exporter_data` (one level above the forum folder)

Leave the redirect extension turned on. Old links depend on it.

---

## Something not working?

See [Problems and solutions](ADVANCED.md#problems-and-solutions). The [advanced page](ADVANCED.md) also
covers exporting from the terminal, starting over and what is not imported.

[MIT license](LICENSE): free to use, change and share.
