#!/bin/bash
# Build both release zips for the current version into builds/:
#   action-center-X_Y_Z.zip and action-center.zip  (GitHub / ECC build, with the updater)
#   fernwood-action-center.zip                      (WordPress.org build)
#
# The WordPress.org build differs from the GitHub build in five ways, matching the
# 1.5.2 zip that passed review: main file renamed to fernwood-action-center.php, the
# GitHub updater block and lib/ removed, "Part of the Fernwood suite" added to the
# Description, the Text Domain and the i18n calls switched to fernwood-action-center,
# and readme.txt replaced with wporg/fernwood-readme.txt.
#
# Run from anywhere: bash ~/wp-plugins/action-center/wporg/build.sh
set -euo pipefail

SRC="$(cd "$(dirname "$0")/.." && pwd)"
VERSION=$(grep -E '^\s*\*\s*Version:' "$SRC/action-center.php" | sed -E 's/.*Version:[[:space:]]*([^[:space:]]+).*/\1/')
CONST=$(grep -E "define\( 'CTA_MANAGER_VERSION'" "$SRC/action-center.php" | sed -E "s/.*'([0-9.]+)'.*/\1/")
if [ "$VERSION" != "$CONST" ]; then
	echo "Version header ($VERSION) and CTA_MANAGER_VERSION ($CONST) differ" >&2
	exit 1
fi
VFILE=$(echo "$VERSION" | tr '.' '_')
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

# Copy the shippable files only.
copy_plugin() {
	local dest="$1"
	mkdir -p "$dest"
	rsync -a \
		--exclude '.git' --exclude '.gitignore' --exclude '.DS_Store' \
		--exclude 'CLAUDE.local.md' --exclude 'builds' --exclude 'wporg' \
		--exclude 'mockups' --exclude 'node_modules' \
		"$SRC/" "$dest/"
}

# GitHub / ECC build.
copy_plugin "$WORK/action-center"
( cd "$WORK" && zip -qr "action-center-$VFILE.zip" action-center -x '*.DS_Store' )
cp "$WORK/action-center-$VFILE.zip" "$SRC/builds/action-center-$VFILE.zip"
cp "$WORK/action-center-$VFILE.zip" "$SRC/builds/action-center.zip"

# WordPress.org build.
FW="$WORK/fernwood-action-center"
copy_plugin "$FW"
rm -rf "$FW/lib"
mv "$FW/action-center.php" "$FW/fernwood-action-center.php"
cp "$SRC/wporg/fernwood-readme.txt" "$FW/readme.txt"
/usr/bin/python3 - "$FW" <<'PY'
import pathlib, re, sys
root = pathlib.Path(sys.argv[1])
main = root / 'fernwood-action-center.php'
s = main.read_text()
start = s.index('/**\n * Auto-updates from GitHub releases.')
end = s.index("enableReleaseAssets( '/^action-center\\.zip$/i' );\n}\n\n") + len("enableReleaseAssets( '/^action-center\\.zip$/i' );\n}\n\n")
s = s[:start] + s[end:]
s = s.replace('AI-assisted CTA creation through the WordPress MCP connector.\n',
              'AI-assisted CTA creation through the WordPress MCP connector. Part of the Fernwood suite of free tools for small nonprofits.\n', 1)
s = s.replace(' * Text Domain: action-center', ' * Text Domain: fernwood-action-center', 1)
main.write_text(s)
count = 0
for php in root.rglob('*.php'):
    t = php.read_text()
    n = re.subn(r"(\b(?:__|_e|_n|_x|esc_html__|esc_attr__|esc_html_e|esc_attr_e)\((?:[^()]|\([^()]*\))*?)'action-center'(\s*\))", r"\1'fernwood-action-center'\2", t)
    if n[1]:
        php.write_text(n[0])
        count += n[1]
leftover = [str(p) for p in root.rglob('*.php') if 'plugin-update-checker' in p.read_text() or 'PucFactory' in p.read_text()]
if leftover:
    sys.exit('updater references remain: ' + ', '.join(leftover))
print('fernwood: text domain swapped in', count, 'i18n call(s)')
PY
( cd "$WORK" && zip -qr fernwood-action-center.zip fernwood-action-center -x '*.DS_Store' )
cp "$WORK/fernwood-action-center.zip" "$SRC/builds/fernwood-action-center.zip"

for f in "$FW"/*.php "$FW"/includes/*.php; do php -l "$f" >/dev/null || { echo "php -l failed: $f" >&2; exit 1; }; done
echo "Built $VERSION:"
ls -l "$SRC/builds/action-center-$VFILE.zip" "$SRC/builds/action-center.zip" "$SRC/builds/fernwood-action-center.zip"
