<?php

declare(strict_types=1);

/**
 * Assert a site on the previous release is actually offered this one.
 *
 * The second half of the post-release check. verify-update-stream.php reads the
 * ARS stream directly and asserts what it declares; this asserts what a Joomla
 * site does with it — the update site row the site actually holds, the fetch,
 * #__updates, and Joomla's own version comparison. That gap is where "the XML
 * looks right but nobody is offered the update" lives, and it is where 10.3.4
 * through 10.4.0 shipped invisible to every Joomla 5 site.
 *
 * ⚠️ NOT a CI gate. It fetches the live update stream over the network, so
 * wiring it into ci.yml buys a flake on every pull request and tells you
 * nothing about the branch. It belongs in the post-release checklist, run
 * locally, alongside verify-update-stream.php.
 *
 * WHY THIS NEEDS NO SECOND SITE. Joomla decides whether an update is newer by
 * comparing against #__extensions.manifest_cache, not against the files on
 * disk (Updater.php, the version_compare on the decoded manifest_cache). A
 * second install kept at the previous release would feed the same comparison
 * the same input. So this rewrites that value, runs the real discovery, and
 * puts it back — the release gate can keep sole ownership of the test site.
 *
 * ⚠️ BOTH com_proclaim AND pkg_proclaim ARE SET BACK. ExtensionAdapter keeps a
 * single $this->latest while parsing a whole stream and never consults element
 * or type: of the entries this site may take (stability, targetplatform,
 * php_minimum), the highest version wins and the rest are discarded. Which
 * element that winner names depends on the stream:
 *   - a com_proclaim entry at the same version as the newest pkg_proclaim
 *     entry, parsed first, wins the tie, and the offer is a com_proclaim row;
 *   - with only package entries left, as when the stream's one com_proclaim
 *     entry is a beta a stable site skips, the offer is a pkg_proclaim row.
 * Setting back only one of the two answers "offered nothing" whenever the
 * stream names the other, which is exactly the answer this script exists to
 * distrust. So both are set back, and an offer on either row counts.
 *
 * Usage:
 *   php build/verify-update-offered.php <expected-version> [previous-version]
 *
 * Exit codes:
 *   0  the site was offered the expected version, and was not offered one when
 *      it already had it
 *   1  a check failed, or the site could not be restored afterwards
 *   2  wrong invocation
 *
 * @package    Proclaim.Build
 * @since      10.7.1
 * @license    GNU General Public License version 2 or later; see LICENSE.txt
 */

use CWM\BuildTools\Dev\ExtensionQuery;
use CWM\BuildTools\Dev\JoomlaCli;
use CWM\BuildTools\Dev\PropertiesReader;
use CWM\BuildTools\Dev\TestSite;

$root = \dirname(__DIR__);

require $root . '/libraries/vendor/autoload.php';

$expected = $argv[1] ?? '';
$previous = $argv[2] ?? '';

if ($expected === '') {
    fwrite(STDERR, "Usage: php build/verify-update-offered.php <expected-version> [previous-version]\n");

    exit(2);
}

if ($previous === '') {
    // ⚠️ Not versions.json: post-release its "current" is the version being
    // verified, so deriving the previous release from it gives the same
    // number twice and the comparison can never be true.
    $tags = [];
    exec('git -C ' . escapeshellarg($root) . ' tag --sort=-v:refname', $tags);
    $tags = array_values(array_filter(array_map(
        static fn (string $t): string => ltrim(trim($t), 'v'),
        $tags
    )));

    // A stable release is compared with the stable release before it: a beta
    // tag such as 11.0.0-beta1 is not where a stable site comes from.
    if (preg_match('/^\d+\.\d+\.\d+$/', $expected) === 1) {
        $tags = array_values(array_filter(
            $tags,
            static fn (string $t): bool => preg_match('/^\d+\.\d+\.\d+$/', $t) === 1
        ));
    }

    foreach ($tags as $tag) {
        if ($tag !== $expected && version_compare($tag, $expected, '<')) {
            $previous = $tag;
            break;
        }
    }
}

if ($previous === '' || version_compare($previous, $expected, '>=')) {
    fwrite(STDERR, "Could not determine a previous release below {$expected}. Pass one explicitly.\n");

    exit(1);
}

$reader   = new PropertiesReader($root . '/build.properties');
$installs = $reader->installsFor('test');

if ($installs === []) {
    fwrite(STDERR, "No role=test install in build.properties — nothing to check.\n");

    // ⚠️ Not exit(0). A verification with no target verified nothing.
    exit(1);
}

$failures = 0;

foreach ($installs as $install) {
    echo "=== update offered on {$install->id} ({$install->path}) ===\n";
    echo "    asking whether a site on {$previous} is offered {$expected}\n";

    $cli = $install->path . '/cli/joomla.php';

    if (!is_file($cli)) {
        fwrite(STDERR, "  FAIL no Joomla console at {$cli}\n");
        $failures++;

        continue;
    }

    try {
        $site = TestSite::fromInstall($install);
        $pdo  = $site->db();
    } catch (\RuntimeException $e) {
        fwrite(STDERR, '  FAIL ' . $e->getMessage() . "\n");
        $failures++;

        continue;
    }

    $query = new ExtensionQuery($site);

    if ($query->id('component', 'com_proclaim') === null) {
        fwrite(STDERR, "  FAIL com_proclaim is not registered on this site.\n");
        $failures++;

        continue;
    }

    $extensions = $site->table('#__extensions');
    $updates    = $site->table('#__updates');
    $sites      = $site->table('#__update_sites');

    // extension_id => [element, original manifest_cache]. The package may be
    // missing on a site that installed the component alone; the component
    // then carries the check by itself.
    $targets = [];

    foreach (['component' => 'com_proclaim', 'package' => 'pkg_proclaim'] as $type => $element) {
        $eid = $query->id($type, $element);

        if ($eid === null) {
            continue;
        }

        $cache = (string) $pdo
            ->query("SELECT manifest_cache FROM {$extensions} WHERE extension_id = " . (int) $eid)
            ->fetchColumn();

        if ($cache === '') {
            fwrite(STDERR, "  FAIL {$element} has no manifest_cache to compare against.\n");
            $failures++;

            continue 2;
        }

        $targets[(int) $eid] = [$element, $cache];
    }

    /**
     * Run Joomla's own discovery and report what it recorded for Proclaim.
     *
     * @return array{version: ?string, checked: bool}
     */
    $discover = static function () use ($install, $pdo, $updates, $sites): array {
        // findUpdates() purges #__updates and zeroes every timestamp first, so
        // a row afterwards was written by this run and cannot be a leftover.
        // For a DDEV site the console runs inside the container, where the
        // database host resolves.
        $console = proc_open(
            (new JoomlaCli($install->path))->command(['update:extensions:check']),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $install->path
        );

        if (\is_resource($console)) {
            stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($console);
        }

        // Either row is the offer: which one Joomla writes depends on the
        // element the stream's winning entry names (see the file docblock).
        $version = $pdo
            ->query(
                "SELECT version FROM {$updates} WHERE element IN ('com_proclaim', 'pkg_proclaim')"
                . " ORDER BY element = 'pkg_proclaim' DESC LIMIT 1"
            )
            ->fetchColumn();

        $stamp = (int) $pdo
            ->query("SELECT MAX(last_check_timestamp) FROM {$sites}")
            ->fetchColumn();

        return [
            'version' => $version === false ? null : (string) $version,
            // ⚠️ A run that never reached the network leaves this at zero and
            // reports "no updates available" — the same words as a real,
            // correct answer. Without this, a site that cannot resolve the
            // update host passes the negative check and fails the positive one
            // for a reason that has nothing to do with the release.
            'checked' => $stamp > 0,
        ];
    };

    $restored = false;

    try {
        // --- negative control -------------------------------------------------
        // The site is on $expected already. Nothing may be offered. Without
        // this, a script that reports "offered" unconditionally passes forever.
        $before = $discover();

        if (!$before['checked']) {
            fwrite(STDERR, "  FAIL the update sites were never contacted; nothing below means anything.\n");
            $failures++;
        } elseif ($before['version'] !== null) {
            fwrite(
                STDERR,
                "  FAIL a site already on {$expected} was offered {$before['version']}.\n"
            );
            $failures++;
        } else {
            echo "    ok  a site already on {$expected} is offered nothing\n";
        }

        // --- the question ------------------------------------------------------
        $write = $pdo->prepare("UPDATE {$extensions} SET manifest_cache = :m WHERE extension_id = :id");

        foreach ($targets as $eid => [$element, $cache]) {
            $manifest = json_decode($cache, true);

            if (!\is_array($manifest) || !isset($manifest['version'])) {
                throw new \RuntimeException("{$element}'s manifest_cache is not readable JSON carrying a version.");
            }

            $manifest['version'] = $previous;
            $write->execute([':m' => json_encode($manifest), ':id' => $eid]);
        }

        $after = $discover();

        if (!$after['checked']) {
            fwrite(STDERR, "  FAIL the update sites were never contacted.\n");
            $failures++;
        } elseif ($after['version'] === null) {
            fwrite(
                STDERR,
                "  FAIL a site on {$previous} was offered nothing. The stream may be correct and still "
                . "not reach anyone — check the update site URL, its targetplatform against this site's "
                . "Joomla version, and php_minimum against its PHP.\n"
            );
            $failures++;
        } elseif ($after['version'] !== $expected) {
            fwrite(STDERR, "  FAIL a site on {$previous} was offered {$after['version']}, not {$expected}.\n");
            $failures++;
        } else {
            echo "    ok  a site on {$previous} is offered {$expected}\n";
        }
    } catch (\Throwable $e) {
        fwrite(STDERR, '  FAIL ' . $e->getMessage() . "\n");
        $failures++;
    } finally {
        // ⚠️ The restore is the dangerous half. A manifest_cache left at the
        // previous release makes verify-installed-version.php — a release gate
        // — report a confident wrong answer on the next run. Put it back, then
        // read it back, and fail the script if it did not take even when every
        // check above passed.
        $restored = true;
        $notBack  = [];

        foreach ($targets as $eid => [$element, $cache]) {
            try {
                $put = $pdo->prepare("UPDATE {$extensions} SET manifest_cache = :m WHERE extension_id = :id");
                $put->execute([':m' => $cache, ':id' => $eid]);

                $now = (string) $pdo
                    ->query("SELECT manifest_cache FROM {$extensions} WHERE extension_id = " . $eid)
                    ->fetchColumn();

                if ($now !== $cache) {
                    $restored  = false;
                    $notBack[] = $element;
                }
            } catch (\Throwable $e) {
                $restored  = false;
                $notBack[] = $element;
                fwrite(STDERR, "  RESTORE ERROR {$element}: " . $e->getMessage() . "\n");
            }
        }

        // Leave no offer sitting in the interface for a version the site has.
        try {
            $pdo->exec("DELETE FROM {$updates} WHERE element IN ('com_proclaim', 'pkg_proclaim')");
        } catch (\Throwable) {
            // Cosmetic; the next check purges the table anyway.
        }

        $names = implode(' and ', array_column($targets, 0));

        if ($restored) {
            echo "    ok  {$names} manifest_cache restored\n";
        } else {
            fwrite(
                STDERR,
                '  FAIL ' . implode(' and ', $notBack) . " manifest_cache was NOT restored on {$install->path}. "
                . "Put it back before running any release gate against this site.\n"
            );
            $failures++;
        }
    }
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} check(s) failed.\n");

    exit(1);
}

echo "\nThe update is offered to a site on the previous release.\n";

exit(0);
