#!/bin/bash
# Start the throwaway WordPress (compose.yaml) and install it. Safe to run again.
set -euo pipefail
cd "$(dirname "$0")"
docker compose up -d --build --wait
wp() { docker compose exec -T -u www-data wordpress wp "$@"; }
if ! wp core is-installed 2>/dev/null; then
  wp core install --url=http://localhost:8190 --title=Burnish --admin_user=admin --admin_password=password \
    --admin_email=admin@example.com --skip-email
  wp rewrite structure '/%postname%/'
fi
wp plugin is-active burnish || wp plugin activate burnish
wp core version
