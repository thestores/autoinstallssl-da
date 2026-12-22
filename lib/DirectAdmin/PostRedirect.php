<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

use SslPlugin\View\View;
use SslPlugin\Web\AfterPost;

/**
 * Post/Redirect/Get on DirectAdmin: reloading the page a form produced, or going back to it, never sends the form
 * again (a second approval e-mail, a second reissue, a second run).
 *
 * DirectAdmin puts what index.html prints into its own page, so index.html cannot redirect. A .raw file can: it
 * sends its own HTTP headers. So every form posts to index.raw, which does the work, keeps the page it produced
 * (the shared core's AfterPost: read once, same login session only, gone after ten minutes) and sends the browser
 * to index.html?...&shown=<id>, which prints the kept page inside DirectAdmin's frame.
 *
 * When the page cannot be kept (no session key, as with a login key; the folder is missing), answer() gives null
 * and the caller shows the page directly, as before.
 */
final class PostRedirect
{
    public const PAGE = 'index.html';
    public const RAW  = 'index.raw';

    public function __construct(private readonly AfterPost $after)
    {
    }

    /** @param string $base an existing folder only the page's system user can write to */
    public static function forSession(string $base): self
    {
        $key  = (string)getenv('SESSION_KEY');
        $user = (string)getenv('USERNAME');

        // DirectAdmin's session key is known only to this login session; without one nothing is ever kept
        return new self(new AfterPost($base, $key === '' || $user === '' ? '' : $key . '|' . $user));
    }

    /**
     * The page a form produced a moment ago, for index.html; null when this is no such request (the page is then
     * made as usual, from query()).
     *
     * @param array<string,mixed> $query
     */
    public function shown(string $method, array $query): ?string
    {
        return strtoupper($method) === 'GET' ? $this->after->take($query[AfterPost::PARAM] ?? null) : null;
    }

    /**
     * The request's query without the kept page's ID: what the page itself is made from.
     *
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    public static function query(array $query): array
    {
        unset($query[AfterPost::PARAM]);

        return $query;
    }

    /**
     * What index.raw prints after a form: the whole HTTP answer that sends the browser to the kept page; null when
     * the page could not be kept.
     *
     * @param array<string,mixed> $query
     */
    public function answer(string $content, array $query): ?string
    {
        $id = $this->after->keep($content);
        if ($id === '') {
            return null;
        }

        return "HTTP/1.1 303 See Other\r\nLocation: " . AfterPost::url(self::PAGE, self::query($query), $id)
            . "\r\nCache-Control: no-store, private\r\nPragma: no-cache\r\nContent-Length: 0\r\n\r\n";
    }

    /** Every form that changes something posts to index.raw (same folder, same session); links stay on index.html. */
    public static function pointForms(string $html): string
    {
        return str_replace(
            '<form method="post" action="' . View::e(self::PAGE),
            '<form method="post" action="' . View::e(self::RAW),
            $html,
        );
    }

    /** A page as a whole HTTP answer, for index.raw when the page could not be kept. */
    public static function page(string $document): string
    {
        return "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: " . strlen($document)
            . "\r\nCache-Control: no-store, private\r\nPragma: no-cache\r\nX-Content-Type-Options: nosniff\r\n"
            // the page has inline styles, its own forms and at most a logo kept as a data: picture; nothing from elsewhere
            . "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:; base-uri 'none'; form-action 'self'; frame-ancestors 'self'\r\n\r\n"
            . $document;
    }
}
