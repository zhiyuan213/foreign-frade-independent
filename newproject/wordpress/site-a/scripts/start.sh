#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."

ROOT="$(cd ../.. && pwd)"
if [[ ! -f .env ]]; then
  if [[ -f "$ROOT/config/site.env" ]]; then
    python3 "$ROOT/scripts/init-site.py"
  else
    echo "Missing .env. From the newproject root run: cp config/site.env.example config/site.env && edit it && python3 scripts/init-site.py" >&2
    exit 1
  fi
fi

if [[ -n "${DOCKER_BIN:-}" ]]; then
  DOCKER="$DOCKER_BIN"
elif [[ -x "$HOME/.docker/bin/docker" ]]; then
  DOCKER="$HOME/.docker/bin/docker"
elif command -v docker >/dev/null 2>&1; then
  DOCKER="$(command -v docker)"
elif [[ -x /Applications/Docker.app/Contents/Resources/bin/docker ]]; then
  DOCKER=/Applications/Docker.app/Contents/Resources/bin/docker
else
  echo "Docker not found. Install Docker Desktop or set DOCKER_BIN." >&2
  exit 1
fi

compose() { "$DOCKER" compose "$@"; }
wp_cli() { compose run --rm -T --interactive=false cli wp "$@"; }

compose up -d --wait db wordpress

if ! wp_cli core is-installed >/dev/null 2>&1; then
  compose run --rm -T --interactive=false cli sh -c \
    'wp core install --url="$WP_URL" --title="$WP_TITLE" --admin_user="$WP_ADMIN_USER" --admin_password="$WP_ADMIN_PASSWORD" --admin_email="$WP_ADMIN_EMAIL" --skip-email'
  if [[ -n "${WP_TAGLINE:-}" ]]; then
    wp_cli option update blogdescription "$WP_TAGLINE" >/dev/null
  fi
fi

if ! wp_cli plugin is-installed woocommerce >/dev/null 2>&1; then
  if ! wp_cli plugin install woocommerce --activate; then
    echo "wp plugin install failed (often a proxy/DNS URL-filter issue); retrying with a direct zip download inside the CLI container..." >&2
    compose run --rm -T --interactive=false --entrypoint sh cli -c \
      'set -e; d=/tmp/woocommerce-install; mkdir -p "$d"; curl -fsSL --retry 2 --max-time 120 -o "$d/woocommerce.zip" https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip; wp plugin install "$d/woocommerce.zip" --activate; rm -rf "$d"'
  fi
fi
wp_cli plugin activate woocommerce >/dev/null
wp_cli theme activate site-a >/dev/null
wp_cli rewrite structure '/%postname%/' --hard >/dev/null 2>&1 || true

printf '\nSite A is ready at %s/\n' "$(grep '^WP_URL=' .env | cut -d= -f2-)"
printf 'Admin: %s/wp-admin/  (username/password are in wordpress/site-a/.env)\n' "$(grep '^WP_URL=' .env | cut -d= -f2-)"
printf 'Payment/admin-bridge plugins are mounted but unconfigured. Configure them in WordPress admin only when needed.\n'
printf 'Stop with: docker compose stop  (avoid down -v unless you intend to delete the local database)\n'
