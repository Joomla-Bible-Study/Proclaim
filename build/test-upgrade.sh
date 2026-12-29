#!/usr/bin/env bash
#
# Upgrade + migration release test.
#
# Installs the last released package (the real artifact users are on) into a
# clean test site, then installs the freshly-built package over it. Joomla routes
# the second install to update() — running the install scriptfile's update() path
# and every admin/sql/updates migration newer than the recorded #__schemas
# version. Finally confirms the new version is registered and the migration
# columns/tables/indexes exist (i.e. the ADD COLUMN / CREATE TABLE steps ran
# without collision).
#
# It also plants a locally downloaded Bible translation and live provider-cache
# rows in the baseline and checks they are still there afterwards —
# lib_cwmscripture's uninstall SQL used to run on every update and drop all three
# scripture tables, verses and cached passages alike.
#
# The final phases then exercise the uninstall guards, which is destructive and
# so runs last: that the consumer-registry schema landed, that removing the
# library while Proclaim is installed is refused, and that a registered
# third-party consumer stops a package uninstall from dropping the shared tables,
# and that an extension which never registered is still protected because the
# library finds its namespace references on disk.
#
# Run via: composer test:upgrade
#
# @since 10.3.3

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

BIN="libraries/vendor/bin"

NEWVER="$(php -r '$v=json_decode(file_get_contents("build/versions.json"),true); echo $v["active_development"]["version"] ?? "";')"
BASEVER="$(php -r '$v=json_decode(file_get_contents("build/versions.json"),true); echo $v["current"]["version"] ?? "";')"

if [ -z "$NEWVER" ] || [ -z "$BASEVER" ]; then
    echo "ERROR: could not resolve versions (active_development / current) from build/versions.json" >&2
    exit 1
fi

# The version this run is validating an upgrade *to*, which is not always the
# version the artifact is labelled with.
#
# cwm-release exports CWM_RELEASE_VERSION for the test:release gate, because the
# gate runs before the bump and nothing on disk names the release yet
# (Joomla-Bible-Study/cwm-build-tools#101). Without it the guard below compares
# the last release against the development pointer, which answers a different
# question than the one it is asked during a release.
#
# It deliberately does not become NEWVER. `cwm-build --version` only substitutes
# the output *filename*; the manifest inside the zip is whatever is on disk, so
# the label has to keep tracking the manifests or the package claims a version
# it does not carry. Nothing downstream — build-package.sh, verify-migrations.php
# — sees anything different from before.
#
# Unset outside a release — a nightly, a PR, or a hand run — and then
# active_development is genuinely the build under test.
TARGETVER="${CWM_RELEASE_VERSION:-$NEWVER}"

if [ "$TARGETVER" = "$BASEVER" ]; then
    if [ -n "${CWM_RELEASE_VERSION:-}" ]; then
        echo "ERROR: the version being released ($TARGETVER) is already the last release." >&2
        echo "       There is nothing to upgrade from. Release a newer version." >&2
    else
        echo "ERROR: active-development version ($NEWVER) equals the last release ($BASEVER)." >&2
        echo "       The upgrade path only fires when the new build is newer — bump before testing." >&2
    fi

    exit 1
fi

# ⚠️ The version in versions.json is a label; the version the package *declares*
# is what Joomla upgrades against. They are maintained in different places and
# were silently different for the whole of every development cycle (#1862):
# versions.json said 10.5.10-dev while every manifest still read 10.5.9, because
# manifests were only bumped at release. `cwm-build --version` names the
# artifact and does not touch them.
#
# So this harness printed "10.5.9 -> 10.5.10-dev" while installing a package
# that declared 10.5.9 at both ends — a from == to upgrade. Migrations gated on
# the version being upgraded *from* (#1842, #1858) were therefore exercised in
# the one state where a gate that never fires and a gate that works look
# identical.
#
# Checked here rather than after the 17 phases: the run takes minutes, and every
# assertion in it would pass regardless.
# Read the path from cwm-build.config.json rather than hardcoding one.
# admin/proclaim.xml is a symlink cwm-link creates and is not tracked, so a
# fresh CI clone does not have it — a guard that reads it would fail there for
# a reason that has nothing to do with what it checks.
PKGMANIFEST="$(php -r '
    $c = json_decode(file_get_contents("cwm-build.config.json"), true);
    echo $c["manifests"]["package"] ?? "";
')"

if [ -z "$PKGMANIFEST" ] || [ ! -f "$PKGMANIFEST" ]; then
    echo "ERROR: could not locate the package manifest via cwm-build.config.json." >&2
    exit 1
fi

MANIFESTVER="$(php -r '
    $x = @simplexml_load_file($argv[1]);
    echo $x === false ? "" : (string) $x->version;
' "$PKGMANIFEST")"

if [ -z "$MANIFESTVER" ]; then
    echo "ERROR: could not read <version> from ${PKGMANIFEST}." >&2
    exit 1
fi

if [ "$MANIFESTVER" != "$TARGETVER" ]; then
    echo "ERROR: ${PKGMANIFEST} declares ${MANIFESTVER}, but this run claims to test" >&2
    echo "       an upgrade to ${TARGETVER}." >&2
    echo "" >&2

    if [ "$MANIFESTVER" = "$BASEVER" ]; then
        echo "       The manifests still carry the last released version, so the" >&2
        echo "       'upgrade' would install ${BASEVER} over ${BASEVER} and prove nothing." >&2
        echo "" >&2
        echo "       Open the cycle properly:" >&2
        echo "         composer version -- -v ${TARGETVER}" >&2
    else
        echo "       versions.json and the manifests disagree. Reconcile them before" >&2
        echo "       trusting this harness." >&2
    fi

    exit 1
fi

BASEZIP="build/dist/pkg_proclaim-${BASEVER}.zip"
NEWZIP="build/dist/pkg_proclaim-${NEWVER}.zip"

# ⚠️ Coverage this run did not exercise, so a skip can never read as a pass.
#
# Phase 10's checks are conditional on a scripture consumer being installed, and
# when none was they simply did not run -- no output, exit 0, "UPGRADE TEST
# PASSED" all the same. The same code produced a clean 17/17 and a 3-assertion
# failure depending only on what the site happened to carry, and the difference
# was invisible in the log (#1866). Every conditional block records here instead,
# and the closing banner refuses to claim an unqualified pass while this is set.
#
# ⚠️ Two kinds, kept apart on purpose. A phase retired by decision is not news and
# must not raise an alarm every run — do that and the alarm stops being read,
# which is how the silent skip survived in the first place. Only coverage lost to
# ambient state is a warning, because that is the kind that varies between runs
# and can quietly stop testing what you think it tests.
#
# Newline-delimited strings rather than arrays: bash 3.2 is what ships on macOS,
# and expanding an empty array under `set -u` is an error there.
SKIPPED=""
RETIRED=""

# skip_phase <phase label> <reason> — coverage lost to this run's site state.
skip_phase() {
    SKIPPED="${SKIPPED}  - ${1}: ${2}
"
    echo "   !! SKIPPED ${1} — ${2}"
}

# retired_phase <phase label> <reason> — coverage dropped by decision, every run.
retired_phase() {
    RETIRED="${RETIRED}  - ${1}: ${2}
"
    echo "   -- retired ${1} — ${2}"
}

# Phases 15/16 plant a pre-1.1.5 armed uninstall SQL *and* the <uninstall><sql>
# manifest declaration that makes Joomla run it. `disarm` deliberately reverts
# only the file -- phase 16 has to prove the disarmed file is what saves the
# data while the declaration still stands -- so the declaration is cleaned up
# here instead.
#
# ⚠️ A trap, not a final phase. cwm-reset-testsite clears only the Proclaim
# family, so anything left behind survives into the next run (#1860); a run that
# died between phase 15's `arm` and phase 16's `disarm` handed the next run an
# armed library, and phase 10's restore was the first thing to trip it. Cleanup
# that only runs on success cannot fix a leak whose cause is not finishing.
#
# restore-manifest touches the filesystem only and always exits 0, so it cannot
# mask the failure that triggered it.
trap 'php build/verify-scripture-uninstall.php restore-manifest || true' EXIT

echo "========================================================================"
echo " UPGRADE TEST — ${BASEVER}  ->  ${NEWVER}"

# Say so when the artifact is not labelled with the version being released. The
# tree under test is the one that ships; only the stamp differs, because the
# gate runs before the bump. Unstated, that gap reads as though the release
# version itself was exercised — and a phase that appears to have tested
# something it did not is the failure mode #1866, #1869 and #1870 all closed.
if [ "$TARGETVER" != "$NEWVER" ]; then
    echo " Releasing ${TARGETVER} — the build is labelled ${NEWVER} until the bump."
    echo " The tree under test is what ships; the version stamped on it is not."
fi

echo "========================================================================"

echo "-- [1/17] reset test site(s) to a clean slate"
"$BIN/cwm-reset-testsite"

echo "-- [2/17] fetch released baseline ${BASEVER}"
bash build/build-baseline.sh "$BASEVER"

echo "-- [3/17] install baseline ${BASEVER} (the 'before' state)"
"$BIN/cwm-install-zip" --zip "$BASEZIP"

echo "-- [4/17] seed a downloaded translation + provider cache (upgrade must not eat them)"
php build/verify-scripture-upgrade.php seed

echo "-- [5/17] build new full package ${NEWVER}"
bash build/build-package.sh "$NEWVER"

if [ ! -f "$NEWZIP" ]; then
    echo "ERROR: expected build artifact not found: $NEWZIP" >&2
    exit 1
fi

echo "-- [6/17] install ${NEWVER} over ${BASEVER} (triggers update() + migrations)"
"$BIN/cwm-install-zip" --zip "$NEWZIP"

# Immediately after the upgrade, before anything else installs over it: the log
# describes one install, and phase 17 reinstalls on top. What the update decided
# about the legacy migrations is recorded nowhere else — the CLI installer drops
# the on-screen report, and both a gated and an ungated update leave the same
# schema behind for every other assertion here to agree on.
echo "-- [7/17] verify the update reported what it did (and gated the migrations)"
php build/verify-install-log.php update "$BASEVER"
# The line above asserts where the update came FROM. This asserts where it
# ended up: an install that silently did not apply leaves the manifests correct
# and the site behind, and the pre-flight guard cannot tell those apart because
# it only ever reads files (#1862).
php build/verify-installed-version.php "$NEWVER"

echo "-- [8/17] verify registration + migrations"
"$BIN/cwm-verify" --target test
php build/verify-migrations.php "$NEWVER"
# The upgraded state is what a real site is in, and it is the state that
# reported a Database Maintenance error on a live site after 10.5.6 while
# every other assertion here passed.
php build/verify-schema-check.php

echo "-- [9/17] verify the downloaded translation and cached passages survived"
php build/verify-scripture-upgrade.php verify

echo "-- [10/17] verify the consumer registry schema landed and the shipped extensions registered"
php build/verify-scripture-uninstall.php schema
php build/verify-scripture-uninstall.php assert-first-party-registered

# The remaining phases uninstall things, so they run last — the site is expendable
# from here on and cwm-reset-testsite rebuilds it on the next run. Phase 17 puts
# ${NEWVER} back at the end, because test:e2e runs against this install straight
# after and must not be handed the baseline.
# tail -n1: these modes print one value, but any PHP notice would land on stdout
# ahead of it. Taking the last line keeps a stray warning from corrupting the
# path or id — which would otherwise make the CLI fail for the wrong reason and
# turn phase 11 into a false pass.
SITE="$(php build/verify-scripture-uninstall.php site-path | tail -n1)"
JCLI="${SITE}/cli/joomla.php"

if [ ! -f "$JCLI" ]; then
    echo "ERROR: Joomla CLI not found at '$JCLI'." >&2
    echo "       Without it the uninstall phases cannot prove anything." >&2
    exit 1
fi

# Phase 12 asserts that removing pkg_proclaim drops the shared scripture tables,
# which is only true when nothing else uses them. Any other consumer -- Living
# Word is the one that actually bit us (lib_cwmscripture#37) -- makes keeping
# them correct, so the assertion would be testing for a bug.
#
# Clear them here rather than in phase 12 itself: phases 13 and 14 install their
# own consumers to prove the opposite case, and an unrelated one already present
# would let those pass without their fixtures doing anything.
#
# NOTE: cwm-reset-testsite only removes the Proclaim family, so anything taken
# out here stays out. That is fine for a role=test site -- everything from this
# point is destructive by design -- but it does mean a consumer must be
# reinstalled by hand if a later run needs it.
# grep to digits only: this mode prints bare ids with no header, so a stray PHP
# notice on stdout would otherwise be passed to extension:remove as an id.
# Two separate failures, kept separate. `grep` exiting 1 means "no consumer
# installed", which is a legitimate state; the probe exiting non-zero means the
# question could not be answered at all. Piping them together hid the second
# behind the first, so a broken probe read as "no consumers" and skipped the
# phase — the shape this whole sweep is about.
if ! CONSUMER_IDS="$(php build/verify-scripture-uninstall.php other-consumer-ids)"; then
    echo "ERROR: could not enumerate other scripture consumers." >&2
    echo "       Treating that as 'none installed' would skip phase 10 silently." >&2
    exit 1
fi

OTHER_CONSUMERS="$(printf '%s\n' "$CONSUMER_IDS" | grep -E '^[0-9]+$' || true)"

if [ -n "$OTHER_CONSUMERS" ]; then
    # ⚠️ Removing a consumer package takes the shared scripture stack with it,
    # and correcting package_id cannot prevent that. PackageAdapter::
    # removeExtensionFiles() reads the consumer's *installed* manifest from
    # administrator/manifests/packages and resolves every <file> it declares
    # through _getExtensionId($type, $element, $client, $group) -- by element.
    # package_id is never consulted on that path.
    #
    # An earlier reading-plans package (5.7.0 and before) declared lib_cwmscripture, plg_content_scripturelinks
    # and plg_task_cwmscripture as its own children, so all three went with it.
    # plg_system_cwmscripture, which it did not declare, survived -- the
    # correlation was exact (#1860, and the same damage as #1820).
    #
    # So the stack is restored afterwards rather than defended beforehand, and
    # only when something is actually gone. That holds for any consumer whose
    # manifest overlaps ours.
    echo "   clearing other scripture consumers before the uninstall phases:"

    for CID in $OTHER_CONSUMERS; do
        if php build/joomla-cli.php "$SITE" extension:remove -n "$CID" >/dev/null 2>&1; then
            echo "     removed extension id ${CID}"
        else
            echo "ERROR: could not remove scripture consumer id ${CID}." >&2
            echo "       Phase 12 would then fail for the wrong reason." >&2
            exit 1
        fi
    done

    # Only restore what was actually taken. A consumer that declares our
    # extensions as its own children takes them with it; one packaged correctly
    # (CWM Reading Plans ships pkg_cwmscripture whole, undeclared) takes none.
    #
    # ⚠️ The restore is a *library* install, so it routes through
    # LibraryAdapter::install() -> checkExtensionInFilesystem() -> uninstall(),
    # and InstallerAdapter::uninstall() runs parseQueries() regardless of
    # isPackageUninstall() -- i.e. whatever uninstall SQL is on disk executes.
    # Running that when nothing needs restoring is a destructive operation with
    # no upside, which is what made an unconditional reinstall the wrong shape.
    # Not `|| true`: an empty result has to mean "nothing was taken", never "the
    # probe could not tell". Swallowing a failed probe here would skip a restore
    # the run needs and report it as a healthy stack.
    if ! MISSING_STACK="$(php build/verify-scripture-uninstall.php missing-scripture-stack)"; then
        echo "ERROR: could not determine which scripture extensions survived." >&2
        exit 1
    fi

    if [ -z "$MISSING_STACK" ]; then
        echo "   the scripture stack survived the removals — nothing to restore"
    else
        echo "   the removals took part of the scripture stack:"
        echo "$MISSING_STACK" | sed 's/^/     missing: /'

        # Read the version rather than globbing for the newest zip on disk:
        # several pkg_cwmscripture builds accumulate in build/dist, and picking
        # the newest file is how a package once shipped a zip that was not the
        # pinned one.
        SCRIPTUREVER="$(php -r '
            $m = @simplexml_load_file("plugins/content/cwmscripture/build/pkg_cwmscripture.xml");
            echo $m === false ? "" : (string) $m->version;
        ')"
        SCRIPTUREZIP="plugins/content/cwmscripture/build/dist/pkg_cwmscripture-${SCRIPTUREVER}.zip"

        if [ -z "$SCRIPTUREVER" ] || [ ! -f "$SCRIPTUREZIP" ]; then
            echo "ERROR: pkg_cwmscripture build artifact not found: '${SCRIPTUREZIP}'." >&2
            echo "       Phase 5 builds it; without it the stack cannot be restored." >&2
            exit 1
        fi

        if ! php build/joomla-cli.php "$SITE" extension:install --path="$SCRIPTUREZIP" >/dev/null 2>&1; then
            echo "ERROR: could not reinstall ${SCRIPTUREZIP}." >&2
            exit 1
        fi

        echo "     reinstalled pkg_cwmscripture ${SCRIPTUREVER}"
    fi

    # ⚠️ Assert here, not at the next phase's first use. Every phase from 11 on
    # needs a library to test against, so without this the damage surfaces as
    # "No library 'cwmscripture' registered" against whichever assertion ran
    # first -- reporting a missing fixture as a failure of the code under test.
    php build/verify-scripture-uninstall.php assert-library-present

    # ⚠️ Nothing else checks this window: phase 9 verifies the seed *before* a
    # restore can run and phase 12 seeds its own data *after* it, so data
    # destroyed in between left the run reporting PASSED.
    #
    # The library ships with no <uninstall><sql> since 1.1.5, so a restore is
    # inert on a clean site. What makes the window real is that the SQL Joomla
    # runs is the *file on disk*, not the file the release shipped: phases 15/16
    # plant a pre-1.1.5 armed file on purpose, cwm-reset-testsite does not clear
    # the library (#1860), and no system plugin can sweep it here because both
    # disarm sweeps require an admin com_installer page load and this harness is
    # CLI. The EXIT trap above is what keeps that fixture from reaching this line
    # on the next run; this assertion is what catches it if the trap ever fails.
    php build/verify-scripture-upgrade.php verify
else
    # Everything above is conditional on a consumer being here to remove: the
    # removal itself, the stack-survival check, assert-library-present, and the
    # verify that the shared scripture data outlived the window. None of it ran.
    skip_phase "[10/17]" \
        "no other scripture consumer installed — the consumer-removal checks did not run"
fi

# Teardown once, after the last assertion that needs the probe rows, and outside
# the consumer block so it runs either way. It used to be the tail of `verify`,
# which quietly made that mode single-use -- see the note in the probe.
php build/verify-scripture-upgrade.php cleanup

# ⚠️ Both phases below prove a refusal by asserting extension:remove exits
# non-zero -- so an id it cannot use produces the same result as a working
# guard. An empty LIBID (ext-id printing nothing when the lookup fails) makes
# the CLI exit 2, which reads as "refused, as expected" and passes the phase
# while testing nothing. Validate the id before trusting the exit code.
require_ext_id() {
    case "${1:-}" in
        ''|*[!0-9]*)
            echo "ERROR: could not resolve a numeric extension id (got '${1:-}')." >&2
            echo "       Without one, extension:remove fails for the wrong reason and the" >&2
            echo "       refusal these phases assert cannot be distinguished from it." >&2
            exit 1
            ;;
    esac
}

echo "-- [11/17] STILL NEEDED: removing the library alone must be refused"
LIBID="$(php build/verify-scripture-uninstall.php ext-id library cwmscripture | tail -n1)"
require_ext_id "$LIBID"

if php build/joomla-cli.php "$SITE" extension:remove -n "$LIBID" >/dev/null 2>&1; then
    echo "ERROR: extension:remove reported success for lib_cwmscripture." >&2
    echo "       preflight() should have refused it while com_proclaim is installed." >&2
    exit 1
fi

echo "   extension:remove exited non-zero, as expected"
php build/verify-scripture-uninstall.php assert-library-present

echo "-- [12/17] A package removal must leave the whole scripture stack alone"
# Inverted deliberately at 10.5.7 (#1675). This used to assert that removing
# pkg_proclaim DROPPED the shared tables when nothing else used them. Proclaim no
# longer owns any of it: pkg_cwmscripture is not a child of pkg_proclaim, so the
# uninstaller cannot reach the library, the plugin, or the data. Removing that is
# the administrator's deliberate act.
#
# The old "no other consumer" precondition is gone with the drop it guarded.
# Proclaim keeps the stack unconditionally now, so who else uses it is no longer
# part of the question — and since 10.5.7 the bundled pkg_cwmscripture always
# brings plg_task_cwmscripture, so there is always another consumer anyway.
php build/verify-scripture-uninstall.php seed-translation
PKGID="$(php build/verify-scripture-uninstall.php ext-id package pkg_proclaim | tail -n1)"

# No `|| true`. A removal that failed and a removal that succeeded then left
# everything alone look identical in the assertions below, and that ambiguity is
# what turned correct behaviour into a filed bug once already.
if ! php build/joomla-cli.php "$SITE" extension:remove -n "$PKGID"; then
    echo "ERROR: extension:remove failed for pkg_proclaim (id ${PKGID})." >&2
    echo "       The assertions below would be meaningless, so stopping here." >&2
    exit 1
fi

php build/verify-scripture-uninstall.php assert-library-present
php build/verify-scripture-uninstall.php assert-tables-present
# com_proclaim's own uninstall unregisters it, and that now sticks: postflight
# was re-registering it immediately afterwards, because Joomla calls postflight
# on uninstall too and every install-time step in it ran unguarded (#1679).
#
# The registry outlives every Proclaim uninstall now that the scripture stack is
# not removed with it, so a stale row would persist rather than vanish with the
# dropped table (#1662).
php build/verify-scripture-uninstall.php assert-registry-pruned

echo "-- [13/17] STILL NEEDED: a registered consumer blocks a STANDALONE library uninstall"
# Repointed at the standalone path (#1675). The consumer guard used to be
# exercised by a package removal; now that Proclaim never removes the library,
# lib_cwmscripture's own dropTablesIfOrphaned() is the only code that can drop
# these tables, and only on a genuine standalone uninstall.
"$BIN/cwm-install-zip" --zip "$NEWZIP"
php build/verify-scripture-uninstall.php seed-consumer
php build/verify-scripture-uninstall.php seed-translation
LIBID="$(php build/verify-scripture-uninstall.php ext-id library cwmscripture | tail -n1)"
require_ext_id "$LIBID"

if php build/joomla-cli.php "$SITE" extension:remove -n "$LIBID" >/dev/null 2>&1; then
    echo "ERROR: the library was removed while a registered consumer was present." >&2
    exit 1
fi

echo "   extension:remove exited non-zero, as expected"
php build/verify-scripture-uninstall.php assert-tables-present
php build/verify-scripture-uninstall.php assert-library-present

echo "-- [14/17] unregistered-consumer detection is no longer isolatable here"
retired_phase "[14/17]" "retired at 10.5.7 (#1675) — detection is covered by unit tests instead"
# Retired at 10.5.7 (#1675), not silently dropped.
#
# This asserted that a consumer found only by ConsumerScanner — never registered
# — was the reason the tables survived. That required no first-party consumer to
# be installed, and since Proclaim now bundles pkg_cwmscripture, plg_task_cwmscripture
# is always present and always keeps them. The probe correctly refuses to claim
# detection was the cause when something else already is.
#
# Isolating it would mean removing the bundled stack's children individually,
# which Joomla forbids for package children. The detection logic itself is unit
# tested in CWMScriptureLinks, which is where it belongs.
echo "   (see the comment above — covered by unit tests in CWMScriptureLinks)"

# --- library-only update path ------------------------------------------------
#
# Joomla lists lib_cwmscripture separately in the Update Manager (it carries its
# own update server), so an admin can update the library without touching any
# package. No package code runs, and nothing inside the incoming library can help
# either: InstallerAdapter::install() calls checkExtensionInFilesystem() — which
# triggers the OLD library's uninstall — before triggerManifestScript('preflight')
# loads the new script file.
#
# The only defence is code already resident on the site: plg_system_proclaim, or
# plg_system_cwmscripture for non-Proclaim stacks, blanking the legacy SQL on an
# admin com_installer page load. These phases prove the mechanism both ways.
#
# NOTE: this simulates the disarm rather than driving a browser request, so it
# proves the disarm *works*, not that the plugin's event wiring fires. See the
# unit tests in CWMScriptureLinks for the detection logic itself.

# The library zip is no longer a top-level entry in the package: since 10.5.7 the
# scripture stack ships as packages/pkg_cwmscripture.zip, with the library nested
# one level further in (#1675). Take it from the submodule's own dist instead —
# build/build-subpackages.sh has just rebuilt it, and that is the same artifact
# the package wraps.
LIBZIP="build/dist/lib_cwmscripture-only.zip"
LIBSRC="$(ls -1t libraries/lib_cwmscripture/build/dist/lib_cwmscripture-*.zip 2>/dev/null | head -n1)"

if [ -z "$LIBSRC" ] || [ ! -f "$LIBSRC" ]; then
    echo "ERROR: no lib_cwmscripture zip in the submodule dist — phases 14/15 cannot run." >&2
    exit 1
fi

cp "$LIBSRC" "$LIBZIP"

# The baseline no longer supplies the hazard: lib_cwmscripture has shipped a
# disarmed uninstall SQL since 1.1.5, so these two phases plant the pre-1.1.5
# file themselves and then assert it really is armed before relying on it.
# ⚠️ Phases 15 and 16 suspend plg_system_cwmscripture, and phase 16b covers it.
#
# That plugin rewrites the library's uninstall SQL to an inert file before an
# install runs, and since CWMScriptureLinks 1.2.11 it subscribes
# onExtensionBeforeUpdate as well as onExtensionBeforeInstall -- so it now fires
# on the library-update path these phases use.
#
# It disarmed the planted SQL before Joomla could parse it, so the negative
# control stopped being able to fail: the data survived, and "an un-disarmed
# update destroys data" was no longer true on this fixture. A negative control
# that cannot fail makes the positive phase next to it vacuous as well -- phase
# 16 would have passed whether or not the explicit disarm did anything.
#
# So both phases isolate the hazard from that plugin, and 16b asserts the
# plugin's own protection on purpose, which nothing covered before.
echo "-- [15/17] NEGATIVE CONTROL: library-only update with no disarm must destroy data"
"$BIN/cwm-install-zip" --zip "$BASEZIP" >/dev/null
php build/verify-scripture-uninstall.php suspend-system-disarm
php build/verify-scripture-uninstall.php arm
php build/verify-scripture-uninstall.php assert-sql-armed
php build/verify-scripture-uninstall.php seed-translation
# The update under test. Verified to exit 0 on a working site, so a failure here
# is real and must stop the phase: phase 16's assertion is "the data survived",
# which an install that never ran satisfies for free.
if ! php build/joomla-cli.php "$SITE" extension:install -n --path="$(pwd)/${LIBZIP}" >/dev/null 2>&1; then
    echo "ERROR: the library-only update failed, so this phase proves nothing." >&2
    exit 1
fi

php build/verify-scripture-uninstall.php assert-translation-destroyed

echo "-- [16/17] library-only update AFTER the disarm must preserve data"
"$BIN/cwm-install-zip" --zip "$BASEZIP" >/dev/null
php build/verify-scripture-uninstall.php suspend-system-disarm
php build/verify-scripture-uninstall.php arm
php build/verify-scripture-uninstall.php assert-sql-armed
php build/verify-scripture-uninstall.php seed-translation
php build/verify-scripture-uninstall.php disarm
php build/verify-scripture-uninstall.php assert-sql-disarmed
if ! php build/joomla-cli.php "$SITE" extension:install -n --path="$(pwd)/${LIBZIP}" >/dev/null 2>&1; then
    echo "ERROR: the library-only update failed, so 'the data survived' is vacuous." >&2
    exit 1
fi

php build/verify-scripture-uninstall.php assert-translation-survived

# The protection real sites actually rely on, asserted rather than assumed.
# Nothing disarms the SQL here by hand: the plugin is enabled and has to do it
# itself, on the update path, before Joomla parses the file. This is what made
# phases 15 and 16 stop discriminating, so it is worth an assertion of its own
# rather than being the silent reason two other phases passed.
echo "-- [16b/17] with plg_system_cwmscripture ENABLED, its disarm must protect the data"
"$BIN/cwm-install-zip" --zip "$BASEZIP" >/dev/null
php build/verify-scripture-uninstall.php resume-system-disarm
php build/verify-scripture-uninstall.php arm
php build/verify-scripture-uninstall.php assert-sql-armed
php build/verify-scripture-uninstall.php seed-translation
if ! php build/joomla-cli.php "$SITE" extension:install -n --path="$(pwd)/${LIBZIP}" >/dev/null 2>&1; then
    echo "ERROR: the library-only update failed, so 'the data survived' is vacuous." >&2
    exit 1
fi
# Deliberately NOT assert-sql-disarmed here. After the update the file on disk
# is 1.1.18's own shipped uninstall SQL, which is inert whatever the plugin did,
# so that assertion would pass without the plugin having done anything. The data
# surviving a *planted armed* file is the only thing that discriminates.
php build/verify-scripture-uninstall.php assert-translation-survived

# Leave the plugin enabled whatever the phases above did: test:e2e runs against
# this install straight after, and a suspended system plugin would fail it for a
# reason that has nothing to do with the change under test.
php build/verify-scripture-uninstall.php resume-system-disarm

# Phases 14 and 15 use the released baseline as their fixture, so the site is
# left on ${BASEVER} with a newer library over it. Nothing here needs the site
# afterwards, but composer test:release runs test:e2e next against this same
# install — and it would then exercise ${BASEVER}, quietly reporting a missing
# ${NEWVER} feature as a product failure. Leave the site on what was tested.
#
# Reset first rather than installing ${NEWVER} straight over ${BASEVER}. The
# uninstall phases retain the Proclaim data tables by design, so phase 12's
# removal leaves ${NEWVER}-shaped tables behind, and the baseline reinstalls in
# 14/15 then rewrite #__schemas back to ${BASEVER} over them. An update from
# there re-runs migrations whose work is already present, and
# 10.5.6-20260807.sql's unguarded `ALTER TABLE ... DROP INDEX idx_study_topic`
# fails with MySQL 1091. A clean install is also what the API acceptance spec
# ("REST API acceptance (package install)") is written against.
echo "-- [17/17] reset and clean-install ${NEWVER} for anything that runs after this"
"$BIN/cwm-reset-testsite"
"$BIN/cwm-install-zip" --zip "$NEWZIP" >/dev/null
"$BIN/cwm-verify" --target test
php build/verify-migrations.php "$NEWVER"
php build/verify-schema-check.php

if [ -n "$RETIRED" ]; then
    echo
    echo "-- retired coverage (by decision, every run):"
    printf '%s' "$RETIRED"
fi

if [ -n "$SKIPPED" ]; then
    echo
    echo "!! COVERAGE NOT EXERCISED THIS RUN — this varies with the test site's state:"
    printf '%s' "$SKIPPED"
    echo
    echo "UPGRADE TEST PASSED ${BASEVER} -> ${NEWVER} — WITH THE SKIPS ABOVE."
    echo "   A skipped phase asserted nothing. Do not read this as coverage of it."
else
    echo
    echo "UPGRADE TEST PASSED ${BASEVER} -> ${NEWVER} (every conditional phase ran)."
fi
