#!/usr/bin/env bash
# Deploys a released ZIP to the wordpress.org plugin SVN (A9, RELEASE.md → "wordpress.org").
#
# Usage: bin/wporg-deploy.sh <zip> <version> <svn-working-copy> [--commit]
#
# - <zip> is the release asset voucher-captain.zip (one top-level folder voucher-captain/), already checked
#   against its .sha256 by the caller. Exactly the shipped files go to SVN – nothing is rebuilt here.
# - <svn-working-copy> is a checkout of https://plugins.svn.wordpress.org/voucher-captain with trunk/, tags/ and
#   assets/ (sparse checkout is fine: trunk and assets are updated, tags/<version> must not exist yet).
# - trunk/ becomes the ZIP content (removed files are svn-deleted, new files svn-added), tags/<version> is an svn copy
#   of trunk, assets/ mirrors .wordpress-org/ of the repository when that folder exists (banners, icons, screenshots).
# - Without --commit nothing is sent: the script prints `svn status` (dry run). With --commit it commits with the
#   credentials in SVN_USERNAME / SVN_PASSWORD (never written to disk: --no-auth-cache).
#
# The svn binary can be replaced through $SVN (tests).
set -euo pipefail

SVN="${SVN:-svn}"
zip="${1:?zip}"
version="${2:?version}"
wc="${3:?svn working copy}"
commit="${4:-}"
slug="voucher-captain"
root="$(cd "$(dirname "$0")/.." && pwd)"

[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "::error::Version '${version}' is not X.Y.Z." >&2; exit 1; }
[ -f "$zip" ] || { echo "::error::${zip} not found." >&2; exit 1; }
[ -d "$wc/trunk" ] || { echo "::error::${wc} is not an SVN working copy with trunk/." >&2; exit 1; }
if [ -e "$wc/tags/$version" ]; then
	echo "::error::tags/${version} already exists on wordpress.org – a released version is never overwritten." >&2
	exit 1
fi

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
unzip -q "$zip" -d "$stage"
[ -f "$stage/$slug/$slug.php" ] || { echo "::error::The ZIP has no ${slug}/${slug}.php." >&2; exit 1; }

# The ZIP must be the version being deployed, and readme.txt must name it as the stable tag (wordpress.org serves the
# version of "Stable tag" from tags/).
header="$(sed -n 's/^[ *]*Version:[[:space:]]*\([0-9.]*\).*/\1/p' "$stage/$slug/$slug.php" | head -n1)"
stable="$(sed -n 's/^Stable tag:[[:space:]]*\([0-9.]*\).*/\1/p' "$stage/$slug/readme.txt" | head -n1)"
if [ "$header" != "$version" ] || [ "$stable" != "$version" ]; then
	echo "::error::Version mismatch: tag ${version}, plugin header ${header:-none}, readme Stable tag ${stable:-none}." >&2
	exit 1
fi

rsync -a --delete --exclude '.svn' "$stage/$slug/" "$wc/trunk/"
if [ -d "$root/.wordpress-org" ]; then
	mkdir -p "$wc/assets"
	rsync -a --delete --exclude '.svn' "$root/.wordpress-org/" "$wc/assets/"
fi

cd "$wc"
# New files are added, files gone from the ZIP are deleted (status "?" / "!").
"$SVN" status | awk '$1 == "?" { sub(/^\?[ ]+/, ""); print }' | while IFS= read -r path; do "$SVN" add --parents --quiet "$path"; done
"$SVN" status | awk '$1 == "!" { sub(/^![ ]+/, ""); print }' | while IFS= read -r path; do "$SVN" delete --quiet "$path"; done
"$SVN" copy --quiet trunk "tags/$version"
"$SVN" status

if [ "$commit" != "--commit" ]; then
	echo "Dry run: nothing was committed to wordpress.org (pass --commit to publish ${version})."
	exit 0
fi
: "${SVN_USERNAME:?SVN_USERNAME is not set}"
: "${SVN_PASSWORD:?SVN_PASSWORD is not set}"
"$SVN" commit --non-interactive --no-auth-cache --username "$SVN_USERNAME" --password "$SVN_PASSWORD" \
	-m "Release ${version} (GitHub release v${version})"
echo "Version ${version} committed to wordpress.org (trunk and tags/${version})."
