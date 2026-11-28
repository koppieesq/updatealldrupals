<?php
/**
 * Update every Drupal site hosted in a Prometheus (prm) installation.
 *
 * Each site is its own Docker stack, so everything here goes through
 * `bin/prm <site> ...`: composer runs as the owner of the site's app/,
 * drush and file cleanup run as www-data inside the site's tools container.
 * No sudo is needed; the user running this must be able to run prm (i.e. be
 * in the docker group).
 *
 * @see http://robo.li/
 * @see https://github.com/koppieesq/prometheus
 */
use Robo\Common\ConfigAwareTrait;
use Robo\Contract\ConfigAwareInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

class RoboFile extends \Robo\Tasks implements ConfigAwareInterface
{
  use ConfigAwareTrait;

  /**
   * Update all Drupal sites in a Prometheus installation.
   *
   * @option prm Path to the Prometheus checkout (overrides prometheus_root in robo.yml).
   * @option site Only these sites (comma-separated prm site names); every drupal/headless site if omitted.
   * @option skip Leave these sites out (comma-separated).
   * @option no-composer Skip `composer install`.
   * @option dry-run Print the commands without running them.
   */
  public function updateme($opts = [
    'prm' => NULL,
    'site' => NULL,
    'skip' => NULL,
    'no-composer' => FALSE,
    'dry-run' => FALSE,
  ]) {
    $io = new SymfonyStyle($this->input(), $this->output());
    $io->title('UPDATE ALL THE THINGS!!!');

    $config = $this->getConfig()->export();
    $root = rtrim($opts['prm'] ?: ($config['prometheus_root'] ?? '/opt/prometheus'), '/');
    $prm = $root . '/bin/prm';
    if (!is_executable($prm)) {
      throw new \RuntimeException("prm not found at $prm. Set prometheus_root in robo.yml or pass --prm.");
    }

    $types = $config['site_types'] ?? ['drupal', 'headless'];
    $composerArgs = $config['composer_args'] ?? 'install --no-dev --no-interaction';
    $clearDirs = $config['clear_file_dirs'] ?? ['php', 'css', 'js'];
    $commands = $config['commands'] ?? [];
    $restartPhp = $config['restart_php'] ?? TRUE;
    $dryRun = (bool) $opts['dry-run'];

    $sites = $this->discoverSites($root . '/sites', $types);
    if ($opts['site']) {
      $wanted = $this->csv($opts['site']);
      $unknown = array_diff($wanted, array_keys($sites));
      if ($unknown) {
        throw new \RuntimeException('Not a ' . implode('/', $types) . ' site: ' . implode(', ', $unknown));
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
        $steps[] = ['composer', "composer $composerArgs"];
      }

      if ($clearDirs) {
        // The uploads dir is mounted at /var/www/html/<FILES_PATH> in the
        // tools container, which runs as www-data (the owner of the uploads).
        $filesDir = '/var/www/html/' . trim($env['FILES_PATH'] ?? 'web/sites/default/files', '/');
        $dirs = implode(' ', array_map('escapeshellarg', $clearDirs));
        $script = 'cd ' . escapeshellarg($filesDir) . " && rm -rf $dirs && mkdir -p $dirs";
        $steps[] = ['clear file cache', 'compose run --rm --no-deps -T tools sh -c ' . escapeshellarg($script)];
      }

      foreach ($commands as $cmd) {
        $steps[] = ["drush $cmd", "drush $cmd"];
      }

      if ($restartPhp) {
        // PHP_OPCACHE_VALIDATE=0 means php-fpm won't notice new code until restarted.
        $steps[] = ['restart php', 'restart php'];
      }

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
   * Find prm sites of the given types: [name => parsed site.env].
   */
  private function discoverSites(string $sitesDir, array $types): array {
    if (!is_dir($sitesDir)) {
      throw new \RuntimeException("No sites directory at $sitesDir");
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
