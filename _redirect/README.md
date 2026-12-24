# XF → Flarum Redirect

Keeps old XenForo and vBulletin links working after a move to Flarum 2. Visitors from Google,
bookmarks and other sites land on the right page, and search engines learn the new address.

Free and part of [Tallyst Migrator](https://github.com/zaja/Tallyst-Migrator).

## Install

```bash
composer require "tallyst/xf-redirect:^1.0"
php flarum extension:enable tallyst-xf-redirect
```

Then let the migrator load the old addresses. `links` also fixes links inside posts; if you have already
run it, use `redirect-map`, which does not touch posts:

```bash
php _importer/run.php links
```

## What is redirected

| Old address | Opens |
|---|---|
| `/threads/title.123/`, also with `page-2` or `post-456` | the discussion or post |
| `/posts/456/`, `/goto/post?id=456` | the post |
| `/forums/name.12/`, `/forums/name/`, `/categories/name.5/` | the tag |
| `/members/name.34/` | the profile |
| `/attachments/photo-jpg.78/` | the file, or the post if guests may not see it |
| `/pages/name/` | the page (FoF Pages) |
| `index.php?threads/…` | same as above |
| `showthread.php`, `forumdisplay.php`, `member.php` | vBulletin links |

Forums that lived in a folder, such as `/community/threads/…`, work too.

Deleted content answers with *410 Gone*, which tells search engines to forget the page. You can
change this in the extension's settings, where you can also add old domains.

Attachments from private messages are never redirected.

## Good to know

- An old domain must still point to this server.
- **Nginx:** vBulletin links end in `.php`, which most Nginx setups answer with 404 before Flarum
  sees them. Send missing `.php` files to Flarum's `index.php` if you need them.
- Check a link without opening it: `php flarum redirect:test "/threads/title.123/"`

## Development

`js/dist` is built with `sh build-js.sh`. Test: `php tests/url_matcher_test.php`.

License: MIT
