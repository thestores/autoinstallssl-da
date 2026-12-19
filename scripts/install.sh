#!/bin/sh
# Run by DirectAdmin (as root) when the plugin is installed or updated: owners, modes, data folder, cron entry.
DIR=$(cd "$(dirname "$0")/.." && pwd)
cd "$DIR" || exit 1
# DirectAdmin names the plugin's folder after the uploaded file: the package has to be uploaded as sslplugin.tar.gz
if [ "$(basename "$DIR")" != sslplugin ]; then
  echo "Please upload the package as sslplugin.tar.gz (it was installed as $(basename "$DIR")). Remove this entry and install again."
  exit 1
fi

chown -R diradmin:diradmin "$DIR"
find "$DIR" -type d -exec chmod 0755 {} \;
find "$DIR" -type f -exec chmod 0644 {} \;
chmod 0755 user/*.html user/*.raw reseller/*.html admin/*.html hooks/*.sh scripts/*.sh

# data/ is root's alone (the chown above gave it to diradmin): config.json is read by the user pages (0644),
# so are the logo (logo-*) and the server certificate's setting (hostname.json), 0644; everything else (index.json, job.log, the scheduler's lock) only by root (0600). data/resellers/<reseller>.json
# belong to their reseller (the reseller page runs as the reseller): owner kept, the scheduler sets it.
mkdir -p data/resellers
chown -R root:root data
chmod 0755 data
chmod 0711 data/resellers
# the TSS relay's own records and the reseller API credentials (credentials.json): root only
mkdir -p data/relay
chmod 0700 data/relay
find data -type f ! -name config.json ! -name 'logo-*' ! -name hostname.json -exec chmod 0600 {} \;
for f in data/resellers/*.json; do
  [ -f "$f" ] || continue
  r=$(basename "$f" .json)
  case "$r" in ''|*[!a-z0-9]*) rm -f "$f" ;; *) id -u "$r" >/dev/null 2>&1 && chown "$r" "$f" || rm -f "$f" ;; esac
done
[ -f data/config.json ] || printf '{"environment":"production"}\n' > data/config.json
chown root:root data/config.json
chmod 0644 data/config.json

# the background job: every ten minutes, plus a daily look whether the websites still exist, plus a daily look
# for a new signed version (at a time of its own on each server, so the update server is not asked all at once)
UM=$(awk 'BEGIN { srand(); print int(rand() * 60) }'); UH=$(awk 'BEGIN { srand(); print int(rand() * 6) + 1 }')
cat > /etc/cron.d/sslplugin <<CRON
# SSL Certificates plugin for DirectAdmin: background runs (as each user, started by root)
*/10 * * * * root /usr/local/bin/php -n $DIR/bin/scheduler.php >/dev/null 2>&1
37 4 * * * root /usr/local/bin/php -n $DIR/bin/scheduler.php --sites >/dev/null 2>&1
$UM $UH * * * root /usr/local/bin/php -n $DIR/bin/update.php check --auto >/dev/null 2>&1
CRON
chmod 0644 /etc/cron.d/sslplugin

# the TSS relay (DA-26): every user may run exactly this one command as root, nothing else; the relay takes the user
# from sudo and checks each request (see bin/relay.php). Put in place only when visudo accepts it.
if [ -x /usr/bin/sudo ] && [ -d /etc/sudoers.d ]; then
  RULE=$(mktemp)
  cat > "$RULE" <<SUDO
# SSL Certificates plugin for DirectAdmin: users' pages and background runs hand calls for TheSSLStore tokens to the
# root relay, which holds the hosting provider's API credentials. Exactly this command, without other arguments.
Cmnd_Alias SSLPLUGIN_RELAY = /usr/local/bin/php -n /usr/local/directadmin/plugins/sslplugin/bin/relay.php
Defaults!SSLPLUGIN_RELAY !requiretty
ALL ALL=(root) NOPASSWD: SSLPLUGIN_RELAY
SUDO
  if visudo -cqf "$RULE" >/dev/null 2>&1; then
    install -m 0440 -o root -g root "$RULE" /etc/sudoers.d/sslplugin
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
echo "Plugin Installed!"
exit 0
