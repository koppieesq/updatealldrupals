# updatealldrupals

A Robo script that updates every Drupal site hosted in a
[Prometheus](https://github.com/koppieesq/prometheus) (`prm`) installation.

Each Prometheus site is its own Docker stack, so the script doesn't touch PHP, Composer or Drush on
the host. It finds the Drupal sites under `<prometheus>/sites/` (any site whose `site.env` has
`APP_TYPE=drupal` or `headless`) and, for each one, runs:

1. `prm <site> composer install --no-dev --no-interaction`
2. Wipes and recreates `php/`, `css/` and `js/` in the site's uploads directory (inside the site's
   tools container, as `www-data`, so no `sudo` needed)
3. The Drush commands from `robo.yml`, via `prm <site> drush ...`
4. `prm <site> restart php`, so opcache loads the new code

If a step fails, the script skips the rest of that site, moves on to the next one, lists the
failed sites at the end and exits non-zero.

## Requirements

- PHP 8.1+ and Composer on the VPS host (only to run Robo itself)
- A Prometheus checkout, and a user that can run `bin/prm` (a member of the `docker` group)

## Usage

On the VPS, outside the Prometheus checkout:

```bash
git clone https://github.com/koppieesq/updatealldrupals ~/updatealldrupals
cd ~/updatealldrupals
composer install
$EDITOR robo.yml              # set prometheus_root if it isn't /opt/prometheus
vendor/bin/robo updateme
```

Options:

| Option | What it does |
|---|---|
| `--prm=/path/to/prometheus` | Overrides `prometheus_root` |
| `--site=alpha,beta` | Only these sites |
| `--skip=gamma` | Every Drupal site except these |
| `--no-composer` | Skip `composer install` |
| `--dry-run` | Print the `prm` commands without running them |

For example, `vendor/bin/robo updateme --site=alpha --dry-run`.

## Configuration

See the comments in `robo.yml`: the Prometheus path, which site types count as Drupal, the
Composer arguments, which upload subdirectories to clear, the Drush commands and whether to
restart php-fpm.

The script doesn't pull new code. If you deploy with `git pull`, do that first, or use
`bin/prm <site> deploy` (which runs the site's `DEPLOY_COMMAND`, by default `drush deploy`).

## License

GPL3
