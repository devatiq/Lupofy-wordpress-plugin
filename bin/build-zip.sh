#!/usr/bin/env bash
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIST="$ROOT/dist"
STAGE="$DIST/lupofy"
ZIP="$ROOT/lupofy.zip"

cd "$ROOT"
npm run build

rm -rf "$DIST" "$ZIP"
mkdir -p "$STAGE"

rsync -a \
	--exclude-from="$ROOT/.distignore" \
	--exclude="dist" \
	--exclude="bin" \
	--exclude="package-lock.json" \
	"$ROOT/" "$STAGE/"

# Keep the zip limited to the plugin package.
find "$STAGE" -name ".DS_Store" -delete

(
	cd "$DIST"
	zip -rq "$ZIP" lupofy
)

rm -rf "$DIST"
echo "Created $ZIP"
