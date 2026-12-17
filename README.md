# updatealldrupals

A Robo script that updates every Drupal site hosted in a
[Prometheus](https://github.com/koppieesq/prometheus) (`prm`) installation.

It's a dependency of Prometheus: you normally don't install it yourself, you run

```bash
bin/prm update-drupals
```

Prometheus installs this package with Composer into its `prm/cli` image and runs it in a
container, so the VPS needs only Docker, no PHP. The image is built the first time and rebuilt by
`prm update`.

## What it does

It finds the Drupal sites under `<prometheus>/sites/` (any site whose `site.env` has
`APP_TYPE=drupal` or `headless`). Then, for each one:

1. `prm <site> composer update drupal/core 'drupal/core-*' --with-all-dependencies --no-dev --no-interaction`:
   the newest Drupal core, and whatever it needs, that the site's `composer.json` allows. That's
   how Drupal security releases get installed. A move to a new minor or major version only happens
   if the constraint allows it. If `composer.json` pins a core package to one exact version
   (`"drupal/core-recommended": "11.4.12"`), there is nothing to update to, and composer refuses
   that version once it has a security advisory. So the pin is first loosened to the same minor
   (`composer require --no-update "drupal/core-recommended:~11.4.12"`, and likewise for each pinned
   `drupal/core` or `drupal/core-*` package, `require-dev` included).
   This rewrites the site's `composer.lock`, and `composer.json` if a pin was loosened, on the
   server. If the site's code is a git clone, commit them or discard them
   (`git checkout composer.json composer.lock`) before the next `git pull`.
2. Empties and recreates `php/`, `css/` and `js/` in the site's uploads directory. This runs in the
   site's tools container as root, so it needs no `sudo` on the host, and it also clears files that
   `www-data` can't delete (for example ones a migration copied in as another user). The recreated
   directories belong to `www-data` again, as php-fpm needs.
3. The Drush commands in `drush_commands`, in order. By default `drush updb -y`, then `drush cr`
4. `prm <site> restart php`, so opcache drops the old code

It doesn't run `prm <site> deploy` or `drush deploy`, because those include `config:import`.
Importing config on every site unattended can wipe a site's config if its sync directory is empty or
stale. When a site has config to import, run `bin/prm <site> drush cim` yourself.

If a step fails, the script skips the rest of that site, moves on to the next one, lists the
failed sites at the end and exits non-zero.

## Options

| Option | What it does |
|---|---|
| `--site=alpha,beta` | Only these sites |
| `--skip=gamma` | Every Drupal site except these |
| `--no-composer` | Skip the composer step |
| `--dry-run` | Print the `prm` commands without running them |
| `--prm=/path/to/prometheus` | Only when run outside Prometheus (see below) |

For example, `bin/prm update-drupals --site=alpha --dry-run`.

## Configuration

The defaults are in `robo.yml`. To override them on one host, put `update-drupals.yml` at the top
of the Prometheus checkout, using the same keys. Prometheus's `.gitignore` already excludes that
file. For example:

```yaml
composer_args: 'install --no-dev --no-interaction'   # install what each lock pins; don't update core
clear_file_dirs: []
drush_commands:
  - 'updb -y'
  - 'state:set system.maintenance_mode 0 --input-format=integer'
  - 'cr'
```

The script doesn't pull new code. If a site's code is a git clone, `git pull` in
`sites/<name>/app` first.

## Running it without Prometheus's container

On a machine with PHP 8.2+ and Composer, and a user that can run `bin/prm` (in the `docker` group):

```bash
composer install
vendor/bin/robo updateme --prm=/opt/prometheus
```

## License

GPL3
