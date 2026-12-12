#!/bin/sh
set -eu

ROOT_DIR=$(CDPATH= cd -- "$(dirname -- "$0")/.." && pwd)
UI_BUILD_DIR="$ROOT_DIR/build"
RELEASE_ROOT="$ROOT_DIR/release"
RELEASE_DIR="$RELEASE_ROOT/peakurl"
VERSION=$(tr -d '\n' < "$ROOT_DIR/.version" 2>/dev/null || node -e "console.log(JSON.parse(require('fs').readFileSync('package.json', 'utf8')).version)" 2>/dev/null || printf "0.0.0")
ARCHIVE_PATH="$RELEASE_ROOT/peakurl-$VERSION.zip"
METADATA_PATH="$RELEASE_ROOT/release-metadata.json"
RESTORE_COMPOSER_DEPS=0

require_command() {
    if ! command -v "$1" >/dev/null 2>&1; then
        printf 'Missing required command: %s\n' "$1" >&2
        exit 1
    fi
}

require_file() {
	file_path=$1

	if [ ! -f "$file_path" ]; then
		printf 'Missing required file: %s\n' "$file_path" >&2
		exit 1
	fi
}

require_command npm
require_command composer
require_command zip
require_command zipinfo
require_command php
require_command rsync

copy_release_tree() {
	source_dir=$1
	destination_dir=$2
	shift 2

	mkdir -p "$destination_dir"
	rsync -a "$@" "$source_dir"/ "$destination_dir"/
}

copy_release_language_packs() {
	source_dir=$1
	destination_dir=$2

	if [ ! -d "$source_dir" ]; then
		return
	fi

	copy_release_tree \
		"$source_dir" \
		"$destination_dir" \
		--prune-empty-dirs \
		--include='*/' \
		--include='*.json' \
		--include='*.mo' \
		--include='*.pot' \
		--exclude='*'
}

remove_release_placeholder_files() {
	release_dir=$1

	find "$release_dir" -name '.DS_Store' -type f -delete
	find "$release_dir" -name '.gitkeep' -type f -delete
	find "$release_dir" -name '.git*' -delete
	find "$release_dir" -name '.env*' -delete
}

verify_release_package() {
	printf 'Verifying staged release package contents...\n'

	for req in \
		index.php \
		load.php \
		app.html \
		readme.html \
		.htaccess \
		config-sample.php \
		install.php \
		setup-config.php \
		database-error.php \
		.version \
		LICENSE \
		CREDITS.txt \
		assets/THIRD-PARTY-LICENSES.md \
		assets/LICENSE-Tailwind-CSS.txt \
		assets/LICENSE-Tannin-Sprintf.txt \
		assets/LICENSE-JavaScript-MD5.txt \
		assets/LICENSE-GPL-3.0.txt \
		api/index.php \
		assets/peakurl.svg \
		assets/peakurl-wordmark.svg \
		assets/LICENSE-PlusJakartaSans.txt \
		assets/LICENSE-Lucide.txt \
		assets/LICENSE-Devicons.txt \
		assets/LICENSE-Browser-Logos.txt \
		assets/LICENSE-Font-Awesome.txt \
		assets/default-favicon.svg \
		assets/default-favicon-light.svg \
		assets/default-favicon-dark.svg \
		assets/default-favicon.png \
		assets/default-app-icon.png \
		assets/default-site.webmanifest \
		content/index.php \
		services/default-landing-page.html \
		database/schema.sql \
		core \
		features \
		features/links/publicCaptcha.js \
		http \
		services \
		services/brand-tokens.css \
		services/illustration.php \
		services/status-artwork.js \
		services/status-illustrations/manifest.json \
		services/install/page.php \
		services/install/installer.css \
		services/install/installer.js \
		services/install/languagePicker.js \
		services/install/templates/page.php \
		services/install/templates/setup.php \
		services/install/templates/administrator.php \
		utils \
		vendor/matomo/device-detector/LICENSE \
		vendor/phpmailer/phpmailer/LICENSE \
		vendor/autoload.php; do
		if [ ! -e "$RELEASE_DIR/$req" ]; then
			printf 'Verification failure: missing required entry: %s\n' "$req" >&2
			exit 1
		fi
	done

	# Both PHP recovery pages and the client resolve artwork from this manifest.
	php -r '
		$directory = $argv[1];
		$illustrations = json_decode(file_get_contents($directory . "/manifest.json"), true, 512, JSON_THROW_ON_ERROR);
		foreach ($illustrations as $filename) {
			if (!is_readable($directory . "/" . $filename)) {
				fwrite(STDERR, "Missing status illustration: " . $filename . "\n");
				exit(1);
			}
		}
	' "$RELEASE_DIR/services/status-illustrations"

	for forbidden in \
		server \
		site \
		client \
		ui \
		index.html \
		tests \
		phpunit.xml \
		.phpunit.cache \
		composer.json \
		composer.lock; do
		if [ -e "$RELEASE_DIR/$forbidden" ]; then
			printf 'Verification failure: forbidden entry present in release tree: %s\n' "$forbidden" >&2
			exit 1
		fi
	done

	if find "$RELEASE_DIR" -name '.env*' -o -name '.git*' | grep -q .; then
		printf 'Verification failure: development dotfiles present in release tree\n' >&2
		exit 1
	fi
}

verify_release_archive() {
	printf 'Verifying release archive entries...\n'
	ARCHIVE_ENTRIES=$(zipinfo -1 "$ARCHIVE_PATH")

	if printf '%s\n' "$ARCHIVE_ENTRIES" | grep -E '^(server/|site/|client/|ui/)'; then
		printf 'Verification failure: archive contains forbidden server/, site/, client/, or ui/ entries\n' >&2
		exit 1
	fi

	if printf '%s\n' "$ARCHIVE_ENTRIES" | grep -E '^(tests/|phpunit\.xml|\.phpunit|\.env|composer\.)'; then
		printf 'Verification failure: archive contains forbidden test or development entries\n' >&2
		exit 1
	fi

	if printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'README.html'; then
		printf 'Verification failure: archive contains uppercase README.html instead of lowercase readme.html\n' >&2
		exit 1
	fi

	if printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'index.html'; then
		printf 'Verification failure: archive contains index.html instead of app.html\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'readme.html'; then
		printf 'Verification failure: archive missing lowercase readme.html\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'app.html'; then
		printf 'Verification failure: archive missing app.html\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'api/index.php'; then
		printf 'Verification failure: archive missing api/index.php\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'load.php'; then
		printf 'Verification failure: archive missing load.php\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'assets/default-favicon.png'; then
		printf 'Verification failure: archive missing assets/default-favicon.png\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'assets/default-app-icon.png'; then
		printf 'Verification failure: archive missing assets/default-app-icon.png\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'assets/default-favicon.svg'; then
		printf 'Verification failure: archive missing assets/default-favicon.svg\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'assets/peakurl-wordmark.svg'; then
		printf 'Verification failure: archive missing assets/peakurl-wordmark.svg\n' >&2
		exit 1
	fi

	if ! printf '%s\n' "$ARCHIVE_ENTRIES" | grep -qx 'content/uploads/geoip/.htaccess'; then
		printf 'Verification failure: archive missing content/uploads/geoip/.htaccess\n' >&2
		exit 1
	fi

	if printf '%s\n' "$ARCHIVE_ENTRIES" | grep -Eq '\.(mmdb(\..*)?|tar\.gz|gz)$'; then
		printf 'Verification failure: archive contains bundled database or archive file\n' >&2
		exit 1
	fi

	printf 'Release archive verification passed.\n'
}

restore_composer_dependencies() {
	if [ "$RESTORE_COMPOSER_DEPS" -ne 1 ]; then
		return
	fi

	printf 'Restoring local Composer dev dependencies...\n'
	(
		cd "$ROOT_DIR/server"
		composer install --no-interaction
	)
}

trap restore_composer_dependencies EXIT HUP INT TERM

cd "$ROOT_DIR"

require_file "$ROOT_DIR/client/assets/logo/peakurl.svg"
require_file "$ROOT_DIR/client/assets/logo/peakurl-wordmark.svg"
require_file "$ROOT_DIR/client/assets/logo/LICENSE-PlusJakartaSans.txt"
require_file "$ROOT_DIR/client/assets/logo/LICENSE-Lucide.txt"
require_file "$ROOT_DIR/client/assets/mcp/LICENSE-Devicons.txt"
require_file "$ROOT_DIR/server/public/default-favicon.svg"
require_file "$ROOT_DIR/server/public/default-favicon-light.svg"
require_file "$ROOT_DIR/server/public/default-favicon-dark.svg"
require_file "$ROOT_DIR/server/public/default-favicon.png"
require_file "$ROOT_DIR/server/public/default-app-icon.png"
require_file "$ROOT_DIR/server/public/default-site.webmanifest"
require_file "$ROOT_DIR/server/services/brand-tokens.css"
require_file "$ROOT_DIR/server/features/links/publicCaptcha.js"
require_file "$ROOT_DIR/server/services/status-illustrations/manifest.json"

printf 'Building React dashboard UI...\n'
npm run build

printf 'Refreshing Composer autoload and production dependencies...\n'
RESTORE_COMPOSER_DEPS=1
(
    cd server
    composer install --no-dev --optimize-autoloader --no-interaction
)

printf 'Compiling translation catalogs...\n'
npm run i18n:compile

printf 'Assembling release package...\n'
mkdir -p "$RELEASE_DIR" "$RELEASE_ROOT"
find "$RELEASE_ROOT" -maxdepth 1 \( -name 'peakurl-*.zip' -o -name 'peakurl-*.zip.sha256' \) -exec rm -f {} +
find "$RELEASE_DIR" -mindepth 1 -maxdepth 1 -exec rm -rf {} +

# 1. Production Root Entrypoints and Metadata
cp "$ROOT_DIR/index.php" "$RELEASE_DIR/index.php"
cp "$ROOT_DIR/load.php" "$RELEASE_DIR/load.php"
cp "$ROOT_DIR/.htaccess" "$RELEASE_DIR/.htaccess"
cp "$ROOT_DIR/config-sample.php" "$RELEASE_DIR/config-sample.php"
cp "$ROOT_DIR/install.php" "$RELEASE_DIR/install.php"
cp "$ROOT_DIR/setup-config.php" "$RELEASE_DIR/setup-config.php"
cp "$ROOT_DIR/database-error.php" "$RELEASE_DIR/database-error.php"
# The source readme links to the same local assets before and after packaging.
sed -e 's#client/assets/logo/#assets/#g' \
	-e 's#server/services/brand-tokens.css#services/brand-tokens.css#g' \
	"$ROOT_DIR/readme.html" > "$RELEASE_DIR/readme.html"
cp "$ROOT_DIR/.version" "$RELEASE_DIR/.version"
cp "$ROOT_DIR/LICENSE" "$RELEASE_DIR/LICENSE"
cp "$ROOT_DIR/CREDITS.txt" "$RELEASE_DIR/CREDITS.txt"

# 2. Client SPA Assets
cp "$UI_BUILD_DIR/index.html" "$RELEASE_DIR/app.html"
copy_release_tree "$UI_BUILD_DIR/assets" "$RELEASE_DIR/assets" \
	--exclude='.DS_Store'
cp "$ROOT_DIR/client/assets/logo/peakurl.svg" "$RELEASE_DIR/assets/peakurl.svg"
cp "$ROOT_DIR/client/assets/logo/peakurl-wordmark.svg" "$RELEASE_DIR/assets/peakurl-wordmark.svg"
cp "$ROOT_DIR/client/assets/logo/LICENSE-PlusJakartaSans.txt" "$RELEASE_DIR/assets/LICENSE-PlusJakartaSans.txt"
cp "$ROOT_DIR/client/assets/logo/LICENSE-Lucide.txt" "$RELEASE_DIR/assets/LICENSE-Lucide.txt"
cp "$ROOT_DIR/client/assets/mcp/LICENSE-Devicons.txt" "$RELEASE_DIR/assets/LICENSE-Devicons.txt"
cp "$ROOT_DIR/client/assets/platforms/LICENSE-Browser-Logos.txt" "$RELEASE_DIR/assets/LICENSE-Browser-Logos.txt"
cp "$ROOT_DIR/client/assets/platforms/LICENSE-Font-Awesome.txt" "$RELEASE_DIR/assets/LICENSE-Font-Awesome.txt"
cp "$ROOT_DIR/node_modules/tailwindcss/LICENSE" "$RELEASE_DIR/assets/LICENSE-Tailwind-CSS.txt"
copy_release_tree "$ROOT_DIR/client/assets/licenses" "$RELEASE_DIR/assets"
cp "$ROOT_DIR/server/LICENSE-GPL-3.0.txt" "$RELEASE_DIR/assets/LICENSE-GPL-3.0.txt"
cp "$ROOT_DIR/server/public/default-favicon.svg" "$RELEASE_DIR/assets/default-favicon.svg"
cp "$ROOT_DIR/server/public/default-favicon-light.svg" "$RELEASE_DIR/assets/default-favicon-light.svg"
cp "$ROOT_DIR/server/public/default-favicon-dark.svg" "$RELEASE_DIR/assets/default-favicon-dark.svg"
cp "$ROOT_DIR/server/public/default-favicon.png" "$RELEASE_DIR/assets/default-favicon.png"
cp "$ROOT_DIR/server/public/default-app-icon.png" "$RELEASE_DIR/assets/default-app-icon.png"
cp "$ROOT_DIR/server/public/default-site.webmanifest" "$RELEASE_DIR/assets/default-site.webmanifest"

# 3. Server Runtime Allowlist (Flattened into release root, excluding dev tests & caches)
for server_dir in api bin core database features http services templates utils vendor; do
	if [ -d "$ROOT_DIR/server/$server_dir" ]; then
		copy_release_tree "$ROOT_DIR/server/$server_dir" "$RELEASE_DIR/$server_dir" \
			--exclude='.DS_Store' \
			--exclude='.git*' \
			--exclude='.gitkeep' \
			--exclude='.composer-state.hash' \
			--exclude='phpunit.xml*' \
			--exclude='tests' \
			--exclude='Tests' \
			--exclude='*.cache'
	fi
done

# Standalone PHP pages inline these dependency-free production bundles.
for public_asset in features/links/publicCaptcha.js services/install/installer.js services/install/languagePicker.js; do
	require_file "$UI_BUILD_DIR/server/$public_asset"
	cp "$UI_BUILD_DIR/server/$public_asset" "$RELEASE_DIR/$public_asset"
done

# Copy API router entrypoint to api/index.php
cp "$ROOT_DIR/server/public/index.php" "$RELEASE_DIR/api/index.php"

# 4. Persistent Content Baseline (Safe templates & protection files)
mkdir -p "$RELEASE_DIR/content/cache" "$RELEASE_DIR/content/plugins" "$RELEASE_DIR/content/uploads/geoip"
cp "$ROOT_DIR/content/index.php" "$RELEASE_DIR/content/index.php"
cp "$ROOT_DIR/content/cache/index.php" "$RELEASE_DIR/content/cache/index.php"
cp "$ROOT_DIR/content/cache/.htaccess" "$RELEASE_DIR/content/cache/.htaccess"
cp "$ROOT_DIR/content/plugins/index.php" "$RELEASE_DIR/content/plugins/index.php"
cp "$ROOT_DIR/content/uploads/index.php" "$RELEASE_DIR/content/uploads/index.php"
cp "$ROOT_DIR/content/uploads/geoip/index.php" "$RELEASE_DIR/content/uploads/geoip/index.php"
cp "$ROOT_DIR/content/uploads/geoip/.htaccess" "$RELEASE_DIR/content/uploads/geoip/.htaccess"
copy_release_language_packs "$ROOT_DIR/content/languages" "$RELEASE_DIR/content/languages"
# Older updaters copy packaged content entries over user files.
cp "$ROOT_DIR/content/landing-page.html" "$RELEASE_DIR/services/default-landing-page.html"

remove_release_placeholder_files "$RELEASE_DIR"
verify_release_package

printf 'Creating zip archive...\n'
rm -f "$ARCHIVE_PATH"
(
    cd "$RELEASE_DIR"
    zip -qr "$ARCHIVE_PATH" .
)

verify_release_archive

printf 'Writing release metadata...\n'
CHECKSUM=$(php -r '$hash = hash_file("sha256", $argv[1]); if (false === $hash) { fwrite(STDERR, "Unable to hash release archive.\n"); exit(1); } echo $hash;' "$ARCHIVE_PATH")
cat > "$METADATA_PATH" <<EOF
{
  "product": "peakurl",
  "version": "$VERSION",
  "generatedAt": "$(date -u +"%Y-%m-%dT%H:%M:%SZ")",
  "archiveName": "$(basename "$ARCHIVE_PATH")",
  "archiveChecksumSha256": "$CHECKSUM",
  "manifestUrl": "https://api.peakurl.org/v1/update",
  "downloadUrl": "https://releases.peakurl.org/latest.zip",
  "packageUrl": "https://releases.peakurl.org/package/peakurl-$VERSION.zip"
}
EOF

restore_composer_dependencies
trap - EXIT HUP INT TERM

printf 'Release package ready:\n%s\n' "$ARCHIVE_PATH"
printf 'Release metadata:\n%s\n' "$METADATA_PATH"
