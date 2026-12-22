<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\Acme\AcmeSettings;
use SslPlugin\Config;
use SslPlugin\I18n\Lang;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Panel\WebLook;
use SslPlugin\Store\AccountStore;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Store\ServerId;
use SslPlugin\View\View;
use SslPlugin\Web\App;
use SslPlugin\Web\FormGuard;

/**
 * The user side's two page files share this: user/index.html (the page inside DirectAdmin's frame) and
 * user/index.raw (where the forms post to: it sends a certificate file, or sends the browser back to index.html after
 * a form, see PostRedirect; DirectAdmin puts no frame around a .raw file and takes the HTTP headers from what it
 * prints). Both run as the logged-in user with the request in the environment.
 */
final class UserPage
{
    public const PAGE = 'index.html';
    public const RAW  = 'index.raw';

    public readonly string $core;
    public readonly Config $config;
    public readonly FormGuard $guard;
    public readonly View $view;
    public readonly string $method;
    /** @var array<string,mixed> */
    public readonly array $query;
    /** @var array<string,mixed> */
    public readonly array $post;

    private ?App $app = null;

    public function __construct()
    {
        // the user's language in DirectAdmin (English where the plugin has no translation); before boot(), which
        // sets texts in it
        \SslPlugin\I18n\Lang::use((string)getenv('LANGUAGE'));
        Plugin::boot();
        $this->core   = dirname(__DIR__, 2);
        $this->config = Config::load(Plugin::CONFIG);
        // forms are tied to this login session: DirectAdmin's session key is known only to this session
        $this->guard  = new FormGuard((string)getenv('SESSION_KEY'), (string)getenv('USERNAME'));
        $this->view   = new View($this->core . '/templates', ['self' => self::PAGE, 'guard' => $this->guard]);
        [$method, $query, $post] = Plugin::request();
        $this->method = $method;
        $this->query  = $query;
        $this->post   = $post;
    }

    /** @throws \RuntimeException when run as root */
    public function app(): App
    {
        if ($this->app !== null) {
            return $this->app;
        }
        if (posix_geteuid() === 0) {
            throw new \RuntimeException('The user page never runs as root.');
        }
        $account = posix_getpwuid(posix_geteuid());
        $home    = (string)($account['dir'] ?? '');
        $store   = $this->store = new AccountStore($home, ServerId::current());
        $panel   = new Panel(Api::fromPage(), $home, $store->directory());
        $this->app = new App($store, new Client(new CurlTransport(), $this->config->environment(), (new ActivityLog($store->directory()))->gateway(...), Plugin::broker()), $this->config, $this->guard, $this->view, $panel, WebLook::fetch(...));
        $this->app->offersDownloads = true; // the download forms post to index.raw, see pointDownloads()
        // the account's own ACME subscription: the list links to ?page=acme, which acmePage() answers (not the core)
        $this->app->acme            = $panel->acme()->issuer;
        $this->panel = $panel;

        return $this->app;
    }

    private ?Panel $panel = null;
    private ?AccountStore $store = null;

    /** The page for this request: the core's, except the ACME subscription page (acmePage). */
    public function handle(): string
    {
        $app   = $this->app();
        $query = PostRedirect::query($this->query);
        if (($query['page'] ?? '') === 'acme') {
            return $this->acmePage();
        }

        return $app->handle($this->method, $query, $this->post());
    }

    /** index.html: the page a form produced a moment ago (index.raw sent the browser here); null otherwise. */
    public function shown(): ?string
    {
        $this->app();

        return PostRedirect::forSession($this->store->directory())->shown($this->method, $this->query);
    }

    /**
     * index.raw, after a form: the HTTP answer that sends the browser to index.html, where the page is shown once;
     * null when the page cannot be kept (it is then shown directly).
     */
    public function redirect(string $content): ?string
    {
        $this->app();
        try {
            // the kept page lies in the plugin's folder in the user's home, which a first form may still have to make
            $this->store->prepare();
        } catch (\Throwable) {
            return null;
        }

        return PostRedirect::forSession($this->store->directory())->answer($content, $this->query);
    }

    /** Where the page's forms post to: index.raw (downloads, and every form that changes something). */
    public static function forms(string $html): string
    {
        return PostRedirect::pointForms(self::pointDownloads($html));
    }

    /**
     * The account's own ACME subscription, with the core's page: the core's ACME client registers the account with
     * the subscription (terms, wrong keys), DirectAdmin's own ACME then issues per domain (AcmeSubscription).
     */
    private function acmePage(): string
    {
        $acme   = $this->panel->acme();
        $issuer = $acme->issuer;
        $post   = $this->post;
        $saved  = $issuer->settings();
        $values = ['directory' => $saved?->directory ?? '', 'kid' => $saved?->kid ?? ''];
        $errors = [];
        $terms  = '';
        $flash  = null;
        $do     = is_string($post['do'] ?? null) ? $post['do'] : '';
        $isPost = strtoupper($this->method) === 'POST';
        try {
            if ($isPost && !$this->guard->accepts('acme', $this->method, $post)) {
                $flash = ['title' => Lang::t('Nothing was changed'), 'text' => Lang::t('The page was open for too long. Please try again.'), 'tone' => 'warning'];
            } elseif ($isPost && $do === 'remove') {
                $acme->disconnect();
                $saved  = null;
                $values = ['directory' => '', 'kid' => ''];
                $flash  = ['title' => Lang::t('ACME subscription removed'), 'text' => Lang::t('No new certificates come from it. The certificates already on your websites stay until they end.'), 'tone' => 'success'];
            } elseif ($isPost && $do === 'site') {
                $website = is_string($post['website'] ?? null) ? strtolower($post['website']) : '';
                if (in_array($website, array_column($acme->rows($this->store->read()), 'website'), true)) {
                    $acme->setOn($website, ($post['on'] ?? '') === '1', $this->store->read());
                    $flash = ['title' => Lang::t('Saved'), 'text' => ($post['on'] ?? '') === '1' ? Lang::t('{website} gets its certificate from the subscription.', ['website' => $website]) : Lang::t('{website} is left out of the subscription.', ['website' => $website]), 'tone' => 'success'];
                }
            } elseif ($isPost && $do === 'connect') {
                $values = ['directory' => trim(is_string($post['directory'] ?? null) ? $post['directory'] : ''), 'kid' => trim(is_string($post['kid'] ?? null) ? $post['kid'] : '')];
                $hmac   = AcmeSettings::normaliseHmac(is_string($post['hmac'] ?? null) ? $post['hmac'] : '');
                if ($hmac === '' && $saved !== null && $saved->directory === $values['directory'] && $saved->kid === $values['kid']) {
                    $hmac = $saved->hmacKey();
                }
                if (AcmeSettings::directoryError($values['directory']) !== null) {
                    $errors['directory'] = Lang::t('Please enter the ACME server address as it came with the subscription, starting with https://.');
                } elseif (AcmeSubscription::provider($values['directory']) === null) {
                    $errors['directory'] = Lang::t('DirectAdmin cannot get certificates from this ACME server. It works with the ACME servers of Sectigo, DigiCert, GlobalSign, Google, SSL.com, Actalis and ZeroSSL.');
                }
                if (AcmeSettings::kidError($values['kid']) !== null) {
                    $errors['kid'] = Lang::t('The EAB key ID contains characters it never has. Please copy it again.');
                }
                if (AcmeSettings::hmacError($hmac) !== null) {
                    $errors['hmac'] = $hmac === '' ? Lang::t('Please enter the EAB HMAC key.') : Lang::t('The EAB HMAC key contains characters it never has. Please copy it again.');
                }
                if ($errors === []) {
                    $accepted = ($post['accept'] ?? '') === '1' && is_string($post['terms'] ?? null) ? $post['terms'] : '';
                    try {
                        $this->store->prepare();
                        $result = $issuer->connect(new AcmeSettings(rtrim($values['directory'], '/'), $values['kid'], $hmac), $accepted);
                        if ($result['registered']) {
                            $saved = $issuer->settings();
                            $acme->apply($this->store->read());
                            $flash = ['title' => Lang::t('ACME subscription connected'), 'text' => Lang::t('A domain without a certificate gets one from the subscription in a few minutes; a domain that has a valid certificate switches when DirectAdmin renews it. Names that are not on the subscription are left out.'), 'tone' => 'success'];
                        } else {
                            $terms = $result['terms'];
                            if ($accepted !== '') {
                                $errors['accept'] = Lang::t('The certificate authority changed its terms. Please read and accept them again.');
                            }
                        }
                    } catch (\SslPlugin\Acme\AcmeException $e) {
                        $errors['directory'] = Lang::t('The ACME server refused the subscription: {reason}', ['reason' => $e->getMessage()]);
                    }
                }
            }
        } catch (ApiException $e) {
            $flash = ['title' => Lang::t('DirectAdmin did not take the change'), 'text' => $e->getMessage(), 'tone' => 'danger'];
        }
        $connected = $acme->connected();

        return $this->view->render('directadmin/acme', [
            'connected' => $connected,
            'server'    => $connected && $saved !== null ? $saved->directory : '',
            'kidEnd'    => $connected && $saved !== null ? substr($saved->kid, -4) : '',
            'values'    => $values,
            'errors'    => $errors,
            'terms'     => $terms,
            'websites'  => $connected ? $acme->rows($this->store->read()) : [],
            'flash'     => $flash,
        ]);
    }

    /**
     * The request as the core gets it. A redirecting domain pointer cannot show a validation file (every address of
     * it redirects), so when it is the certificate's domain and the customer left the method to the plugin, it is
     * proven with a DNS record. (The core does the same by itself for extra names through Domains::provenByDnsOnly.)
     *
     * @return array<string,mixed>
     */
    public function post(): array
    {
        $post = $this->post;
        $this->app();
        if ($this->method === 'POST' && ($this->query['page'] ?? '') === 'configure' && in_array((string)($post['proof'] ?? 'auto'), ['', 'auto'], true)
            && is_string($post['domain'] ?? null) && $this->panel?->domains()->provenByDnsOnly($post['domain'])) {
            $post['proof'] = 'dns';
        }

        return $post;
    }

    /**
     * The core's download forms post to the page itself; on DirectAdmin that page sits inside DirectAdmin's frame,
     * which cannot carry a file, so they post to index.raw instead (same folder, same session).
     */
    public static function pointDownloads(string $html): string
    {
        return str_replace(
            'action="' . View::e(self::PAGE . '?page=download&'),
            'action="' . View::e(self::RAW . '?page=download&'),
            $html,
        );
    }

    /** A page as a whole document, for index.raw when no file could be made or the page could not be kept. */
    public function document(string $content): string
    {
        $accent = $this->config->accentColour();

        return "<!DOCTYPE html>\n<html lang=\"" . View::e(\SslPlugin\I18n\Lang::code()) . "\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
            . '<title>' . View::e(\SslPlugin\Branding\Product::NAME) . '</title><style>' . (string)@file_get_contents($this->core . '/assets/sslplugin.css')
            . "\nbody{margin:0;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}.sp{max-width:1100px;margin:0 auto;padding:16px}</style>" . Skin::dark() . "</head><body>"
            . '<div class="sp"' . ($accent !== '' ? ' style="--sp-accent:' . View::e($accent) . '"' : '') . '>'
            . '<p class="sp-small"><a href="' . View::e(self::PAGE) . '">&larr; ' . View::e(\SslPlugin\I18n\Lang::t('Back to {product}', ['product' => \SslPlugin\Branding\Product::NAME])) . '</a></p>'
            . self::forms($content) . '</div></body></html>';
    }
}
