#!/bin/sh
# Run by DirectAdmin (as root) after an update, or by hand after the package was unpacked over the plugin's folder
# (the way onto a server that has AutoInstall SSL 2.0): the same as a fresh install, settings are kept.
DIR=/usr/local/directadmin/plugins/autoinstallssl
/bin/sh "$DIR/scripts/install.sh" || exit 1
exit 0
