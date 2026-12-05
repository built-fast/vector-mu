#!/usr/bin/env bash
#
# Installs the release artifact into a real WordPress and checks that it loads.
#
#   tests/integration/wordpress.sh [vector-mu-X.Y.Z.tar.gz]
#
# Without an artifact it builds one from HEAD with bin/build-release. It
# installs a pinned WordPress with a pinned, checksum-verified WP-CLI, puts the
# artifact in wp-content/mu-plugins/ with mu-loader.php as vector-mu.php, and
# runs WordPress with no YMIR_* or AWS_* variables:
#
# - VECTOR_RUNTIME=dev: vector-mu boots as dev, the Ymir fork isn't loaded, the
#   homepage returns 200 with no PHP warnings or fatals, and an imported upload
#   has a local URL and is served from disk.
# - VECTOR_RUNTIME unset: vector-mu boots as lambda, the fork loads (inert
#   without YMIR_ENVIRONMENT). Without the preview gate's variables the gate
#   fails closed: the homepage is the 401 private page and the log names the
#   variables. With them and 127.0.0.1 in VECTOR_PUBLIC_HOSTS, the homepage
#   returns 200 with no warnings or fatals.
# - VECTOR_RUNTIME set to an unknown value: logged, and treated as dev.
# - Dev mail capture: with VECTOR_RUNTIME=dev and SMTP configured in
#   phpmailer_init, as a mailer plugin does, wp_mail() pipes the whole message
#   to a stand-in capture binary and returns true without connecting anywhere;
#   when the binary fails, wp_mail() fires wp_mail_failed and returns false. A
#   test mu-plugin points the module at the stand-in, since the real binary's
#   path is fixed.
# - Build endpoint: with VECTOR_RUNTIME unset, GET /__vector/build returns
#   vector-build.php's build ID (404 without a valid one) with no-store, even
#   with a plugin that redirects every request; HEAD has no body and POST is
#   405. With VECTOR_RUNTIME=dev the path is left to WordPress.
# - Preview gate: with 127.0.0.1 as the preview hostname and Vector Control
#   unreachable (a cold container), a page is the 401 private page with
#   noindex and no-store, a cookie can't get in, /__vector/build still answers
#   (with noindex), and the loopback secret gets through to WordPress. With a
#   public host and WP_HOME on it, the preview hostname redirects 301 there,
#   keeping path and query, and /__vector/build still answers.
# - Production mail: with VECTOR_RUNTIME unset, the send limits' variables set,
#   and no VECTOR_SES_CONFIGURATION_SET, the fork's wp_mail() refuses the send
#   before calling SES.
# - Send limits: with VECTOR_RUNTIME unset, wp_mail() is refused when a limit
#   variable is missing or a limit is 0 (with no table made), and otherwise
#   counted in the vector_mail_counts table against real MySQL: the hourly
#   limit refuses the third send, rows from an earlier hour still count toward
#   the daily limit, the first send of a day prunes old buckets, and the
#   upsert's affected rows and LAST_INSERT_ID() behave as the module expects.
#   VECTOR_MAIL_SENDER=wordpress leaves core's wp_mail() in place, still
#   limited; ses leaves the fork's. A later pre_wp_mail filter stands in for
#   the sender, so nothing is sent.
#
# Needs php (with mysqli), curl, a MySQL server, and what bin/build-release
# needs when no artifact is given. Settings (environment):
#
#   VECTOR_MU_TEST_DB_HOST      default 127.0.0.1
#   VECTOR_MU_TEST_DB_PORT      default 3306
#   VECTOR_MU_TEST_DB_USER      default root
#   VECTOR_MU_TEST_DB_PASSWORD  default root
#   VECTOR_MU_TEST_DB_NAME      default vector_mu_test (dropped and recreated)
#   VECTOR_MU_TEST_PORT         default 8089 (php -S)
#   VECTOR_MU_TEST_KEEP=1       keep the work directory
# shellcheck disable=SC2016 # single-quoted PHP code
set -euo pipefail

WP_VERSION="7.1.4"
WP_CLI_VERSION="2.12.0"
WP_CLI_SHA256="ce34ddd838f7351d6759068d09793f26755463b4a4610a5a5c0a97b68220d85c"

DB_HOST="${VECTOR_MU_TEST_DB_HOST:-127.0.0.1}"
DB_PORT="${VECTOR_MU_TEST_DB_PORT:-3306}"
DB_USER="${VECTOR_MU_TEST_DB_USER:-root}"
DB_PASSWORD="${VECTOR_MU_TEST_DB_PASSWORD:-root}"
DB_NAME="${VECTOR_MU_TEST_DB_NAME:-vector_mu_test}"
PORT="${VECTOR_MU_TEST_PORT:-8089}"
SITE_URL="http://127.0.0.1:${PORT}"

PROJECT_DIR="$(cd "$(dirname "$0")/../.." && pwd)"

WORK_DIR="$(cd "$(mktemp -d)" && pwd -P)"
WP_DIR="$WORK_DIR/wordpress"
WP_CLI="$WORK_DIR/wp-cli.phar"
SERVER_PID=""
# Extra variables for clean_env: the preview gate's, when set.
GATE_ENV=()
# Extra variables for clean_env: the send limits', when set.
MAIL_ENV=()
GATE_SECRETS=(
	"VECTOR_GATE_DOCUMENT_URL=https://control.invalid/api/v1/gate/previews/01JD3V7Q8M2X4Y6Z9ABCDEFGHK"
	"VECTOR_GATE_DOCUMENT_TOKEN=3Sbj1NMLfeNNH_HKBee_FbUUViRBsawucl6GW--K__w"
	"VECTOR_GATE_COOKIE_SECRET=AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8="
	"VECTOR_LOOPBACK_SECRET=0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef"
)

cleanup() {
	stop_server
	if [[ "${VECTOR_MU_TEST_KEEP:-}" == "1" ]]; then
		echo "Kept $WORK_DIR"
	else
		rm -rf "$WORK_DIR"
	fi
}
trap cleanup EXIT

FAILURES=0

pass() { echo "ok - $*"; }
fail() {
	echo "not ok - $*" >&2
	FAILURES=$((FAILURES + 1))
}
die() {
	echo "wordpress.sh: $*" >&2
	exit 1
}

sha256() {
	if command -v sha256sum >/dev/null 2>&1; then
		sha256sum "$1" | awk '{ print $1 }'
	else
		shasum -a 256 "$1" | awk '{ print $1 }'
	fi
}

# Sets CLEAN_ENV to a minimal environment: no YMIR_* or AWS_* variables,
# VECTOR_RUNTIME only when $RUNTIME is set, $GATE_ENV, and $MAIL_ENV.
set_clean_env() {
	CLEAN_ENV=("PATH=$PATH" "HOME=$WORK_DIR" "WP_CLI_DISABLE_AUTO_CHECK_UPDATE=1")
	if [[ -n "${RUNTIME+x}" ]]; then
		CLEAN_ENV+=("VECTOR_RUNTIME=$RUNTIME")
	fi
	CLEAN_ENV+=(${GATE_ENV[@]+"${GATE_ENV[@]}"})
	CLEAN_ENV+=(${MAIL_ENV[@]+"${MAIL_ENV[@]}"})
}

# Runs a command with the minimal environment.
clean_env() {
	set_clean_env
	env -i "${CLEAN_ENV[@]}" "$@"
}

# clean_env for a backgrounded command: a backgrounded function runs in a
# subshell, and exec replaces that subshell, so $! is the command's own PID
# and stop_server's kill reaches it.
exec_clean_env() {
	set_clean_env
	exec env -i "${CLEAN_ENV[@]}" "$@"
}

# PHP notices go to stderr so they can't mix into captured output, and WP-CLI's
# own deprecations on newer PHP are hidden.
wp() {
	clean_env php -d display_errors=stderr -d error_reporting='E_ALL & ~E_DEPRECATED' "$WP_CLI" --path="$WP_DIR" "$@"
}

start_server() {
	: >"$WORK_DIR/php-errors.log"
	# A server left over from an earlier section would answer in its place.
	if curl -s -o /dev/null "$SITE_URL/wp-includes/images/blank.gif"; then
		die "something already answers on $SITE_URL"
	fi
	exec_clean_env php \
		-d display_errors=0 \
		-d log_errors=1 \
		-d error_log="$WORK_DIR/php-errors.log" \
		-S "127.0.0.1:${PORT}" -t "$WP_DIR" >"$WORK_DIR/server.log" 2>&1 &
	SERVER_PID=$!

	local _
	for _ in $(seq 1 50); do
		if curl -s -o /dev/null "$SITE_URL/wp-includes/images/blank.gif"; then
			return 0
		fi
		sleep 0.1
	done
	cat "$WORK_DIR/server.log" >&2
	die "php -S did not start on $SITE_URL"
}

stop_server() {
	if [[ -n "$SERVER_PID" ]]; then
		kill "$SERVER_PID" 2>/dev/null || true
		wait "$SERVER_PID" 2>/dev/null || true
		SERVER_PID=""
	fi
}

# Requests the homepage and checks the status and the PHP error log.
check_homepage() {
	local label="$1" status
	status="$(curl -s -o "$WORK_DIR/home.html" -w '%{http_code}' "$SITE_URL/")"
	if [[ "$status" == "200" ]]; then
		pass "$label: homepage returns 200"
	else
		fail "$label: homepage returned $status"
	fi

	if grep -Eiq 'PHP (Warning|Fatal error|Parse error)|critical error' "$WORK_DIR/php-errors.log" "$WORK_DIR/home.html"; then
		fail "$label: PHP warnings or fatals"
		cat "$WORK_DIR/php-errors.log" >&2
	else
		pass "$label: no PHP warnings or fatals"
	fi
}

check_eq() {
	local label="$1" got="$2" want="$3"
	if [[ "$got" == "$want" ]]; then
		pass "$label"
	else
		fail "$label: got '$got', want '$want'"
	fi
}

# What a request sees: vector-mu's runtime, and whether the fork loaded.
BOOT_PROBE='
echo defined( "VECTOR_MU_RUNTIME" ) ? VECTOR_MU_RUNTIME : "not-booted", " ";
$fork = false;
foreach ( get_included_files() as $file ) {
	if ( str_ends_with( $file, "/vector-wordpress-plugin/vector-wordpress-plugin.php" ) ) {
		$fork = true;
	}
}
echo ( $fork || class_exists( "Ymir\\Plugin\\Plugin", false ) ) ? "fork-loaded" : "fork-absent";
'

# --- Artifact ----------------------------------------------------------------

if [[ $# -ge 1 ]]; then
	ARTIFACT="$(cd "$(dirname "$1")" && pwd)/$(basename "$1")"
	[[ -f "$ARTIFACT" ]] || die "no artifact at $1"
else
	version="$(sed -n "s/^[[:space:]]*public const VERSION = '\([^']*\)';.*/\1/p" "$PROJECT_DIR/src/Plugin.php")"
	"$PROJECT_DIR/bin/build-release" "$version" "$WORK_DIR/dist"
	ARTIFACT="$WORK_DIR/dist/vector-mu-${version}.tar.gz"
fi
echo "Testing $ARTIFACT"

# --- WordPress ---------------------------------------------------------------

curl -sSfL -o "$WP_CLI" "https://github.com/wp-cli/wp-cli/releases/download/v${WP_CLI_VERSION}/wp-cli-${WP_CLI_VERSION}.phar"
[[ "$(sha256 "$WP_CLI")" == "$WP_CLI_SHA256" ]] || die "WP-CLI ${WP_CLI_VERSION} checksum mismatch"

php -r '
	$db = new mysqli( $argv[1], $argv[2], $argv[3], "", (int) $argv[4] );
	$name = $db->real_escape_string( $argv[5] );
	$db->query( "DROP DATABASE IF EXISTS `$name`" );
	$db->query( "CREATE DATABASE `$name`" );
' "$DB_HOST" "$DB_USER" "$DB_PASSWORD" "$DB_PORT" "$DB_NAME"

mkdir -p "$WP_DIR"
wp core download --version="$WP_VERSION" --locale=en_US --skip-content --quiet
wp core verify-checksums --quiet
wp config create \
	--dbname="$DB_NAME" \
	--dbuser="$DB_USER" \
	--dbpass="$DB_PASSWORD" \
	--dbhost="${DB_HOST}:${DB_PORT}" \
	--skip-check \
	--quiet
wp core install \
	--url="$SITE_URL" \
	--title="vector-mu test" \
	--admin_user=admin \
	--admin_password="$(php -r 'echo bin2hex( random_bytes( 16 ) );')" \
	--admin_email=admin@example.com \
	--skip-email \
	--quiet
# wp_install() guesses siteurl from the request path; pin both URLs.
wp option update siteurl "$SITE_URL" --quiet
wp option update home "$SITE_URL" --quiet

# A theme to render the homepage with (--skip-content leaves none).
mkdir -p "$WP_DIR/wp-content/themes/vector-mu-test"
cat >"$WP_DIR/wp-content/themes/vector-mu-test/style.css" <<'EOF'
/*
Theme Name: vector-mu test
*/
EOF
echo '<?php echo "vector-mu test theme";' >"$WP_DIR/wp-content/themes/vector-mu-test/index.php"
wp theme activate vector-mu-test --quiet

# --- Install the artifact ----------------------------------------------------

MU_DIR="$WP_DIR/wp-content/mu-plugins"
mkdir -p "$MU_DIR"
tar -xzf "$ARTIFACT" -C "$MU_DIR"
cp "$MU_DIR/vector-mu/mu-loader.php" "$MU_DIR/vector-mu.php"

# --- VECTOR_RUNTIME=dev ------------------------------------------------------

RUNTIME=dev
check_eq "dev: vector-mu boots as dev without the fork" "$(wp eval "$BOOT_PROBE")" "dev fork-absent"

start_server
check_homepage "dev"

printf '%s' 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=' |
	php -r 'echo base64_decode( stream_get_contents( STDIN ) );' >"$WORK_DIR/pixel.png"
attachment_id="$(wp media import "$WORK_DIR/pixel.png" --porcelain)"
upload_url="$(wp eval "echo wp_get_attachment_url( $attachment_id );")"
upload_file="$(wp eval "echo get_attached_file( $attachment_id );")"

case "$upload_url" in
"$SITE_URL/wp-content/uploads/"*) pass "dev: upload URL is local ($upload_url)" ;;
*) fail "dev: upload URL is not local: $upload_url" ;;
esac

case "$upload_file" in
"$WP_DIR/wp-content/uploads/"*)
	if [[ -f "$upload_file" ]]; then
		pass "dev: upload is on disk"
	else
		fail "dev: upload missing at $upload_file"
	fi
	;;
*) fail "dev: upload is not in the local uploads dir: $upload_file" ;;
esac

status="$(curl -s -o "$WORK_DIR/served.png" -w '%{http_code}' "$upload_url")"
if [[ "$status" == "200" ]] && cmp -s "$WORK_DIR/served.png" "$WORK_DIR/pixel.png"; then
	pass "dev: upload is served from disk"
else
	fail "dev: upload request returned $status or different bytes"
fi
check_homepage "dev (after upload)"
stop_server

# --- VECTOR_RUNTIME unset (lambda) -------------------------------------------

unset RUNTIME
check_eq "unset: vector-mu boots as lambda with the fork" "$(wp eval "$BOOT_PROBE")" "lambda fork-loaded"

# Without the preview gate's variables the gate refuses every request.
start_server
status="$(curl -s -o "$WORK_DIR/home.html" -w '%{http_code}' "$SITE_URL/")"
check_eq "unset: without the gate's variables the homepage is refused" "$status" "401"
if grep -q 'This preview site is private' "$WORK_DIR/home.html"; then
	pass "unset: the refusal is the private page"
else
	fail "unset: the refusal is not the private page"
fi
if grep -q 'Vector MU: preview gate refused a request: VECTOR_PREVIEW_HOST, VECTOR_GATE_DOCUMENT_URL, VECTOR_GATE_DOCUMENT_TOKEN, VECTOR_GATE_COOKIE_SECRET, VECTOR_LOOPBACK_SECRET missing or invalid' "$WORK_DIR/php-errors.log"; then
	pass "unset: the missing variables are logged"
else
	fail "unset: the missing variables were not logged"
	cat "$WORK_DIR/php-errors.log" >&2
fi
stop_server

# With them, and 127.0.0.1 as a public host, nothing is gated.
GATE_ENV=("VECTOR_PREVIEW_HOST=preview.example.test" "VECTOR_PUBLIC_HOSTS=127.0.0.1" "${GATE_SECRETS[@]}")
start_server
check_homepage "unset"
stop_server

# --- Build endpoint ----------------------------------------------------------

# A plugin that redirects every web request to the login page, standing in for
# a login wall or maintenance plugin. vector-mu answers before it loads.
mkdir -p "$WP_DIR/wp-content/plugins/vector-mu-test-wall"
cat >"$WP_DIR/wp-content/plugins/vector-mu-test-wall/vector-mu-test-wall.php" <<'EOF'
<?php
/*
Plugin Name: vector-mu test wall
*/
add_action( 'plugins_loaded', static function () {
	if ( ! defined( 'WP_CLI' ) ) {
		wp_redirect( wp_login_url(), 302 );
		exit;
	}
} );
EOF
wp plugin activate vector-mu-test-wall --quiet

# Requests $SITE_URL$2 with method $1 and prints "<status> <body>"; the
# response headers go to $WORK_DIR/build.headers.
build_request() {
	local method="$1" url_path="$2" status
	: >"$WORK_DIR/build.body"
	if [[ "$method" == "HEAD" ]]; then
		# curl -I writes the headers to -o too; a HEAD response has no body.
		status="$(curl -s -I -D "$WORK_DIR/build.headers" -o /dev/null -w '%{http_code}' "$SITE_URL$url_path")"
	else
		status="$(curl -s -X "$method" -D "$WORK_DIR/build.headers" -o "$WORK_DIR/build.body" -w '%{http_code}' "$SITE_URL$url_path")"
	fi
	printf '%s %s' "$status" "$(cat "$WORK_DIR/build.body")"
}

check_header() {
	local label="$1" pattern="$2"
	if tr -d '\r' <"$WORK_DIR/build.headers" | grep -Eiq "$pattern"; then
		pass "$label"
	else
		fail "$label: no header matching '$pattern'"
		cat "$WORK_DIR/build.headers" >&2
	fi
}

BUILD_ID="01JD3V7Q8M2X4Y6Z9ABCDEFGHK"

start_server
check_eq "build: the wall redirects the homepage" "$(build_request GET /)" "302 "
check_eq "build: 404 without vector-build.php" "$(build_request GET /__vector/build)" '404 {"build_id":null}'

printf "<?php return ['build_id' => '%s'];" "$BUILD_ID" >"$WP_DIR/vector-build.php"
chmod 0640 "$WP_DIR/vector-build.php"
check_eq "build: GET with a cache-busting query returns the build ID" \
	"$(build_request GET "/__vector/build?vector_check=$RANDOM$RANDOM")" "200 {\"build_id\":\"$BUILD_ID\"}"
check_header "build: Cache-Control is no-store" '^cache-control: no-store, no-cache, must-revalidate, max-age=0, private$'
check_header "build: Content-Type is JSON" '^content-type: application/json'
check_eq "build: HEAD is 200" "$(build_request HEAD /__vector/build)" "200 "
check_eq "build: POST is 405" "$(build_request POST /__vector/build)" '405 {"build_id":null}'
check_header "build: 405 sends Allow" '^allow: GET, HEAD$'
check_eq "build: a trailing slash is left to WordPress" "$(build_request GET /__vector/build/)" "302 "

printf "<?php return ['build_id' => 'not-a-ulid'];" >"$WP_DIR/vector-build.php"
check_eq "build: 404 for an invalid build ID" "$(build_request GET /__vector/build)" '404 {"build_id":null}'
if grep -q 'Vector MU: ignored vector-build.php' "$WORK_DIR/php-errors.log"; then
	pass "build: the invalid file is logged"
else
	fail "build: the invalid file was not logged"
fi
if grep -Eiq 'PHP (Warning|Fatal error|Parse error)' "$WORK_DIR/php-errors.log"; then
	fail "build: PHP warnings or fatals"
	cat "$WORK_DIR/php-errors.log" >&2
else
	pass "build: no PHP warnings or fatals"
fi
stop_server

printf "<?php return ['build_id' => '%s'];" "$BUILD_ID" >"$WP_DIR/vector-build.php"

# --- Preview gate ------------------------------------------------------------

# 127.0.0.1 is the preview hostname and no host is public; control.invalid
# never resolves, so the gate has no document, as in a cold container during
# an outage.
GATE_ENV=("VECTOR_PREVIEW_HOST=127.0.0.1" "${GATE_SECRETS[@]}")
start_server
check_eq "gate: a page is refused" "$(build_request GET / | head -c 4)" "401 "
check_header "gate: the private page is noindex" '^x-robots-tag: noindex, nofollow$'
check_header "gate: the private page is private, no-store" '^cache-control: private, no-store$'
if grep -q 'This preview site is private' "$WORK_DIR/build.body"; then
	pass "gate: the refusal is the private page"
else
	fail "gate: the refusal is not the private page"
fi
check_eq "gate: a cookie can't get in without a gate document" \
	"$(curl -s -o /dev/null -w '%{http_code}' -H 'Cookie: __Host-vector_gate=v1.1.user.x.y' "$SITE_URL/")" "401"
if grep -q 'Vector MU: preview gate: document fetch failed' "$WORK_DIR/php-errors.log"; then
	pass "gate: the failed fetch is logged"
else
	fail "gate: the failed fetch was not logged"
	cat "$WORK_DIR/php-errors.log" >&2
fi
check_eq "gate: another host (a vanity domain) is refused" \
	"$(curl -s -o /dev/null -w '%{http_code}' -H 'Host: my-site-abc123.ymirsite.com' "$SITE_URL/")" "401"
check_eq "gate: the build endpoint is exempt" "$(build_request GET /__vector/build)" "200 {\"build_id\":\"$BUILD_ID\"}"
check_header "gate: the build endpoint is noindex on the preview hostname" '^x-robots-tag: noindex, nofollow$'
check_header "gate: the build endpoint is private, no-store on the preview hostname" '^cache-control: private, no-store$'
check_eq "gate: the loopback secret gets through to WordPress (the wall)" \
	"$(curl -s -o /dev/null -w '%{http_code}' -H 'X-Vector-Loopback: 0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef' "$SITE_URL/")" "302"
if grep -Eiq 'PHP (Warning|Fatal error|Parse error)' "$WORK_DIR/php-errors.log"; then
	fail "gate: PHP warnings or fatals"
	cat "$WORK_DIR/php-errors.log" >&2
else
	pass "gate: no PHP warnings or fatals"
fi
stop_server

# After launch: 127.0.0.1 is still the preview hostname, the site has a public
# host, and WP_HOME is on it, so the preview hostname redirects there.
GATE_ENV=("VECTOR_PREVIEW_HOST=127.0.0.1" "VECTOR_PUBLIC_HOSTS=www.example.test" "WP_HOME=https://www.example.test" "${GATE_SECRETS[@]}")
start_server
check_eq "launched: the preview hostname redirects" "$(build_request GET '/a/?b=1')" "301 "
check_header "launched: to WP_HOME's host, keeping path and query" '^location: https://www\.example\.test/a/\?b=1$'
check_eq "launched: the build endpoint still answers" "$(build_request GET /__vector/build)" "200 {\"build_id\":\"$BUILD_ID\"}"
stop_server
GATE_ENV=("VECTOR_PREVIEW_HOST=preview.example.test" "VECTOR_PUBLIC_HOSTS=127.0.0.1" "${GATE_SECRETS[@]}")

RUNTIME=dev
start_server
check_eq "build: dev leaves the path to WordPress" "$(build_request GET /__vector/build)" "302 "
stop_server
unset RUNTIME

wp plugin deactivate vector-mu-test-wall --quiet
rm -rf "$WP_DIR/wp-content/plugins/vector-mu-test-wall" "$WP_DIR/vector-build.php"

# --- Unknown VECTOR_RUNTIME --------------------------------------------------

RUNTIME=bogus
probe="$(wp eval "$BOOT_PROBE" 2>"$WORK_DIR/bogus.err")"
check_eq "unknown: vector-mu treats it as dev" "$probe" "dev fork-absent"
if grep -q 'unknown VECTOR_RUNTIME value "bogus"' "$WORK_DIR/bogus.err"; then
	pass "unknown: the value is logged"
else
	fail "unknown: no log line"
	cat "$WORK_DIR/bogus.err" >&2
fi

# --- Dev mail capture -------------------------------------------------------

# The stand-in records its argv and stdin, and exits with the code in
# $CAPTURE_DIR/exit (0 without it).
CAPTURE_DIR="$WORK_DIR/capture"
mkdir -p "$CAPTURE_DIR"
cat >"$CAPTURE_DIR/vector-sendmail" <<SCRIPT
#!/bin/sh
printf '%s\n' "\$@" > "$CAPTURE_DIR/args"
cat > "$CAPTURE_DIR/message.eml"
[ -f "$CAPTURE_DIR/exit" ] && exit "\$(cat "$CAPTURE_DIR/exit")"
exit 0
SCRIPT
chmod 0755 "$CAPTURE_DIR/vector-sendmail"

# Only in dev: swap vector-mu's capture for one using the stand-in, and set up
# SMTP the way a mailer plugin does, at a host that never answers (TEST-NET-1).
cat >"$MU_DIR/zz-vector-mu-mail-test.php" <<PHP
<?php
if ( 'dev' !== getenv( 'VECTOR_RUNTIME' ) ) {
	return;
}
remove_all_filters( 'pre_wp_mail', PHP_INT_MIN );
( new VectorMU\\Modules\\DevMailCapture( VectorMU\\Runtime::DEV, '$CAPTURE_DIR/vector-sendmail' ) )->register();
add_action( 'phpmailer_init', static function ( \$mailer ) {
	\$mailer->isSMTP();
	\$mailer->Host     = '192.0.2.1';
	\$mailer->Port     = 587;
	\$mailer->SMTPAuth = true;
	\$mailer->Username = 'smtp-user';
	\$mailer->Password = 'smtp-pass';
	\$mailer->Timeout  = 5;
} );
add_action( 'wp_mail_failed', static function ( \$error ) {
	echo 'wp_mail_failed: ', \$error->get_error_message(), ' ';
} );
PHP

MAIL_PROBE='
var_export( wp_mail( "Ada <ada@example.com>", "Captured subject", "Captured body", [ "From: Site <site@example.com>", "Cc: bob@example.com", "Bcc: carol@example.com", "X-Probe: 1" ] ) );
'

RUNTIME=dev
started="$(date +%s)"
result="$(wp eval "$MAIL_PROBE")"
elapsed=$(($(date +%s) - started))
check_eq "dev mail: wp_mail() returns true" "$result" "true"
if [[ "$elapsed" -lt 5 ]]; then
	pass "dev mail: no SMTP connection attempted"
else
	fail "dev mail: wp_mail() took ${elapsed}s, as if it tried SMTP"
fi
check_eq "dev mail: argv" "$(tr '\n' ' ' <"$CAPTURE_DIR/args")" "-t -i "
for header in \
	'To: Ada <ada@example.com>' \
	'Cc: bob@example.com' \
	'Bcc: carol@example.com' \
	'Subject: Captured subject' \
	'X-Probe: 1' \
	'From: Site <site@example.com>'; do
	if grep -qxF "$header" "$CAPTURE_DIR/message.eml"; then
		pass "dev mail: message has '$header'"
	else
		fail "dev mail: message lacks '$header'"
		cat "$CAPTURE_DIR/message.eml" >&2
	fi
done
if grep -qxF 'Captured body' "$CAPTURE_DIR/message.eml"; then
	pass "dev mail: message has the body"
else
	fail "dev mail: message lacks the body"
fi

echo 75 >"$CAPTURE_DIR/exit"
result="$(wp eval "$MAIL_PROBE")"
case "$result" in
"wp_mail_failed: Could not capture mail: "*"exited 75 false") pass "dev mail: a refused message fails wp_mail()" ;;
*) fail "dev mail: a refused message gave '$result'" ;;
esac
rm -f "$CAPTURE_DIR/exit"

unset RUNTIME
check_eq "unset: mail capture only where the binary exists" \
	"$(wp eval 'global $wp_filter;
$on = false;
foreach ( isset( $wp_filter["pre_wp_mail"] ) ? $wp_filter["pre_wp_mail"]->callbacks : [] as $callbacks ) {
	foreach ( $callbacks as $callback ) {
		$on = $on || ( is_array( $callback["function"] ) && $callback["function"][0] instanceof VectorMU\Modules\DevMailCapture );
	}
}
echo $on ? "on" : "off";')" \
	"$(if [[ -x /opt/vector/bin/vector-sendmail ]]; then echo on; else echo off; fi)"

# --- Send limits -------------------------------------------------------------

# With VECTOR_RUNTIME unset and no capture binary, MailLimit is on. Each probe
# is its own request (and database connection). The later pre_wp_mail filter
# stands in for the sender: a send the limiter lets through returns true there,
# so nothing is sent, and one it refuses keeps its false. The probe prints
# whose wp_mail() is defined: "core" or "fork".
LIMIT_PROBE='
add_action( "wp_mail_failed", static function ( $error ) {
	echo "wp_mail_failed: ", $error->get_error_message(), " ";
} );
add_filter( "pre_wp_mail", static fn ( $result ) => $result ?? true );
$file = ( new ReflectionFunction( "wp_mail" ) )->getFileName();
echo str_ends_with( $file, "/wp-includes/pluggable.php" ) ? "core" : ( str_ends_with( $file, "/vector-wordpress-plugin/pluggable.php" ) ? "fork" : $file ), " ";
var_export( wp_mail( "ada@example.com", "Limited subject", "Limited body" ) );
'

# Runs PHP with $wpdb and $table (the counts table) in scope.
mail_sql() {
	wp eval 'global $wpdb; $table = $wpdb->base_prefix . "vector_mail_counts"; '"$1"
}

# The counts table's rows as "day=N hour=N ..." (an hour bucket is "hour"),
# or "none" when the table doesn't exist.
MAIL_COUNTS='
if ( null === $wpdb->get_var( $wpdb->prepare( "SHOW TABLES LIKE %s", $table ) ) ) {
	echo "none";
	return;
}
$out = [];
foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT bucket, count FROM %i ORDER BY bucket", $table ) ) as $row ) {
	$out[] = ( str_contains( $row->bucket, "T" ) ? "hour" : "day" ) . "=" . $row->count;
}
echo implode( " ", $out );
'

MAIL_TRUNCATE='$wpdb->query( $wpdb->prepare( "TRUNCATE TABLE %i", $table ) );'

LIMIT_ERROR="isn't a whole number from 0 to 1000000"

unset RUNTIME
MAIL_ENV=("VECTOR_MAIL_DAILY_LIMIT=3" "VECTOR_MAIL_SENDER=wordpress")
check_eq "limits: a missing variable refuses, naming it" "$(wp eval "$LIMIT_PROBE")" \
	"core wp_mail_failed: Email not sent: the VECTOR_MAIL_HOURLY_LIMIT environment variable is missing or $LIMIT_ERROR false"
MAIL_ENV=("VECTOR_MAIL_HOURLY_LIMIT=2" "VECTOR_MAIL_DAILY_LIMIT=-3" "VECTOR_MAIL_SENDER=wordpress")
result="$(wp eval "$LIMIT_PROBE")"
check_eq "limits: an invalid variable refuses, naming it" "$result" \
	"core wp_mail_failed: Email not sent: the VECTOR_MAIL_DAILY_LIMIT environment variable is missing or $LIMIT_ERROR false"
case "$result" in
*-3*) fail "limits: the refusal includes the variable's value" ;;
*) pass "limits: the refusal leaves out the variable's value" ;;
esac
MAIL_ENV=("VECTOR_MAIL_HOURLY_LIMIT=2" "VECTOR_MAIL_DAILY_LIMIT=3" "VECTOR_MAIL_SENDER=smtp")
check_eq "limits: an unknown sender refuses" "$(wp eval "$LIMIT_PROBE")" \
	"fork wp_mail_failed: Email not sent: the VECTOR_MAIL_SENDER environment variable is missing or isn't \"ses\" or \"wordpress\" false"
MAIL_ENV=("VECTOR_MAIL_HOURLY_LIMIT=0" "VECTOR_MAIL_DAILY_LIMIT=3" "VECTOR_MAIL_SENDER=wordpress")
check_eq "limits: a limit of 0 refuses" "$(wp eval "$LIMIT_PROBE")" \
	"core wp_mail_failed: Email not sent: the site's hourly send limit is 0 false"
check_eq "limits: no table before a counted send" "$(mail_sql "$MAIL_COUNTS")" "none"

MAIL_ENV=("VECTOR_MAIL_HOURLY_LIMIT=2" "VECTOR_MAIL_DAILY_LIMIT=3" "VECTOR_MAIL_SENDER=wordpress")
check_eq "limits: the first send passes, through core's wp_mail()" "$(wp eval "$LIMIT_PROBE")" "core true"
check_eq "limits: the first send makes the table and both buckets" "$(mail_sql "$MAIL_COUNTS")" "day=1 hour=1"
check_eq "limits: the second send passes" "$(wp eval "$LIMIT_PROBE")" "core true"
check_eq "limits: the third send is over the hourly limit" "$(wp eval "$LIMIT_PROBE")" \
	"core wp_mail_failed: Email not sent: the site's hourly send limit was reached false"
check_eq "limits: the refused attempt counts too" "$(mail_sql "$MAIL_COUNTS")" "day=3 hour=3"
check_eq "limits: the table's columns" \
	"$(mail_sql 'foreach ( $wpdb->get_results( $wpdb->prepare( "SHOW COLUMNS FROM %i", $table ) ) as $c ) { echo $c->Field, ":", $c->Type, ":", $c->Null, ":", $c->Key, " "; }')" \
	"bucket:varchar(16):NO:PRI count:int unsigned:NO: "

# Two sends from an earlier hour today: this hour's bucket is new, but the day
# already has 2, so one more passes and the next is over the daily limit.
mail_sql "$MAIL_TRUNCATE"'
$now = time();
foreach ( [ gmdate( "Y-m-d", $now ) => 2, gmdate( "Y-m-d", $now ) . "T" . ( gmdate( "H", $now ) === "00" ? "99" : sprintf( "%02d", (int) gmdate( "H", $now ) - 1 ) ) => 2 ] as $bucket => $count ) {
	$wpdb->query( $wpdb->prepare( "INSERT INTO %i (bucket, count) VALUES (%s, %d)", $table, $bucket, $count ) );
}'
check_eq "limits: a send in a new hour passes" "$(wp eval "$LIMIT_PROBE")" "core true"
check_eq "limits: the next is over the daily limit" "$(wp eval "$LIMIT_PROBE")" \
	"core wp_mail_failed: Email not sent: the site's daily send limit was reached false"
check_eq "limits: an earlier hour's bucket is left alone" \
	"$(mail_sql 'echo $wpdb->get_var( $wpdb->prepare( "SELECT GROUP_CONCAT(count ORDER BY bucket) FROM %i", $table ) );')" \
	"4,2,2"

# The first send of a day prunes every bucket before yesterday, of both kinds.
mail_sql "$MAIL_TRUNCATE"'
$day = static fn ( int $ago ): string => gmdate( "Y-m-d", time() - $ago * DAY_IN_SECONDS );
foreach ( [ $day( 3 ), $day( 3 ) . "T23", $day( 2 ), $day( 2 ) . "T00", $day( 2 ) . "T23", $day( 1 ), $day( 1 ) . "T05" ] as $bucket ) {
	$wpdb->query( $wpdb->prepare( "INSERT INTO %i (bucket, count) VALUES (%s, 1)", $table, $bucket ) );
}'
check_eq "limits: the first send of the day passes" "$(wp eval "$LIMIT_PROBE")" "core true"
check_eq "limits: buckets from before yesterday are pruned" \
	"$(mail_sql '$day = static fn ( int $ago ): string => gmdate( "Y-m-d", time() - $ago * DAY_IN_SECONDS );
$got = $wpdb->get_col( $wpdb->prepare( "SELECT bucket FROM %i ORDER BY bucket", $table ) );
echo implode( " ", str_replace( [ $day( 3 ), $day( 2 ), $day( 1 ), $day( 0 ) ], [ "D-3", "D-2", "D-1", "D0" ], $got ) );')" \
	"D-2 D-2T00 D-2T23 D-1 D-1T05 D0 D0T$(date -u +%H)"

# What the module relies on: 1 affected row for an insert and 2 for an update,
# and LAST_INSERT_ID() set only by the update (an insert leaves the
# connection's earlier value, since the table has no AUTO_INCREMENT).
check_eq "limits: MySQL's upsert semantics" \
	"$(mail_sql "$MAIL_TRUNCATE"'
$upsert = static function ( string $bucket ) use ( $wpdb, $table ): string {
	$wpdb->query( $wpdb->prepare( "INSERT INTO %i (bucket, count) VALUES (%s, 1) ON DUPLICATE KEY UPDATE count = LAST_INSERT_ID(count + 1)", $table, $bucket ) );
	return $wpdb->rows_affected . ":" . $wpdb->get_var( "SELECT LAST_INSERT_ID()" );
};
echo $upsert( "a" ), " ", $upsert( "a" ), " ", $upsert( "a" ), " ", $upsert( "b" );')" \
	"1:0 2:2 2:3 1:3"

# With ses, the fork's wp_mail() is in place, and limited the same way.
mail_sql "$MAIL_TRUNCATE"
MAIL_ENV=("VECTOR_MAIL_HOURLY_LIMIT=1" "VECTOR_MAIL_DAILY_LIMIT=3" "VECTOR_MAIL_SENDER=ses")
check_eq "limits: ses keeps the fork's wp_mail(), and a send passes" "$(wp eval "$LIMIT_PROBE")" "fork true"
check_eq "limits: the fork's wp_mail() is limited too" "$(wp eval "$LIMIT_PROBE")" \
	"fork wp_mail_failed: Email not sent: the site's hourly send limit was reached false"
mail_sql "$MAIL_TRUNCATE"

# --- Production mail without a configuration set ---------------------------

# With VECTOR_RUNTIME unset and sender ses, the fork's SES wp_mail() is in
# place. Within the limits and without VECTOR_SES_CONFIGURATION_SET (clean_env
# never passes it) it refuses the send before calling SES.
MAIL_ENV=("VECTOR_MAIL_HOURLY_LIMIT=10" "VECTOR_MAIL_DAILY_LIMIT=10" "VECTOR_MAIL_SENDER=ses")
LAMBDA_MAIL_PROBE='
add_action( "wp_mail_failed", static function ( $error ) {
	echo "wp_mail_failed: ", $error->get_error_message(), " ";
} );
var_export( wp_mail( "ada@example.com", "Production subject", "Production body", [ "From: Site <site@example.com>" ] ) );
'
result="$(wp eval "$LAMBDA_MAIL_PROBE")"
case "$result" in
"wp_mail_failed: Email not sent: the VECTOR_SES_CONFIGURATION_SET environment variable is missing or isn't a valid SES configuration set name false")
	pass "unset: wp_mail() refuses without VECTOR_SES_CONFIGURATION_SET"
	;;
*) fail "unset: wp_mail() without VECTOR_SES_CONFIGURATION_SET gave '$result'" ;;
esac
MAIL_ENV=()

if [[ "$FAILURES" -gt 0 ]]; then
	die "$FAILURES check(s) failed"
fi
echo "All checks passed"
