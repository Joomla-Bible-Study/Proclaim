#!/bin/bash
#
# Print what to enter in Proclaim's JED (Joomla Extensions Directory) listing
# for a release.
#
# Each release changes only the listing's Version field; the rest is printed
# for a fuller edit. The minimum versions and the update server are read from
# the code, so they can't drift from what ships.
#
# Usage: composer jed-prep [-- version]
#   version: e.g. "10.7.14" (optional, reads from proclaim.xml if omitted)
#
# @since 10.2.2

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
cd "$REPO_DIR"

LISTING_URL="https://extensions.joomla.org/extension/proclaim/"
EDIT_URL="https://extensions.joomla.org/add-an-extension/extension/living/religion/proclaim/edit/"
RELEASES_URL="https://github.com/Joomla-Bible-Study/Proclaim/releases"

# --- Resolve version ---
if [ -n "${1:-}" ]; then
    VERSION="$1"
else
    VERSION=$(sed -n 's/.*<version>\([^<]*\)<.*/\1/p' proclaim.xml 2>/dev/null | head -n 1)
    if [ -z "$VERSION" ]; then
        echo "Error: Could not determine version."
        exit 1
    fi
fi

TAG="v${VERSION}"

# --- Read the minimums and the update server from the code ---
MIN_JOOMLA=$(sed -n "s/.*\$minimumJoomla = '\([^']*\)'.*/\1/p" proclaim.script.php | head -n 1)
MIN_PHP=$(sed -n "s/.*\$minimumPhp = '\([^']*\)'.*/\1/p" proclaim.script.php | head -n 1)
# shellcheck disable=SC2016 # The single quotes keep PHP's variables away from the shell.
UPDATE_URL=$(php -r '$x = simplexml_load_file("build/pkg_proclaim.xml"); echo trim((string) ($x->updateservers->server[0] ?? ""));')

if [ -z "$MIN_JOOMLA" ] || [ -z "$MIN_PHP" ] || [ -z "$UPDATE_URL" ]; then
    echo "Error: Could not read the minimum Joomla or PHP version, or the update server."
    exit 1
fi

# The oldest Proclaim this release updates, where the installer declares one.
MIN_UPGRADE=$(sed -n "s/.*MINIMUM_UPGRADE_SOURCE = '\([^']*\)'.*/\1/p" proclaim.script.php | head -n 1)
UPGRADE_LINE=""

if [ -n "$MIN_UPGRADE" ]; then
    UPGRADE_LINE="- Updates a site running Proclaim ${MIN_UPGRADE} or later"
fi

# The first release of a new major changes more than the version: its
# requirements and features move, so the descriptions are replaced too.
if [[ "$VERSION" =~ ^[0-9]+\.0\.0$ ]]; then
    EACH_RELEASE="This is the first release of ${VERSION%%.*}.x. Change the Version field to ${VERSION},
and also replace the short and full descriptions with the ones below, and
check that the listing's Joomla and PHP compatibility match VERSION INFO."
else
    EACH_RELEASE="Change only the Version field, to: ${VERSION}"
fi

# --- Get release notes and date from GitHub ---
RELEASE_NOTES=$(gh release view "$TAG" --repo Joomla-Bible-Study/Proclaim --json body --jq '.body' 2>/dev/null || echo "No release notes found for ${TAG}")
RELEASE_DATE=$(gh release view "$TAG" --repo Joomla-Bible-Study/Proclaim --json publishedAt --jq '.publishedAt' 2>/dev/null | cut -d'T' -f1 || true)
RELEASE_DATE=${RELEASE_DATE:-$(date +%Y-%m-%d)}

# --- Output ---
cat << JEDEOF

================================================================================
  JED UPDATE — Proclaim ${VERSION}
================================================================================

--- EACH RELEASE ---

${EACH_RELEASE}

  Edit:    ${EDIT_URL}
  Listing: ${LISTING_URL}

The listing's download button points at ${RELEASES_URL},
so it needs no change. JED's form asks for the latest package to be attached;
to replace it, use build/dist/pkg_proclaim-${VERSION}.zip, the same bytes as
the GitHub release asset.

--- VERSION INFO ---

Version: ${VERSION}
Release Date: ${RELEASE_DATE}
Joomla Compatibility: ${MIN_JOOMLA}+ and 6.x
PHP Compatibility: ${MIN_PHP}+

--- DOWNLOAD URL (this release's package) ---

https://github.com/Joomla-Bible-Study/Proclaim/releases/download/${TAG}/pkg_proclaim-${VERSION}.zip

--- CHANGELOG (from the GitHub release) ---

${RELEASE_NOTES}

--- SHORT DESCRIPTION (200 chars max) ---

Proclaim is a Joomla component for managing and displaying Bible studies, sermons, media files, podcasts, teachers, series, and topics with customizable templates.

--- FULL DESCRIPTION ---

Proclaim (CWM Proclaim) is a comprehensive Joomla component for churches and ministries to manage and display Bible studies and sermons.

Features:
- Sermon/message management with multiple teachers, scriptures, and media files
- Teacher and series management with landing pages
- A setup wizard, with optional demo content to explore and remove again
- YouTube integration with live streams, playlist sync and quota management
- A credit line under the player for recordings used with permission
- Podcast RSS feed generation with Apple/Spotify/Google compatibility
- Podcasting 2.0 namespace support (chapters, transcripts)
- Interactive VTT-powered searchable transcripts
- Schema.org structured data (CreativeWork, Person, CreativeWorkSeries)
- Visual Layout Editor for template customization
- Multi-campus location-based access control
- CSV import/export for bulk content management
- Analytics dashboard with platform stats (YouTube views, etc.)
- AI Assist for message summaries, topics and chapters, with your own provider and key
- A REST API through Joomla's Web Services
- System Health checks for setup, servers, podcasts and backups
- Smart Search (Finder) integration
- Joomla 5.x and 6.x native support (no backward compatibility layer needed)

Requirements:
- Joomla ${MIN_JOOMLA}+ or Joomla 6.x
- PHP ${MIN_PHP}+
${UPGRADE_LINE}

Documentation: https://github.com/Joomla-Bible-Study/Proclaim/wiki
Support: https://github.com/Joomla-Bible-Study/Proclaim/issues
Downloads: https://www.christianwebministries.org/downloads/proclaim.html

--- UPDATE SERVER (from build/pkg_proclaim.xml) ---

${UPDATE_URL}

================================================================================
JEDEOF
