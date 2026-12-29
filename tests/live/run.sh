#!/usr/bin/env bash
# Tests a package on a real Joomla served by mod_maxcache. See README.md.
set -euo pipefail

LIVE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$LIVE/../.." && pwd)"
REPO=velisnolis/MAxCache-for-Joomla
action=run
only=
package=

while [[ $# -gt 0 ]]; do
  case "$1" in
    --restore) action=restore ;;
    --only) only="$2"; shift ;;
    --*) echo "Usage: run.sh [--only group,group] [package.zip] | run.sh --restore" >&2; exit 2 ;;
    *) package="$1" ;;
  esac
  shift
done

[[ -f "$LIVE/config.sh" ]] || { echo "Copy config.example.sh to config.sh and fill it in." >&2; exit 2; }
# shellcheck source=config.example.sh
source "$LIVE/config.sh"

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT
cp "$LIVE"/*.php "$stage/"

if [[ "$action" == run ]]; then
  version="$(grep -m1 -oE '<version>[^<]+' "$ROOT/pkg_maxcache/pkg_maxcache.xml" | sed 's/<version>//')"

  if [[ -z "$package" ]]; then
    package="$ROOT/.docker-build/pkg_maxcache-$version.zip"
    [[ -f "$package" ]] || { echo "Build the package first: docker/build-package.sh" >&2; exit 2; }
    python3 - "$package" "$ROOT/pkg_maxcache" <<'PYTHON'
import io, pathlib, sys, zipfile
package, source = zipfile.ZipFile(sys.argv[1]), pathlib.Path(sys.argv[2])
files = {}
for name in package.namelist():
    if name.endswith(".zip"):
        inner = zipfile.ZipFile(io.BytesIO(package.read(name)))
        files |= {name[:-4] + "/" + each: inner.read(each) for each in inner.namelist() if not each.endswith("/")}
    elif not name.endswith("/"):
        files[name] = package.read(name)
code = {str(path.relative_to(source)): path.read_bytes() for path in source.rglob("*") if path.is_file() and path.suffix != ".zip"}
different = sorted(name for name in files.keys() | code.keys() if files.get(name) != code.get(name) and not pathlib.Path(name).name.startswith("."))
if different:
    sys.exit("The package does not have the current code, for example " + different[0] + ". Build it again.")
PYTHON
  fi

  cp "$package" "$stage/package.zip"
  sha="$(shasum -a 256 "$package" | cut -d' ' -f1)"
  echo "Package: $package"
  echo "SHA-256: $sha$(grep -q "$sha" "$ROOT/updates/pkg_maxcache.xml" && echo ' (the one in the update feed)')"

  # The release before this package, to test the update that sites are going to do.
  read -r previous url digest < <(curl -fsSL "https://api.github.com/repos/$REPO/releases?per_page=100" | python3 -c '
import io, json, re, sys, zipfile
key = lambda v: [int(n) for n in v.split(".")]
this = re.search(r"<version>([^<]+)", zipfile.ZipFile(sys.argv[1]).read("pkg_maxcache.xml").decode())[1]
older = [r for r in json.load(sys.stdin) if not r["draft"] and r["assets"] and key(r["tag_name"][1:]) < key(this)]
last = max(older, key=lambda r: key(r["tag_name"][1:]))
asset = last["assets"][0]
print(last["tag_name"][1:], asset["browser_download_url"], asset["digest"].removeprefix("sha256:"))' "$package")
  curl -fsSL -o "$stage/previous.zip" "$url"
  echo "$digest  $stage/previous.zip" | shasum -a 256 -c - >/dev/null
  echo "Previous release: $previous"
fi

# The site goes on and restores itself even if this side stops: here we only follow its log.
{
  cat <<'REMOTE'
set -eu
umask 077
live="$HOME/maxcache-live"
mkdir -p "$live"
if [ -e "$live/pid" ] && kill -0 "$(cat "$live/pid")" 2>/dev/null; then echo "The tests are already running." >&2; exit 3; fi
work="$(mktemp -d "$live/work.XXXXXX")"
REMOTE
  echo "base64 -d <<'PACKAGE' | tar xzf - -C \"\$work\""
  COPYFILE_DISABLE=1 tar --no-xattrs -czf - -C "$stage" . | base64
  echo PACKAGE
  printf 'export SITE_URL=%q SITE_IP=%q SITE_ROOT=%q SITE_PHP=%q SITE_PHP_LOG=%q ONLY=%q\n' \
    "$SITE_URL" "$SITE_IP" "$SITE_ROOT" "$SITE_PHP" "${SITE_PHP_LOG:-}" "$only"
  cat <<REMOTE
setsid "\$SITE_PHP" -d display_errors=stderr -d log_errors=0 "\$work/site.php" $action > "\$live/log" 2>&1 < /dev/null &
echo \$! > "\$live/pid"
tail -n +1 -f --pid="\$(cat "\$live/pid")" "\$live/log"
wait "\$(cat "\$live/pid")"
REMOTE
} | remote
