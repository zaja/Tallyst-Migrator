# Local development environment

Flarum 2.1 with every extension the importer supports, MariaDB and a mail catcher.
For local use only: passwords are public and debug mode is on.

Requires Docker Desktop. Run everything from the repository root.

```bash
docker compose -f dev/compose.yml up -d --wait      # first start installs Flarum
docker compose -f dev/compose.yml stop              # stop, keep the data
docker compose -f dev/compose.yml down -v           # delete everything
```

| | |
|---|---|
| Forum | http://localhost:8080 (`admin` / `adminadmin`) |
| Caught mail | http://localhost:8025 |

## Import

Put `vol_*.tar` and `export_manifest.json` directly in `dev/incoming/` (git-ignored), then:

```bash
docker compose -f dev/compose.yml exec -u www-data app php _importer/run.php all
docker compose -f dev/compose.yml exec -u www-data app php _importer/run.php links
docker compose -f dev/compose.yml exec -u www-data app php _importer/run.php status
```

Always pass `-u www-data`, otherwise the created files belong to root and the forum cannot change them.

`_importer/` and `_redirect/` are mounted live, so code changes apply without a rebuild. After changing
`_redirect/js/src`, run `sh build-js.sh` in `_redirect/` and `php flarum assets:publish` in the container.

## Start over

```bash
docker compose -f dev/compose.yml exec -u www-data app flarum-reset               # clean Flarum, no import state
docker compose -f dev/compose.yml exec -u www-data app flarum-reset --keep-blob   # same, but keep the unpacked export
```

## Tests

```bash
# Old address matching
docker compose -f dev/compose.yml exec app php /var/www/packages/xf-redirect/tests/url_matcher_test.php

# Exporter
docker compose -f dev/compose.yml exec -u www-data app php /var/www/dev-tests/exporter.php

# Import and redirects: imports a small made-up forum, then opens its old addresses. Needs an empty forum.
docker compose -f dev/compose.yml exec -u www-data app flarum-reset
docker compose -f dev/compose.yml exec -u www-data app php /var/www/dev-tests/e2e.php
docker compose -f dev/compose.yml exec -u www-data app flarum-reset
```

The exporter test covers only users, bans and the forum address, on hand-made tables. A full export
needs a real XenForo database.
