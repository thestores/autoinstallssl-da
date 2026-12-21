<p align="center">
  <img src="assets/autoinstall-ssl-directadmin.png" alt="AutoInstall SSL for DirectAdmin" width="460">
</p>

<p align="center"><b>Paid SSL certificates in DirectAdmin, set up by pasting one token.</b></p>

<p align="center">Works with certificates from</p>
<p align="center">
  <a href="https://www.thesslstore.com/"><img src="assets/thesslstore.png" alt="The SSL Store" height="52"></a>
  &nbsp;&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;
  <a href="https://www.gogetssl.com/"><img src="assets/gogetssl.png" alt="GoGetSSL" height="52"></a>
</p>

AutoInstall SSL is a DirectAdmin plugin for hosting providers who sell SSL certificates through a **TheSSLStore** or
**GoGetSSL** partner account (or both). The customer pastes a certificate token in DirectAdmin and picks the website;
the plugin creates the key, places the order, proves the domain, installs the certificate and replaces it before it
ends.

- **Sell SSL without support work:** no CSR, key or certificate is copied by hand.
- **Your brand:** your name or logo, colour, support and renewal links on the customer pages.
- **Safe:** keys never leave the customer's account, and updates are signed.
- **Runs by itself:** a background job carries every order on, and customers get an e-mail when something needs them.
- **More than websites:** the server's own host name can get a certificate from a token, and customers can connect
  an ACME subscription.

**Latest release:** [download](https://github.com/thestores/autoinstallssl-da/releases/latest) ·
**Requires:** DirectAdmin 1.712 or later · **Continues:** AutoInstall SSL 2.0 (installs over it; its orders are moved from the administrator page)

![The customer's certificate list in DirectAdmin](assets/user-certificates.jpg)
*The customer's page in DirectAdmin: what needs attention first, then every certificate with its state.*

## Documentation

- [Wiki](https://github.com/thestores/autoinstallssl-da/wiki): quick start, settings, customer pages, troubleshooting, with screenshots.
- [Quick Start](https://github.com/thestores/autoinstallssl-da/wiki/Quick-Start): install and issue a first certificate.
- [Updating from 2.0](https://github.com/thestores/autoinstallssl-da/wiki/Updating-from-2.0): for servers that run AutoInstall SSL 2.0.
- [Administrator guide](docs/admin-guide.md), [User guide](docs/user-guide.md), [Release notes](release_notes.txt).
- [Developer notes](docs/development.md): how the plugin is built.

## Install

Download `autoinstallssl.tar.gz` from the
[latest release](https://github.com/thestores/autoinstallssl-da/releases/latest/download/autoinstallssl.tar.gz). In
DirectAdmin at administrator level open **Plugin Manager > Add plugin** and upload the file under exactly that name.
Details: [Installation](https://github.com/thestores/autoinstallssl-da/wiki/Installation).

## Support

Check [Troubleshooting](https://github.com/thestores/autoinstallssl-da/wiki/Troubleshooting) first. Hosting providers
then contact the support of the partner account they sell from: TheSSLStore or GoGetSSL.
