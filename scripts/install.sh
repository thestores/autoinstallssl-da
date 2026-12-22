#!/bin/sh
# Run by DirectAdmin (as root) when the plugin is installed or updated: owners, modes, data folder, cron entry.
DIR=$(cd "$(dirname "$0")/.." && pwd)
cd "$DIR" || exit 1
# DirectAdmin names the plugin's folder after the uploaded file: the package has to be uploaded as autoinstallssl.tar.gz
if [ "$(basename "$DIR")" != autoinstallssl ]; then
  echo "Please upload the package as autoinstallssl.tar.gz (it was installed as $(basename "$DIR")). Remove this entry and install again."
  exit 1
fi

# AutoInstall SSL 2.0 had the same ID, so this version is installed in its place (DirectAdmin unpacks the package over
# 2.0's folder). 2.0 left its folders writable by every user of the server, so nothing found there is trusted: the
# folders are closed first, a data folder that is not root's own goes (2.0 had none), and of 2.0 only its mode
# setting (admin/config.json: live or test, read as text by the page that moves its orders) is kept. Only 2.0 has
# that file, so this happens once.
find . -type d ! -path './data' ! -path './data/*' -exec chmod 0755 {} \;
# data/ is root's. diradmin may own it when an earlier install stopped half way or DirectAdmin gave the whole folder
# to diradmin: then it is kept (given back to root below). Any other owner, a link or a file: not the plugin's, removed.
if [ -L data ] || { [ -e data ] && [ ! -d data ]; }; then
  rm -f data
elif [ -d data ]; then
  case "$(stat -c %U data 2>/dev/null)" in root|diradmin) ;; *) rm -rf data ;; esac
fi
if [ -e admin/config.json ] || [ -L admin/config.json ] || [ -e user/validatetoken.html ]; then
  mkdir -p data/earlier-2.0
  chmod 0700 data/earlier-2.0
  if [ -f admin/config.json ] && [ ! -L admin/config.json ]; then
    head -c 1024 admin/config.json > data/earlier-2.0/config.json
  fi
  echo "AutoInstall SSL 2.0 was replaced by this version. Its orders can be moved on the administrator page."
fi
# Every file that is not part of this package goes (2.0's pages, or files a former version of this plugin had):
# nothing of them may stay reachable. files.list is written by the build; data/ is the plugin's own and stays.
if [ -s files.list ]; then
  find . -path ./data -prune -o \( -type f -o -type l \) -print | sed 's|^\./||' | while IFS= read -r f; do
    grep -qxF -- "$f" files.list || rm -f -- "$f"
  done
  find . -depth -mindepth 1 -type d -empty ! -path './data' ! -path './data/*' -exec rmdir {} \; 2>/dev/null
fi

# The plugin's ID was sslplugin up to 0.15.x and sslautomation up to 0.17.x. An installed entry under one of those
# IDs is taken over once: its settings, API credentials, logo and run history move here, its background job
# and sudo rule go, and its folder is removed (so its hooks stop and DirectAdmin drops the old entry). The customers'
# certificate lists and keys (~/.sslplugin) stay where they are and work with every ID.
for ID in sslautomation sslplugin; do
  OLD=/usr/local/directadmin/plugins/$ID
  if [ -d "$OLD" ] && [ "$OLD" != "$DIR" ] && [ -f "$OLD/plugin.conf" ]; then
    if [ -d "$OLD/data" ] && [ ! -f data/config.json ]; then
      mkdir -p data
      cp -a "$OLD/data/." data/
      rm -f data/scheduler.lock
    fi
    rm -f "/etc/cron.d/$ID" "/etc/sudoers.d/$ID"
    rm -rf "/var/lib/$ID-update" "$OLD"
    echo "The earlier entry of this plugin ($ID) was replaced: its settings were taken over and it was removed."
  fi
done

# everything but data/ (root's, below): a stop in between never leaves data/ to diradmin
find "$DIR" -path "$DIR/data" -prune -o -exec chown -h diradmin:diradmin {} +
find "$DIR" -path "$DIR/data" -prune -o -type d -exec chmod 0755 {} +
find "$DIR" -path "$DIR/data" -prune -o -type f -exec chmod 0644 {} +
chmod 0755 user/*.html user/*.raw reseller/*.html admin/*.html admin/*.raw hooks/*.sh scripts/*.sh

# data/ is root's alone (it may be diradmin's, see above): config.json is read by the user pages (0644),
# so are the logo (logo-*) and the server certificate's setting (hostname.json), 0644; everything else (index.json, job.log, the scheduler's lock) only by root (0600). data/resellers/<reseller>.json
# belong to their reseller (the reseller page runs as the reseller): owner kept, the scheduler sets it.
mkdir -p data/resellers
chown -R root:root data
chmod 0755 data
chmod 0711 data/resellers
# the TSS relay's own records and the reseller API credentials (credentials.json): root only
mkdir -p data/relay
chmod 0700 data/relay
find data -type f ! -path 'data/config.json' ! -name 'logo-*' ! -name hostname.json -exec chmod 0600 {} \;
find data -maxdepth 1 -type f \( -name 'logo-*' -o -name hostname.json \) -exec chmod 0644 {} \;
for f in data/resellers/*.json; do
  [ -f "$f" ] || continue
  r=$(basename "$f" .json)
  case "$r" in ''|*[!a-z0-9]*) rm -f "$f" ;; *) id -u "$r" >/dev/null 2>&1 && chown "$r" "$f" || rm -f "$f" ;; esac
done
# first install: live orders, or test orders when AutoInstall SSL 2.0 was set to its test mode (its orders are there)
if [ ! -f data/config.json ]; then
  if grep -qiE '"apiMode"[[:space:]]*:[[:space:]]*"TEST"' data/earlier-2.0/config.json 2>/dev/null; then
    printf '{"environment":"sandbox"}\n' > data/config.json
    echo "AutoInstall SSL 2.0 was in test mode, so this version starts in test mode too (Settings)."
  else
    printf '{"environment":"production"}\n' > data/config.json
  fi
fi
chown root:root data/config.json
chmod 0644 data/config.json

# the background job: every five minutes, plus a daily look whether the websites still exist, plus a daily look
# for a new signed version (at a time of its own on each server, so the update server is not asked all at once)
UM=$(awk 'BEGIN { srand(); print int(rand() * 60) }'); UH=$(awk 'BEGIN { srand(); print int(rand() * 6) + 1 }')
cat > /etc/cron.d/autoinstallssl <<CRON
# AutoInstall SSL for DirectAdmin: background runs (as each user, started by root)
*/5 * * * * root /usr/local/bin/php -n $DIR/bin/scheduler.php >/dev/null 2>&1
37 4 * * * root /usr/local/bin/php -n $DIR/bin/scheduler.php --sites >/dev/null 2>&1
$UM $UH * * * root /usr/local/bin/php -n $DIR/bin/update.php check --auto >/dev/null 2>&1
CRON
chmod 0644 /etc/cron.d/autoinstallssl

# the TSS relay (DA-26): every user may run exactly this one command as root, nothing else; the relay takes the user
# from sudo and checks each request (see bin/relay.php). Put in place only when visudo accepts it.
if [ -x /usr/bin/sudo ] && [ -d /etc/sudoers.d ]; then
  RULE=$(mktemp)
  cat > "$RULE" <<SUDO
# AutoInstall SSL for DirectAdmin: users' pages and background runs hand calls for TheSSLStore tokens to the
# root relay, which holds the hosting provider's API credentials. Exactly this command, without other arguments.
Cmnd_Alias AUTOINSTALLSSL_RELAY = /usr/local/bin/php -n /usr/local/directadmin/plugins/autoinstallssl/bin/relay.php
Defaults!AUTOINSTALLSSL_RELAY !requiretty
ALL ALL=(root) NOPASSWD: AUTOINSTALLSSL_RELAY
SUDO
  if visudo -cqf "$RULE" >/dev/null 2>&1; then
    install -m 0440 -o root -g root "$RULE" /etc/sudoers.d/autoinstallssl
  else
    echo "WARNING: the sudo rule for TheSSLStore tokens was not accepted by visudo; those tokens will not work."
  fi
  rm -f "$RULE"
else
  echo "WARNING: sudo is not installed; tokens of TheSSLStore will not work until it is (then install the plugin again)."
fi

# DirectAdmin 1.712 or later: ACME settings per domain with EAB (1.711) and the domain_tls_cert_save_post hook (1.712)
DAV=$(/usr/local/directadmin/directadmin version 2>/dev/null | awk '{print $2; exit}')
if [ -n "$DAV" ] && [ "$(printf '%s\n%s\n' "$DAV" 1.712 | sort -t. -k1,1n -k2,2n | head -n1)" != 1.712 ]; then
  echo "WARNING: DirectAdmin $DAV is older than 1.712, which this plugin needs. Please update DirectAdmin."
fi
# the package says installed=no; DirectAdmin's plugin manager API leaves it so after a successful install
sed -i 's/^installed=no$/installed=yes/' "$DIR/plugin.conf"
echo "Plugin Installed!"
exit 0
