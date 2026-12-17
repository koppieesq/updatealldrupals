<?php
/**
 * Update every Drupal site hosted in a Prometheus (prm) installation.
 *
 * Normally run by Prometheus itself, as `bin/prm update-drupals`, which runs
 * this inside a container (the host needs only Docker). It can also run
 * directly on a host that has PHP: `vendor/bin/robo updateme --prm=<dir>`.
 *
 * Each site is its own Docker stack, so everything goes through
 * `bin/prm <site> ...`. Per site: composer update of Drupal core (within
 * composer.json's constraints, so security releases land; an exact pin such
 * as "11.4.12" is first loosened to "~11.4.12"), clear the aggregated
 * CSS/JS and Twig caches in the uploads dir, the drush_commands (by default
 * `updb -y` and `cr`), then restart php so opcache drops the old code.
 * Deliberately not `prm <site> deploy`: its `drush deploy` runs config:import,
 * which isn't safe to do unattended on every site.
 *
 * Settings: robo.yml (defaults), overridden by <prometheus>/update-drupals.yml
 * if it exists.
 *
 * @see http://robo.li/
 * @see https://github.com/koppieesq/prometheus
 */
use Robo\Common\ConfigAwareTrait;
use Robo\Contract\ConfigAwareInterface;
use Robo\Tasks;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Yaml\Yaml;

class RoboFile extends Tasks implements ConfigAwareInterface
{
  use ConfigAwareTrait;

  /**
   * The default composer step: newest Drupal core its composer.json allows.
   *
   * `drupal/core` too, because `drupal/core-*` doesn't match a site that
   * requires core directly. Quoted: this line goes through a shell.
   */
  private const COMPOSER_ARGS = "update drupal/core 'drupal/core-*' --with-all-dependencies --no-dev --no-interaction";

  /**
   * Update all Drupal sites in a Prometheus installation.
   *
   * @option prm Path to the Prometheus checkout (overrides $PRM_ROOT and prometheus_root).
   * @option site Only these sites (comma-separated prm site names); every drupal/headless site if omitted.
   * @option skip Leave these sites out (comma-separated).
   * @option no-composer Skip the composer step (by default, updating Drupal core).
   * @option dry-run Print the commands without running them.
   */
  public function updateme($opts = [
    'prm' => NULL,
    'site' => NULL,
    'skip' => NULL,
    'no-composer' => FALSE,
    'dry-run' => FALSE,
  ]): int {
    $io = new SymfonyStyle($this->input(), $this->output());
    $io->title('UPDATE ALL THE THINGS!!!');

    $config = $this->getConfig()->export();
    $root = rtrim($opts['prm'] ?: (getenv('PRM_ROOT') ?: ($config['prometheus_root'] ?? '/opt/prometheus')), '/');
    $prm = $root . '/bin/prm';
    if (!is_executable($prm)) {
      throw new RuntimeException("prm not found at $prm. Pass --prm, or set prometheus_root in robo.yml.");
    }
    $overrides = $root . '/update-drupals.yml';
    if (is_file($overrides)) {
      $config = array_replace($config, Yaml::parseFile($overrides) ?? []);
    }

    $types = $config['site_types'] ?? ['drupal', 'headless'];
    $composerArgs = $config['composer_args'] ?? self::COMPOSER_ARGS;
    $clearDirs = $config['clear_file_dirs'] ?? ['php', 'css', 'js'];
    $drushCommands = $config['drush_commands'] ?? ['updb -y', 'cr'];
    if (isset($config['drush_after_deploy'])) {
      $io->warning("drush_after_deploy is no longer read: there's no deploy step now. List every drush command in drush_commands.");
    }
    $dryRun = (bool) $opts['dry-run'];

    $sites = $this->discoverSites(getenv('PRM_SITES_DIR') ?: $root . '/sites', $types);
    if ($opts['site']) {
      $wanted = $this->csv($opts['site']);
      $unknown = array_diff($wanted, array_keys($sites));
      if ($unknown) {
        throw new RuntimeException('Not a ' . implode('/', $types) . ' site: ' . implode(', ', $unknown));
      }
      $sites = array_intersect_key($sites, array_flip($wanted));
    }
    if ($opts['skip']) {
      $sites = array_diff_key($sites, array_flip($this->csv($opts['skip'])));
    }
    if (!$sites) {
      $io->warning('No sites to update.');
      return 0;
    }
    $io->info('Prometheus: ' . $root . "\nSites: " . implode(', ', array_keys($sites)));

    $failed = [];
    foreach ($sites as $site => $env) {
      $io->section($site);
      $steps = [];

      if (!$opts['no-composer']) {
        // An exact core pin (`"drupal/core-recommended": "11.4.12"`) leaves
        // `composer update` nothing to update to, and composer refuses the
        // pinned version itself once it has a security advisory.
        if (preg_match('/^\s*update\b/', $composerArgs)) {
          foreach ($this->exactCorePins($env) as $section => $pins) {
            $args = implode(' ', array_map(
              fn($name, $version) => escapeshellarg("$name:~$version"),
              array_keys($pins), $pins,
            ));
            $dev = $section === 'require-dev' ? ' --dev' : '';
            $steps[] = ["loosen exact core pins ($section)", "composer require$dev --no-update --no-interaction $args"];
          }
        }
        $steps[] = ['composer', "composer $composerArgs"];
      }

      if ($clearDirs) {
        // The uploads dir is mounted at /var/www/html/<FILES_PATH> in the
        // tools container. As root (-u 0): files in these caches that belong
        // to another user (a migrated site's, or root's) would stop www-data
        // deleting them, and the site would never reach updb. Then the
        // recreated dirs go back to www-data, which php-fpm writes them as.
        $filesDir = '/var/www/html/' . trim($env['FILES_PATH'] ?? 'web/sites/default/files', '/');
        $dirs = implode(' ', array_map('escapeshellarg', $clearDirs));
        $script = 'cd ' . escapeshellarg($filesDir) . " && rm -rf $dirs && mkdir -p $dirs && chown www-data:www-data $dirs";
        $steps[] = ['clear file cache', 'compose run --rm --no-deps -T -u 0 tools sh -c ' . escapeshellarg($script)];
      }

      foreach ($drushCommands as $cmd) {
        $steps[] = ["drush $cmd", "drush $cmd"];
      }

      // Last, so php starts on the new code and the cache drush just rebuilt
      // (with PHP_OPCACHE_VALIDATE=0 it would otherwise keep serving the old code).
      $steps[] = ['restart php', 'restart php'];

      foreach ($steps as [$label, $args]) {
        $line = escapeshellarg($prm) . ' ' . escapeshellarg($site) . ' ' . $args;
        if ($dryRun) {
          $io->text($line);
          continue;
        }
        $io->text("<info>></info> $label");
        $result = $this->taskExec($line)->dir($root)->printOutput(TRUE)->run();
        if (!$result->wasSuccessful()) {
          $io->error("$site: '$label' failed; skipping the rest of this site.");
          $failed[] = $site;
          break;
        }
      }
    }

    if ($failed) {
      $io->error('Failed: ' . implode(', ', $failed));
      return 1;
    }
    $io->success('All done!  Pat yourself on the back for a job well done.');
    return 0;
  }

  /**
   * Drupal core packages the site's composer.json pins to one exact version.
   *
   * @return array
   *   ['require' => [name => '11.4.12', ...], 'require-dev' => [...]], only
   *   the sections that have one. Each becomes ~11.4.12: newer patch releases
   *   of the same minor (where security releases land), never a new minor.
   */
  private function exactCorePins(array $env): array {
    $project = trim($env['PROJECT_DIR'] ?? '.', '/');
    $file = rtrim($env['SITE_DIR'] ?? '', '/') . '/app' . ($project === '' || $project === '.' ? '' : "/$project") . '/composer.json';
    $json = is_file($file) ? json_decode((string) file_get_contents($file), TRUE) : NULL;
    if (!is_array($json)) {
      return [];
    }
    $pins = [];
    foreach (['require', 'require-dev'] as $section) {
      foreach ($json[$section] ?? [] as $name => $constraint) {
        if (preg_match('#^drupal/core(-[a-z0-9-]+)?$#', $name)
          && is_string($constraint)
          && preg_match('/^(?:==?)?v?(\d+\.\d+\.\d+)$/', trim($constraint), $m)) {
          $pins[$section][$name] = $m[1];
        }
      }
    }
    return $pins;
  }

  /**
   * Find prm sites of the given types: [name => parsed site.env].
   */
  private function discoverSites(string $sitesDir, array $types): array {
    if (!is_dir($sitesDir)) {
      throw new RuntimeException("No sites directory at $sitesDir");
    }
    $sites = [];
    foreach (glob($sitesDir . '/*/site.env') as $file) {
      $env = $this->parseEnv($file);
      if (in_array($env['APP_TYPE'] ?? 'generic', $types, TRUE)) {
        $sites[basename(dirname($file))] = $env;
      }
    }
    ksort($sites);
    return $sites;
  }

  /**
   * Parse a site.env the way prm's envget does: last KEY=value wins, quotes stripped.
   */
  private function parseEnv(string $file): array {
    $env = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
      if (preg_match('/^([A-Z0-9_]+)=(.*)$/', $line, $m)) {
        $env[$m[1]] = trim($m[2], '"\'');
      }
    }
    return $env;
  }

  private function csv(string $value): array {
    return array_values(array_filter(array_map('trim', explode(',', $value))));
  }

}
