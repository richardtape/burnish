#!/bin/bash
# Run a PHPUnit suite (unit or wp) inside the throwaway WordPress's container: tests/wp/phpunit.sh SUITE [OPTIONS...]
set -euo pipefail
suite="$1"; shift
cd "$(dirname "$0")"
exec docker compose exec -T -u www-data -w /var/www/html/wp-content/plugins/burnish wordpress \
  vendor/bin/phpunit --testsuite "$suite" --bootstrap "tests/php/bootstrap-$suite.php" "$@"
