#!/bin/sh
# Run by DirectAdmin (as root) when the plugin is removed. Certificates stay installed on the websites; the
# users' certificate lists and keys (~/.sslplugin) are left in their home folders.
rm -f /etc/cron.d/sslautomation
rm -rf /var/lib/sslautomation-update
rm -f /etc/sudoers.d/sslautomation
echo "Plugin Un-Installed!"
exit 0
