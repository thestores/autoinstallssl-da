# AutoInstall SSL for DirectAdmin: administrator guide

The plugin lets your customers install and keep SSL certificates from **TheSSLStore** and **GoGetSSL** on their
websites by themselves. A customer buys a certificate from you or from us, gets a **token**, and pastes it into
**AutoInstall SSL** in DirectAdmin. From then on, the plugin does the rest: it proves that the domain belongs to the
customer, installs the certificate, replaces it when it is reissued or renewed, and sends alerts.

> Development version (0.x): not for production servers yet.

## Requirements

- DirectAdmin 1.712 or later with the Evolution skin (tested on 1.716 and 1.717). 1.711 brought ACME settings with EAB keys per domain and 1.712 the hook that reports certificate changes; the install warns and the overview says so on an older version.
- Any web server CustomBuild sets up: Apache, nginx + Apache, nginx or OpenLiteSpeed (all four tested on 1.716;
  LiteSpeed Enterprise not tested yet).
- DirectAdmin's own PHP at `/usr/local/bin/php` (CustomBuild); the plugin uses no PHP extensions beyond the defaults.
- Outgoing HTTPS from the server, so the plugin can reach the certificate service.
- A working mail system on the server, if you want customers to get alerts.
- `sudo` (`/usr/bin/sudo`), for TheSSLStore tokens only (see *TheSSLStore API credentials*).

## Install

1. Download the package `autoinstallssl.tar.gz` from the releases of
   <https://github.com/thestores/autoinstallssl-da> (the newest one:
   `https://github.com/thestores/autoinstallssl-da/releases/latest/download/autoinstallssl.tar.gz`).
2. In DirectAdmin at administrator level open **Plugin Manager → Add plugin** and upload the file.
   The file **must be named `autoinstallssl.tar.gz`**: DirectAdmin names the plugin's folder after the file, and the
   plugin refuses to install under any other name.
3. Make sure the plugin is **active**.

### Updating from AutoInstall SSL 2.0

Version 4 is the next version of AutoInstall SSL 2.0: the same name and ID (`autoinstallssl`). DirectAdmin's Plugin
Manager does not accept an upload over an installed plugin, so the update is done by putting the new files on the
server. As root:

    cd /root
    wget https://github.com/thestores/autoinstallssl-da/releases/latest/download/autoinstallssl.tar.gz
    tar -xzf autoinstallssl.tar.gz -C /usr/local/directadmin/plugins/autoinstallssl
    sh /usr/local/directadmin/plugins/autoinstallssl/scripts/update.sh

The last command removes every file of 2.0, closes its folders (2.0 left them writable by every user of the server),
keeps its mode (live or test) and sets up the background job. Nothing on any website changes. Then open the plugin at
administrator level and continue with *Moving from AutoInstall SSL 2.0* below.

Without shell access: delete AutoInstall SSL 2.0 in the Plugin Manager, then add `autoinstallssl.tar.gz` as in
*Install*. The keys 2.0 left in the customers' home folders stay, so its unfinished orders can still be moved; only
2.0's mode setting is lost (set it again in Settings).

Later versions arrive by themselves: see *Updates*.

**A development version on the server.** Up to 0.15.x the plugin was installed as `sslplugin`, up to 0.17.x as
`sslautomation`. Installing `autoinstallssl.tar.gz` on such a server takes it over by itself: settings, TheSSLStore
API credentials, logo and run history move to the new entry, the old entry, its background job and sudo rule are
removed, and the customers keep their certificates and keys (`~/.sslplugin` stays as it is). The old entry cannot
update itself to the new one; upload the new package once.

The install adds a background job (`/etc/cron.d/autoinstallssl`) that runs every ten minutes. It moves orders on,
installs issued certificates, renews and replaces them, and sends alerts. Customers don't need to keep the page
open.

### Update

The plugin updates itself from version 0.11.0 on. It looks for a new version once a day (a line in
`/etc/cron.d/autoinstallssl`, at a time of its own on each server). A new version is shown on the administrator page and
on its *Updates* page with what is new; *Install* there starts the update in the background (it takes a few
seconds, the customer pages keep working). With *Install new versions automatically* (Settings) the daily look
installs it by itself.

Before anything changes, the plugin checks:

- the publisher's signature on the release description (the plugin carries the public keys);
- that the release is for the DirectAdmin plugin and newer than the installed version (never the same or an older
  one);
- the size and checksum of the downloaded package, and every file in it against the signed list (a file too many,
  a missing or changed one, or a link stops the update).

The installed version is then kept as a copy (`/var/lib/autoinstallssl-update/`, root only), the new files are put in
place, the plugin's own update script runs and the new version must start and report its version. If it does not,
the kept copy is put back by itself and that version is not installed automatically again. *Go back to version X*
on the Updates page does the same by hand, one step back only. Settings, the overview and the customers'
certificates and keys are not touched by an update or by going back.

The check reaches `https://ggssl.com/cdn/releases/directadmin-unified/` and sends nothing about the server. It
works with DirectAdmin's own PHP (sodium checks the signature). The same can be done on the command line as root:
`/usr/local/bin/php -n /usr/local/directadmin/plugins/autoinstallssl/bin/update.php status | check | install | rollback`.

Uploading a new `autoinstallssl.tar.gz` in the Plugin Manager still works too (and is the way from a version before
0.11.0). Your settings, the overview and every customer's certificates and keys are kept. DirectAdmin's own
"update URL" stays empty on purpose: it would install a package without any check.

### Remove

Removing the plugin deletes the background job. Certificates stay installed on the websites, and each customer's
list and keys stay in their home folder (`~/.sslplugin`), so installing the plugin again picks everything up.

## Where to find it

| Level | Menu | What it shows |
|---|---|---|
| Administrator | Extra Features → AutoInstall SSL | every customer's certificates, the server certificate, settings, log |
| Reseller | Extra Features → AutoInstall SSL | the certificates of the reseller's customers and of the reseller's own account (read only) |
| User | Extra Features → AutoInstall SSL | the customer's own certificates: add a token, follow the order, download, reissue, renew |

## Administrator page

- **Overview:** every certificate on the server, with its customer, status, expiry date and last check. The
  numbers at the top count the certificates that are active, in progress, need attention, end within 30 days and
  have orders to renew.
- **Check all customers now:** starts a background run at once instead of waiting up to ten minutes.
- **Add or manage certificates:** opens the customer pages. To work on a customer's certificate, log in as that
  customer.
- **Log:** what the background runs did lately.

### Server certificate

The server's host name (the DirectAdmin panel on port 2222, and the mail and FTP servers) can have a certificate
from a token too:

1. On the administrator page, click **Order it from my account** in the **Server certificate** card.
2. Switch to your user level and open **AutoInstall SSL**. The host name now shows up among your websites.
3. Add the token and pick the host name. The plugin proves it with a file in the server's default website
   (`/var/www/html`), installs it and renews it like any website.

When the plugin installs the certificate, DirectAdmin's own automatic certificate for the host name is switched
off, so it doesn't replace the plugin's. When the order ends, DirectAdmin's automatic certificate is switched back
on, but only if it had been set up before. **Stop ordering it from an account** takes the host name away from that
account; the certificate in place stays, and DirectAdmin's automatic certificate is switched back on if it had been
set up before (it then replaces the certificate when that is due). If it never was, the page says so with the date
the certificate ends: set it up under Server Manager > SSL Certificates, or order the certificate here again.

## TheSSLStore API credentials

TheSSLStore certificate tokens (54 characters) no longer work on their own: every call for such a token is made by
this server with your TheSSLStore reseller **Partner Code** and **API key** (from the API settings of your reseller
account). Enter them in *Settings → TheSSLStore API credentials*: one pair for live certificates and, if you use Test
mode, one for the test environment. *Save and try the credentials* tries each pair at once. GoGetSSL tokens
(64 characters) need nothing here.

- The key is stored for root only (`data/credentials.json`, mode 0600), is never shown again and never reaches a
  user. Leave the key field empty to keep the saved key.
- A user's page and background run never call the certificate service with your credentials themselves. They hand
  each call to the plugin's root relay (`bin/relay.php`) through `sudo`: the install adds
  `/etc/sudoers.d/autoinstallssl`, which lets every user run exactly `/usr/local/bin/php -n .../bin/relay.php` as root
  and nothing else (checked with `visudo` before it is put in place, removed with the plugin). sudo tells the relay
  which user asked. The relay first checks that the customer's token belongs to the order, allows only the plugin's
  own calls on that one order, takes your cost out of every answer, and blocks a user for the rest of the hour after
  30 wrong tokens. It is the same relay the cPanel and Plesk plugins use.
- Without credentials, customers with such a token are told that you have not finished the setup yet; nothing is
  lost and everything is tried again once the credentials are saved. The administrator overview shows a notice
  while the credentials for the current mode (live or test) are missing.
- With the credentials the server also reads your TheSSLStore product list once a day (`data/relay/`, root only),
  so the order form knows each product's rules. Prices are not kept and never reach a user.
- Without sudo on the server the install says so; TheSSLStore tokens then wait until sudo is installed and the
  plugin is installed again.

## Moving from AutoInstall SSL 2.0

The earlier version, *AutoInstall SSL* 2.0 for DirectAdmin, kept no list of orders and no tokens. This version
takes its place (same ID). What it leaves behind is the private key of each order it sent but did not install yet, as
`~/.keys/<TheSSLStore order number>.key` in the customer's home folder. While such keys exist, the administrator
overview says so, with a link to *Orders of AutoInstall SSL 2.0* (`?page=move`).

- **Move** (one user) or **Move all** (up to 15 orders at a time) reads each order's token from the order itself
  with your TheSSLStore API credentials (save them in Settings first; orders are read in the plugin's current
  mode, live or test) and puts it on that customer's list, with the same checks as a token the customer adds.
- The plugin then finishes the order as usual (validation, install). When the certificate is issued it finds the
  key in `~/.keys` and keeps a copy in its own key folder. Nothing is reissued and the customer is not asked for
  anything.
- An order of another reseller account, or of the other mode, is not found; the table says so, and the customer
  can still add the token on the AutoInstall SSL page.
- Certificates 2.0 has already installed leave no file behind. The customer adds the order's token on the
  AutoInstall SSL page; the plugin takes the installed certificate's key from DirectAdmin and goes on from there.
- Root only lists the file names; keys are read by the customer's own background run. Tokens are never shown or
  logged. 2.0 itself is gone once this version is installed; its keys stay in the customers'
  home folders.

## ACME subscriptions

Customers who bought an ACME subscription (the server address and EAB keys their seller shows) connect it
themselves under *AutoInstall SSL → ACME subscription*. The plugin checks the keys with the certificate authority
(and shows its terms), then writes the subscription into DirectAdmin's own ACME settings of each of the customer's
domains (provider + EAB, as on DirectAdmin's SSL page) and asks DirectAdmin for the certificates. DirectAdmin proves,
issues and renews them as root, like Let's Encrypt.

- Why not the plugin's own ACME client, as on cPanel: DirectAdmin answers `/.well-known/acme-challenge` of every
  website from one root folder (`/var/www/html`), so a customer cannot place an http-01 proof, and a customer who
  could would be able to prove other customers' domains.
- DirectAdmin keeps a valid certificate until its renewal (65 % of its life), so a domain that has one switches then.
- One provider per DirectAdmin domain: subdomains and pointers follow it. mail/ftp/pop/smtp go on the domain's skip
  list while the subscription is used, so a name the subscription lacks does not fail the whole order.
- Removing the subscription, or switching a domain off, puts back the domain's earlier settings.
- Only DirectAdmin's known ACME servers work (Sectigo DV/OV/EV, DigiCert, GlobalSign, Google, SSL.com, Actalis,
  ZeroSSL); GoGetSSL and TheSSLStore subscriptions use Sectigo and DigiCert.
- The overview shows these domains with the others. Nothing is needed from you.

## Languages

The customer pages and alert e-mails follow each user's DirectAdmin language (`language=` in the user's settings).
English and French are included; any other language shows English. The administrator and reseller pages are in
English.

## Settings

| Setting | What it does |
|---|---|
| Name shown above the pages | Your company name above the customer pages. Also used in the names of the certificate entries the plugin creates. |
| Logo | PNG, JPG or WebP (no SVG), shown instead of the name. It is made logo-sized for you. |
| Accent colour | The colour of buttons and links. |
| Support page | Where a customer goes when something needs your help. |
| Renewal page | Where a customer buys the next period of a certificate, for example your client area. |
| Alert e-mails | Mails to the customer when an order ends soon, validation waits for more than a day, an install or replacement keeps failing, or a certificate is about to expire. Each one is sent once. |
| Send a copy to | Your own address, so you see what your customers are told. |
| Install new versions automatically | Off by default: a new version is only shown, you install it on the Updates page. |
| Test mode | Tokens are checked against the test environment. Test certificates are not trusted by browsers: keep it off on a server with real customers. |

Alert mails are sent through the server's own mail system, from the address of the customer's reseller (or of
the administrator who created the account), with your name from the settings and no seller name.

## How it works with DirectAdmin

- **Installing:** certificates go in through DirectAdmin's own TLS settings, one entry per website (domain,
  subdomain or domain pointer). The plugin puts the entry on DirectAdmin's Let's Encrypt skip list, so DirectAdmin
  doesn't replace it.
- **Mail:** on multi-name orders customers can add `mail.<domain>`. DirectAdmin's mail server then uses the
  certificate for that name by itself.
- **Proof:** the plugin places a validation file on the website. If the website can't serve one, or the customer
  asks for DNS, it adds a DNS record instead. When the DNS is hosted elsewhere, the customer adds the record by hand.
- **When a certificate is no longer needed** (the order ended, the certificate was removed, or a renewal went to
  other websites), the plugin hands the website back to DirectAdmin's own certificates.
- **When someone else installs a certificate** on a website while the plugin's order is live, the plugin notices
  within minutes and puts its own back. The customer can choose to keep the other one instead.
- **Removed users, domains and pointers** are noticed through DirectAdmin's events and taken out of the
  overview.

## Security

- All certificate work runs as the customer, never as root. Private keys stay in the customer's home folder
  (`~/.sslplugin`, readable only by the customer).
- The one exception is the TheSSLStore relay, a single root command every user may run through sudo; it keeps your
  API credentials away from the users and checks every request (see *TheSSLStore API credentials*).
- Root only runs the background job's schedule. For each customer it asks DirectAdmin for a short-lived login
  key, which is never written to disk.
- Every form is tied to the DirectAdmin session.
- Updates are installed only with a valid publisher signature, never an older or the same version again, and the
  previous version is kept to go back to (see *Update*).

## Troubleshooting

| What you see | What to do |
|---|---|
| "The scheduled task is missing" | Install the same version again; it puts `/etc/cron.d/autoinstallssl` back. |
| "The background job has not finished a run for over an hour" | Check the **Log** page and `/etc/cron.d/autoinstallssl`. |
| An order waits on "A test file … could not be seen from outside" | The domain points to another server, or something in front of the website (redirect, firewall, proxy) hides the file. For a domain added a moment ago, wait a few minutes: DirectAdmin reloads the web server for it about a minute later (nginx and OpenLiteSpeed take longer). |
| "Please upload the package as autoinstallssl.tar.gz" | Remove the entry and upload the file again under exactly that name. |
| A certificate needs attention | Open the customer's certificate (log in as the customer); the page says what is wrong and what to do. |
