#!/usr/bin/env bash
# Test of bin/wporg-deploy.sh (A9) without network: a fake svn keeps the versioned files in .svn/manifest.
# Usage: tests/wporg-deploy-test.sh <release zip> <version>
set -euo pipefail
zip="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
version="$2"
root="$(cd "$(dirname "$0")/.." && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
mkdir -p "$work/bin" "$work/wc/.svn" "$work/wc/trunk" "$work/wc/tags"
cat > "$work/bin/svn" <<'SVN'
#!/usr/bin/env bash
m=.svn/manifest; echo "svn $*" >> .svn/log
case "$1" in
status)
  comm -13 <(sort "$m") <(find trunk assets tags -type f 2>/dev/null | sort) | sed 's/^/?       /'
  comm -23 <(sort "$m") <(find trunk assets tags -type f 2>/dev/null | sort) | sed 's/^/!       /' ;;
add) shift; for a in "$@"; do case "$a" in --*) ;; *) find "$a" -type f >> "$m" ;; esac; done ;;
delete) shift; for a in "$@"; do case "$a" in --*) ;; *) grep -vxF "$a" "$m" > "$m.t" || true; mv "$m.t" "$m" ;; esac; done ;;
copy) mkdir -p "$(dirname "$4")"; cp -r "$3" "$4"; find "$4" -type f >> "$m" ;;
commit) echo "committed $*" >> .svn/committed ;;
esac
SVN
chmod +x "$work/bin/svn"
echo gone > "$work/wc/trunk/removed-file.txt"
echo trunk/removed-file.txt > "$work/wc/.svn/manifest"
: > "$work/wc/.svn/log"
fail() { echo "FAIL: $1"; exit 1; }
export SVN="$work/bin/svn"

"$root/bin/wporg-deploy.sh" "$zip" "$version" "$work/wc" > "$work/out.txt"
grep -q "Dry run" "$work/out.txt" || fail "a run without --commit is a dry run"
[ ! -e "$work/wc/.svn/committed" ] || fail "the dry run committed"
[ -f "$work/wc/trunk/voucher-captain.php" ] && [ -f "$work/wc/tags/$version/voucher-captain.php" ] || fail "trunk and tags/$version hold the ZIP"
grep -q "svn delete --quiet trunk/removed-file.txt" "$work/wc/.svn/log" || fail "a file gone from the ZIP is deleted in trunk"
grep -q "svn add --parents --quiet trunk/voucher-captain.php" "$work/wc/.svn/log" || fail "new files are added"
[ "$(cd "$work/wc/trunk" && find . -type f | sort | sha256sum)" = "$(cd "$work" && rm -rf z && mkdir z && unzip -q "$zip" -d z && cd z/voucher-captain && find . -type f | sort | sha256sum)" ] || fail "trunk is exactly the ZIP"
if "$root/bin/wporg-deploy.sh" "$zip" "$version" "$work/wc" > /dev/null 2>&1; then fail "an existing tag is never overwritten"; fi
if "$root/bin/wporg-deploy.sh" "$zip" 99.0.0 "$work/wc" > /dev/null 2>&1; then fail "a ZIP of another version is refused"; fi

rm -rf "$work/wc/tags/$version" "$work/wc/.svn/committed"
SVN_USERNAME=u SVN_PASSWORD=p "$root/bin/wporg-deploy.sh" "$zip" "$version" "$work/wc" --commit > /dev/null
grep -q -- "--no-auth-cache" "$work/wc/.svn/committed" || fail "--commit commits without caching the credentials"
echo "wporg-deploy: all checks passed"
