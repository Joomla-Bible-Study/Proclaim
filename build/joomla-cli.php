<?php

/**
 * Run Joomla's console on a test site from the gate's shell scripts, on this
 * machine or inside the site's DDEV container.
 *
 * A DDEV site's configuration.php names its database by a host only the
 * container resolves, so its console has to run inside the container. The
 * route is chosen as cwm-build-tools chooses it (`Dev\JoomlaCli`), and an
 * install goes through `Dev\ExtensionInstaller`, which copies a zip from
 * outside the site to where the container can read it.
 *
 * Usage:
 *   php build/joomla-cli.php <site> extension:install [-n] --path=<zip>
 *   php build/joomla-cli.php <site> extension:remove [-n] <extension-id>
 *   php build/joomla-cli.php <site> <any other console command> [options]
 *
 * A relative zip path is read from the current directory. The exit code is
 * the console's.
 *
 * @package    Proclaim.Build
 * @copyright  (C) 2026 CWM Team All rights reserved
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 *
 * @since __DEPLOY_VERSION__
 */

declare(strict_types=1);

use CWM\BuildTools\Dev\ExtensionInstaller;
use CWM\BuildTools\Dev\InstallResult;
use CWM\BuildTools\Dev\JoomlaCli;

require \dirname(__DIR__) . '/libraries/vendor/autoload.php';

$site = (string) ($argv[1] ?? '');
$args = \array_slice($argv, 2);

if ($site === '' || $args === [] || !is_file($site . '/cli/joomla.php')) {
    fwrite(STDERR, "Usage: php build/joomla-cli.php <site> <console command> [options]\n");

    exit(2);
}

$command = $args[0];

// ExtensionInstaller always runs without interaction, so -n adds nothing there.
$options = array_values(array_filter(
    \array_slice($args, 1),
    static fn (string $arg): bool => $arg !== '-n' && $arg !== '--no-interaction'
));

if ($command === 'extension:install') {
    $paths = array_values(array_filter($options, static fn (string $arg): bool => str_starts_with($arg, '--path=')));
    $path  = $paths === [] ? '' : substr($paths[0], \strlen('--path='));

    if ($path === '') {
        fwrite(STDERR, "extension:install needs --path=<zip>.\n");

        exit(2);
    }

    exit(report((new ExtensionInstaller())->install(realpath($path) ?: $path, $site)));
}

if ($command === 'extension:remove' && \count($options) === 1 && ctype_digit($options[0])) {
    exit(report((new ExtensionInstaller())->uninstall((int) $options[0], $site)));
}

$cli     = new JoomlaCli($site);
$process = proc_open($cli->command($args), [STDIN, STDOUT, STDERR], $pipes, $cli->inContainer() ? $site : null);

exit(\is_resource($process) ? proc_close($process) : 1);

/**
 * Print what an install or removal reported, and return its exit code.
 *
 * @param   InstallResult  $result  The console's result
 *
 * @return  int  The console's exit code
 *
 * @since   __DEPLOY_VERSION__
 */
function report(InstallResult $result): int
{
    echo $result->stdout;
    fwrite(STDERR, $result->stderr);

    return $result->exitCode;
}
