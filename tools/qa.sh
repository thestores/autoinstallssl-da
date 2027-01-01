#!/bin/bash
# qa.sh [lint|unit|install|core|all]  - builds, copies the build to the DirectAdmin dev server and checks it with the
# server's own PHP (this Windows machine has no PHP). "install" packs the build on the server and installs it
# the way an administrator does: through DirectAdmin's plugin manager (POST /api/plugin-manager/plugins/install-file);
# when it is installed already, the way DirectAdmin's update does it (unpack over the folder, run scripts/update.sh).
# "core" runs the shared core's own tests (tests/run.php of the commit in core.lock) with DirectAdmin's PHP and -n,
# the way the plugin runs. "unit" runs the adapter's own tests (tests/unit) against the build, as root (JobRunner
# runs jobs as another user), in a temporary folder.
#   The server and the SSH key come from QA_HOST / QA_KEY, set in the environment or in tools/qa.env (not in git).
set -euo pipefail
cd "$(dirname "$0")/.."
[ -f tools/qa.env ] && . tools/qa.env
HOST="${QA_HOST:?set QA_HOST or create tools/qa.env}"
KEY="${QA_KEY:?set QA_KEY or create tools/qa.env}"
DIR="dadev/autoinstallssl"
PHP=/usr/local/bin/php
WHAT="${1:-all}"
S() { ssh -i "$KEY" -o BatchMode=yes -o LogLevel=ERROR "$HOST" "$@"; }

if [ "$WHAT" = core ] || [ "$WHAT" = all ]; then
  . ./core.lock
  git -C "$CORE_REPO" archive --format=tar "$CORE_REF" src templates tests locales VERSION packaging pages | S "rm -rf dadev/core && mkdir -p dadev/core && tar -xf - -C dadev/core && cd dadev/core && $PHP -n tests/run.php 2>&1 | tail -n 5"
  [ "$WHAT" = core ] && exit 0
fi

bash tools/build.sh
tar -czf - -C dist/build . | S "rm -rf $DIR && mkdir -p $DIR && tar -xzf - -C $DIR"

if [ "$WHAT" = lint ] || [ "$WHAT" = all ]; then python tools/i18n.py || exit 1; fi
if [ "$WHAT" = lint ] || [ "$WHAT" = all ]; then
  S "cd $DIR && fail=0; for f in \$(find . -name '*.php' -o -name '*.html' -path './user/*' -o -name '*.raw' -path './user/*' -o -name '*.html' -path './reseller/*' -o -name '*.html' -path './admin/*' -o -name '*.raw' -path './admin/*'); do $PHP -n -l \"\$f\" >/dev/null 2>/tmp/lint.err || { cat /tmp/lint.err; fail=1; }; done; for f in hooks/*.sh scripts/*.sh; do bash -n \"\$f\" || fail=1; done; [ \$fail = 0 ] && echo \"lint OK\"; exit \$fail"
fi
# the oldest PHP the plugin supports, when the dev server has one unpacked in ~/php81 (see docs/development.md)
if [ "$WHAT" = lint ] || [ "$WHAT" = all ]; then
  S "[ -x ~/php81/usr/bin/php ] || { echo 'PHP 8.1 lint skipped (no ~/php81)'; exit 0; }; cd $DIR && fail=0; for f in \$(grep -rl '<?php' --include='*.php' --include='*.html' --include='*.raw' .); do ~/php81/usr/bin/php -n -l \"\$f\" >/dev/null 2>/tmp/lint81.err || { cat /tmp/lint81.err; fail=1; }; done; [ \$fail = 0 ] && echo 'lint OK on PHP 8.1' || exit 1"
fi
if [ "$WHAT" = unit ] || [ "$WHAT" = all ]; then
  tar -czf - tests/unit | S "rm -rf dadev/unit && mkdir -p dadev/unit && tar -xzf - -C dadev/unit && sudo $PHP -n dadev/unit/tests/unit/run.php $DIR"
fi
if [ "$WHAT" = install ] || [ "$WHAT" = all ]; then
  S "cd $DIR && mkdir -p ../qa && chmod 0755 user/*.html user/*.raw reseller/*.html admin/*.html admin/*.raw hooks/*.sh scripts/*.sh && tar --owner=0 --group=0 -czf ../qa/autoinstallssl.tar.gz . && cd .. && \
     if sudo test -d /usr/local/directadmin/plugins/autoinstallssl; then \
       echo 'installed already: unpacked over it and update.sh run, as a DirectAdmin update does (the package says installed=no: put back)'; \
       sudo tar -xzf qa/autoinstallssl.tar.gz -C /usr/local/directadmin/plugins/autoinstallssl && sudo /bin/sh /usr/local/directadmin/plugins/autoinstallssl/scripts/update.sh && \
       sudo sed -i 's/^installed=no\$/installed=yes/' /usr/local/directadmin/plugins/autoinstallssl/plugin.conf; \
     else \
       URL=\$(sudo /usr/local/directadmin/directadmin api-url --user=admin | tail -n 1) && \
       curl -sk -u \"\$(echo \"\$URL\" | sed -E 's#^https?://([^@]*)@.*#\1#')\" -F file=@qa/autoinstallssl.tar.gz https://127.0.0.1:2222/api/plugin-manager/plugins/install-file; echo; \
     fi; \
     sudo grep -E '^(version|installed|active)=' /usr/local/directadmin/plugins/autoinstallssl/plugin.conf"
fi
