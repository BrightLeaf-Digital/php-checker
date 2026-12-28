#!/usr/bin/env bash
set -euo pipefail

# Run the integration suite against real WordPress with its own database,
# once as a single site and once as a network.
#
# WordPress core is read from the installation this plugin sits in, but nothing in that
# installation is written to or shared: the database is a throwaway MariaDB container, and
# wp-content is a temporary directory, so the site's uploads, mu-plugins and object-cache.php
# stay out of the run.
#
#   composer test:integration
#   composer test:integration -- --filter Ajax
#
# Environment (all optional):
#   GOPCS_TEST_WP_DIR    WordPress root. Default: the installation around this plugin.
#   GOPCS_TEST_DB_HOST   Use this server instead of a container. EVERY wptests_ table in
#                       GOPCS_TEST_DB_NAME (default gopcs_tests) is dropped. Also reads
#                       GOPCS_TEST_DB_USER and GOPCS_TEST_DB_PASSWORD.
#   GOPCS_TEST_DB_IMAGE  Container image. Default: mariadb:11.

plugin_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
export GOPCS_TEST_WP_DIR="${GOPCS_TEST_WP_DIR:-$(cd "$plugin_dir/../../.." && pwd)}"

for required in "$GOPCS_TEST_WP_DIR/wp-settings.php" "$plugin_dir/vendor/phpunit/phpunit/phpunit"; do
  if [ ! -f "$required" ]; then
    echo "Missing $required. Run composer install, and see the environment variables in $0." >&2
    exit 2
  fi
done

container=""
GOPCS_TEST_CONTENT_DIR="$(mktemp -d "${TMPDIR:-/tmp}/gopcs-integration.XXXXXX")"
export GOPCS_TEST_CONTENT_DIR
cleanup() {
  [ -z "$container" ] || docker rm -f -v "$container" >/dev/null 2>&1 || true
  # The plugin inside is a symlink; rm removes the link, never what it points to.
  rm -rf "$GOPCS_TEST_CONTENT_DIR"
}
trap cleanup EXIT

mkdir -p "$GOPCS_TEST_CONTENT_DIR/plugins" "$GOPCS_TEST_CONTENT_DIR/themes" "$GOPCS_TEST_CONTENT_DIR/uploads"
ln -s "$plugin_dir" "$GOPCS_TEST_CONTENT_DIR/plugins/scanner"

if [ -z "${GOPCS_TEST_DB_HOST:-}" ]; then
  # No password: the port is published on loopback only and the container lives for one run.
  container="gopcs-integration-$$"
  docker run -d --rm --memory 4g --memory-swap 4g --name "$container" -p 127.0.0.1::3306 --tmpfs /var/lib/mysql \
    -e MARIADB_ALLOW_EMPTY_ROOT_PASSWORD=1 -e MARIADB_DATABASE=gopcs_tests \
    "${GOPCS_TEST_DB_IMAGE:-mariadb:11}" >/dev/null
  GOPCS_TEST_DB_HOST="$(docker port "$container" 3306/tcp | head -1)"
  export GOPCS_TEST_DB_HOST GOPCS_TEST_DB_USER=root GOPCS_TEST_DB_PASSWORD="" GOPCS_TEST_DB_NAME=gopcs_tests
  # The image starts a temporary server first, on its socket only; wait for the TCP one.
  ready=false
  for _ in $(seq 1 60); do
    if docker exec "$container" mariadb -h127.0.0.1 -uroot -e 'SELECT 1' gopcs_tests >/dev/null 2>&1; then
      ready=true
      break
    fi
    sleep 1
  done
  if [ "$ready" = false ]; then
    echo "The test database did not start:" >&2
    docker logs "$container" 2>&1 | tail -20 >&2
    exit 2
  fi
fi

# A run that hangs or keeps growing is stopped, instead of taking the machine down with it.
# WordPress lifts PHP's own memory limit while it loads, so the process gets one as well: 4 GB.
ulimit -v 4000000
php=(timeout --verbose --foreground --kill-after=10 600 php -d memory_limit=1G)
cd "$plugin_dir"
export WP_PHPUNIT__TESTS_CONFIG="$plugin_dir/tests/integration/wp-tests-config.php"
for multisite in 0 1; do
  WP_MULTISITE=$multisite "${php[@]}" vendor/phpunit/phpunit/phpunit -c phpunit-integration.xml "$@"
done
