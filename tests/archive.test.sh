#!/bin/bash
# What `git archive` makes of the last commit, with .gitattributes as it is now, is the plugin and nothing else.
set -euo pipefail
cd "$(dirname "$0")/.."
got="$(git archive --worktree-attributes --prefix=burnish/ HEAD | tar -t | grep -v '/$' | sort)"
want="$(sort <<'LIST'
burnish/LICENSE
burnish/README.md
burnish/assets/js/library.js
burnish/assets/sRGB-v2-micro.icc
burnish/burnish.php
burnish/includes/class-burnish-file.php
burnish/includes/class-burnish-optimizer.php
burnish/includes/library.php
burnish/includes/settings.php
burnish/includes/upload.php
burnish/languages/burnish.pot
burnish/readme.txt
LIST
)"
if [ "$got" != "$want" ]; then
  echo "FAIL the archive is not the plugin alone (- wanted, + there):"
  diff <(echo "$want") <(echo "$got") || true
  exit 1
fi
echo "ok   the archive is the plugin, all of it and nothing else"
