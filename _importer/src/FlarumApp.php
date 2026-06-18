<?php
/**
 * FlarumApp — boots the Flarum container and provides access to services.
 *
 * The boot runs once (lazy, cached). The importer borrows from here:
 *  - the DB connection (illuminate query builder) with the configured prefix,
 *  - the TextFormatter (Markdown/BBCode source -> parsed XML for posts.content),
 *  - the Settings repository.
 *
 * Writes go THROUGH the query builder (raw, batched) — deliberately NOT through
 * Eloquent models, to bypass model events (notifications, mail, reindex) over a
 * million rows. Recalculation/reindex is done separately at the end.
 */

declare(strict_types=1);

namespace XFIM;

use Flarum\Foundation\SiteInterface;
use Flarum\Formatter\Formatter;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionInterface;

final class FlarumApp
{
    private static ?Container $container = null;

    public static function boot(): Container
    {
        if (self::$container !== null) {
            return self::$container;
        }

        $sitePath = XFIM_XF_ROOT . '/site.php';
        if (!is_file($sitePath)) {
            throw new \RuntimeException('Cannot find site.php at: ' . $sitePath);
        }

        /** @var SiteInterface $site */
        $site = require $sitePath; // also loads vendor/autoload.php
        if (!$site instanceof SiteInterface) {
            throw new \RuntimeException('site.php did not return a SiteInterface (is Flarum installed?).');
        }

        $app = $site->bootApp();
        self::$container = $app->getContainer();

        return self::$container;
    }

    public static function db(): ConnectionInterface
    {
        return self::boot()->make('flarum.db');
    }

    public static function formatter(): Formatter
    {
        $formatter = self::boot()->make('flarum.formatter');

        // CRITICAL for bulk imports: Flarum's Formatter::getComponent() calls
        // $cache->rememberForever('flarum.formatter', …) on EVERY parse(). With the
        // default file cache that re-reads and unserializes the entire compiled
        // formatter from disk per call — a large allocation with circular references
        // that PHP frees only on GC, so memory balloons to hundreds of MB and the
        // process is OOM-killed on phases that parse a lot (posts/dialogs/pages).
        // Swap the formatter's cache for an in-memory ArrayStore so the compiled
        // formatter is built once and reused (no per-parse unserialize). Idempotent.
        $prop = new \ReflectionProperty($formatter, 'cache');
        $prop->setAccessible(true);
        $cache = $prop->getValue($formatter);
        if (!($cache instanceof Repository) || !($cache->getStore() instanceof ArrayStore)) {
            $prop->setValue($formatter, new Repository(new ArrayStore()));
        }

        return $formatter;
    }

    public static function settings(): SettingsRepositoryInterface
    {
        return self::boot()->make(SettingsRepositoryInterface::class);
    }
}
