<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\View\View;
use SslPlugin\Web\FormGuard;

/**
 * The administrator side's two page files share this: admin/index.html (the page inside DirectAdmin's frame) and
 * admin/index.raw (where its forms post to; it sends the browser back to index.html, see PostRedirect). Both run as
 * root (plugin.conf admin_run_as) with the request in the environment.
 */
final class AdminPage
{
    public readonly string $core;
    public readonly View $view;
    public readonly string $method;
    /** @var array<string,mixed> */
    public readonly array $query;
    /** @var array<string,mixed> */
    private readonly array $post;
    private readonly FormGuard $guard;
    private readonly string $user;

    public function __construct()
    {
        Plugin::boot();
        $this->core  = dirname(__DIR__, 2);
        $this->user  = (string)getenv('USERNAME');
        $this->guard = new FormGuard((string)getenv('SESSION_KEY'), $this->user);
        $this->view  = new View($this->core . '/templates', ['self' => PostRedirect::PAGE, 'guard' => $this->guard]);
        [$this->method, $this->query, $this->post] = Plugin::request();
    }

    /** The page for this request, forms pointed at index.raw; never throws (a problem page instead). */
    public function content(): string
    {
        try {
            $this->session();

            return PostRedirect::pointForms($this->redirects()->shown($this->method, $this->query) ?? $this->handle());
        } catch (\Throwable $e) {
            return $this->problem($e);
        }
    }

    /**
     * index.raw: the whole HTTP answer to a form. The browser is sent to index.html, where the page the form
     * produced is shown once; when that page cannot be kept, or this is no form, the page itself is the answer.
     */
    public function answer(): string
    {
        try {
            $this->session();
            $content = $this->handle();
            $answer  = $this->method === 'POST' ? $this->redirects()->answer($content, $this->query) : null;
        } catch (\Throwable $e) {
            $content = $this->problem($e);
            $answer  = null;
        }

        return $answer ?? PostRedirect::page($this->document(PostRedirect::pointForms($content)));
    }

    private function handle(): string
    {
        return (new AdminApp($this->guard, $this->view, $this->user))->handle($this->method, PostRedirect::query($this->query), $this->post);
    }

    private function session(): void
    {
        if ($this->user === '' || (string)getenv('SESSION_KEY') === '') {
            throw new \RuntimeException('No DirectAdmin session.');
        }
    }

    private function redirects(): PostRedirect
    {
        // kept pages lie in the plugin's data folder, in a folder of their own that only root can read
        return PostRedirect::forSession(Plugin::DATA);
    }

    private function problem(\Throwable $e): string
    {
        error_log('autoinstallssl admin: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());

        return $this->view->render('cpanel/problem', ['title' => 'Something went wrong', 'text' => 'The page could not be shown.', 'code' => 'ADMIN']);
    }

    private function document(string $content): string
    {
        return "<!DOCTYPE html>\n<html lang=\"en\"><head><meta charset=\"utf-8\"><meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">"
            . '<title>' . View::e(\SslPlugin\Branding\Product::NAME) . '</title><style>' . (string)@file_get_contents($this->core . '/assets/sslplugin.css')
            . "\nbody{margin:0;font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif}.sp{max-width:1200px;margin:0 auto;padding:16px}</style>" . Skin::dark() . '</head><body>'
            . '<div class="sp"><p class="sp-small"><a href="' . View::e(PostRedirect::PAGE) . '">&larr; ' . View::e(\SslPlugin\Branding\Product::NAME) . '</a></p>'
            . $content . '</div></body></html>';
    }
}
