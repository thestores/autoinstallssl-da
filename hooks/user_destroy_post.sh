#!/bin/sh
# DirectAdmin event user_destroy_post (run as root): the user was removed: taken out of the overview.
# Only queues it (bin/event.php) in the background and returns at once, so DirectAdmin's own action is never held
# up or failed by the plugin; however many events come at once, the user gets one run.
U="$username"
case "$U" in ''|*[!a-z0-9]*) exit 0 ;; esac
setsid /usr/local/bin/php -n /usr/local/directadmin/plugins/autoinstallssl/bin/event.php gone "$U" </dev/null >/dev/null 2>&1 &
exit 0
