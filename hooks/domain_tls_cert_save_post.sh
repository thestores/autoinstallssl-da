#!/bin/sh
# DirectAdmin event domain_tls_cert_save_post (run as root): a certificate was saved for one slot (by the plugin, by DirectAdmin's own ACME or by hand): that slot is compared with the plugin's certificate.
# Only queues it (bin/event.php) in the background and returns at once, so DirectAdmin's own action is never held
# up or failed by the plugin; however many events come at once, the user gets one run.
U="$username"
case "$U" in ''|*[!a-z0-9]*) exit 0 ;; esac
[ -d /home/"$U"/.sslplugin ] || exit 0
SLOT=$(printf '%s' "$cert_id" | tr 'A-Z' 'a-z')
case "$SLOT" in ''|-*|*[!a-z0-9.-]*) SLOT="" ;; esac
setsid /usr/local/bin/php -n /usr/local/directadmin/plugins/autoinstallssl/bin/event.php cert "$U" "$SLOT" </dev/null >/dev/null 2>&1 &
exit 0
