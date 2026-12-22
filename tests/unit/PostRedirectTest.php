<?php

declare(strict_types=1);

use SslPlugin\DirectAdmin\PostRedirect;
use SslPlugin\Web\AfterPost;

$for = static fn (string $dir, string $session): PostRedirect => new PostRedirect(new AfterPost($dir, $session));
$id  = static function (string $answer): string {
    check(preg_match('/^Location: \S*[?&]shown=([a-f0-9]{16})\r$/m', $answer, $m) === 1, 'the answer names the kept page');

    return $m[1];
};

return [
    'post redirect: a form is answered with a redirect to index.html, the page is shown once' => static function () use ($for, $id): void {
        $dir    = tempDir();
        $answer = $for($dir, 'session-a')->answer('<p>Approval e-mail sent</p>', ['page' => 'view', 'id' => 'r 1', 'shown' => 'old']);
        check(str_starts_with((string)$answer, "HTTP/1.1 303 See Other\r\n"), 'a 303 answer');
        check(str_ends_with((string)$answer, "\r\n\r\n"), 'headers only');
        check(str_contains((string)$answer, "\r\nLocation: index.html?page=view&id=r%201&shown="), 'back to the same page, by GET: ' . $answer);
        check(!str_contains((string)$answer, 'shown=old'), 'an old ID is not carried on');
        $shown = ['page' => 'view', 'id' => 'r 1', 'shown' => $id((string)$answer)];
        same('<p>Approval e-mail sent</p>', $for($dir, 'session-a')->shown('GET', $shown));
        same(null, $for($dir, 'session-a')->shown('GET', $shown), 'a reload gets the page made anew, not the form sent again');
        same(['page' => 'view', 'id' => 'r 1'], PostRedirect::query($shown), 'the page itself is made without the ID');
    },
    'post redirect: a kept page is shown only in the session that made it, and never to a POST' => static function () use ($for, $id): void {
        $dir   = tempDir();
        $shown = ['shown' => $id((string)$for($dir, 'session-a')->answer('secret', []))];
        same(null, $for($dir, 'session-b')->shown('GET', $shown), 'another session');
        same(null, $for($dir, 'session-a')->shown('POST', $shown), 'a POST');
        same(null, $for($dir, 'session-a')->shown('GET', ['shown' => ['x']]), 'not an ID');
        same(null, $for($dir, 'session-a')->shown('GET', ['shown' => '../../etc/passwd']), 'not an ID');
        same('secret', $for($dir, 'session-a')->shown('GET', $shown), 'still there for its own session');
    },
    'post redirect: without a session key or a folder nothing is kept (the page is shown directly)' => static function () use ($for): void {
        $dir = tempDir();
        same(null, $for($dir, '')->answer('page', []), 'no session key');
        same(null, $for($dir . '/missing', 'session-a')->answer('page', []), 'no folder');
        same([], glob($dir . '/*') ?: [], 'nothing written');
    },
    'post redirect: kept pages are readable by their owner only' => static function () use ($for): void {
        $dir = tempDir();
        $for($dir, 'session-a')->answer('page', []);
        same('0700', substr(sprintf('%o', fileperms($dir . '/after-post')), -4));
        foreach (glob($dir . '/after-post/*') ?: [] as $file) {
            same('0600', substr(sprintf('%o', fileperms($file)), -4));
        }
    },
    'post redirect: forms that change something post to index.raw, links and search stay on index.html' => static function (): void {
        $html = '<a href="index.html?page=add">Add</a><form method="get" action="index.html"></form>'
            . '<form method="post" action="index.html?page=view&amp;id=1" class="x"></form><form method="post" action="index.html"></form>';
        same(
            '<a href="index.html?page=add">Add</a><form method="get" action="index.html"></form>'
            . '<form method="post" action="index.raw?page=view&amp;id=1" class="x"></form><form method="post" action="index.raw"></form>',
            PostRedirect::pointForms($html),
        );
    },
    'post redirect: every form of the plugin\'s own templates is one pointForms() knows' => static function (): void {
        $root  = dirname((string)SP_AUTOLOAD, 2) . '/templates';
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        $forms = 0;
        foreach ($files as $file) {
            if (preg_match_all('/<form\b[^>]*>/i', (string)file_get_contents((string)$file), $m) === false) {
                continue;
            }
            foreach ($m[0] as $tag) {
                if (stripos($tag, 'method="get"') !== false) {
                    continue;
                }
                $forms++;
                check(str_starts_with($tag, '<form method="post" action="'), basename((string)$file) . ': a form pointForms() would miss: ' . $tag);
            }
        }
        check($forms > 10, 'the templates were read (' . $forms . ' forms)');
    },
];
