<?php

declare(strict_types=1);

use SslPlugin\DirectAdmin\Api;

return [
    'api: a redirect of DirectAdmin to its own host name (force_hostname) is the same call, tied to the loopback address' => static function (): void {
        same(['https://server.example.tld:2222', 'server.example.tld:2222:127.0.0.1'], Api::sameServer('https://server.example.tld:2222/api/session', '/api/session'));
        same(['https://server.example.tld:2222', 'server.example.tld:2222:127.0.0.1'], Api::sameServer('https://Server.Example.tld:2222/CMD_API_X?json=yes&a=b', '/CMD_API_X?json=yes&a=b'), 'the query stays');
        same(['https://server.example.tld:443', 'server.example.tld:443:127.0.0.1'], Api::sameServer('https://server.example.tld/api/session', '/api/session'), 'no port = the standard one');
        same(['http://server.example.tld:2222', 'server.example.tld:2222:127.0.0.1'], Api::sameServer('http://server.example.tld:2222/api/session', '/api/session'));
    },
    'api: any other redirect is not followed' => static function (): void {
        same(null, Api::sameServer('https://server.example.tld:2222/login', '/api/session'), 'another page');
        same(null, Api::sameServer('https://server.example.tld:2222/api/session?x=1', '/api/session'), 'another query');
        same(null, Api::sameServer('ftp://server.example.tld/api/session', '/api/session'), 'another protocol');
        same(null, Api::sameServer('https://user:key@server.example.tld:2222/api/session', '/api/session'), 'a login in the address');
        same(null, Api::sameServer('https://[::1]:2222/api/session', '/api/session'), 'not a host name');
        same(null, Api::sameServer('/api/session', '/api/session'), 'no host');
        same(null, Api::sameServer('', '/api/session'));
    },
    'php 8.1: no arrow function is declared "never" (allowed only from PHP 8.2)' => static function (): void {
        $root  = dirname((string)SP_AUTOLOAD, 3); // the built plugin: core/src/Autoload.php
        $files = array_merge(glob($root . '/core/src/DirectAdmin/*.php') ?: [], glob($root . '/{user,admin,reseller,bin}/*', GLOB_BRACE) ?: []);
        check(count($files) > 20, 'the plugin files were found');
        foreach ($files as $file) {
            if (is_file($file)) {
                check(preg_match('/\bfn\s*\([^)]*\)\s*:\s*never\b/', (string)file_get_contents($file)) !== 1, basename($file) . ' has no never-returning arrow function');
            }
        }
    },
];
