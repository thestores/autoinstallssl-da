<?php

declare(strict_types=1);

use SslPlugin\DirectAdmin\Api;

final class SkipTest extends RuntimeException
{
}

function check(bool $condition, string $what): void
{
    if (!$condition) {
        throw new RuntimeException('expected: ' . $what);
    }
}

function same(mixed $expected, mixed $actual, string $what = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}

/** @param class-string<Throwable> $class */
function throws(string $class, callable $call, string $what = ''): Throwable
{
    try {
        $call();
    } catch (Throwable $e) {
        if ($e instanceof $class) {
            return $e;
        }
        throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . $class . ', got ' . get_class($e) . ': ' . $e->getMessage());
    }
    throw new RuntimeException(($what !== '' ? $what . ': ' : '') . 'expected ' . $class . ', nothing was thrown');
}

/** A new empty folder, removed when the tests end. */
function tempDir(): string
{
    $dir = sys_get_temp_dir() . '/da-unit-' . bin2hex(random_bytes(5));
    mkdir($dir, 0700, true);
    register_shutdown_function(static function () use ($dir): void {
        exec('rm -rf ' . escapeshellarg($dir));
    });

    return $dir;
}

/**
 * Runs $code in $count PHP processes at the same time (the plugin's classes loaded) and waits for all of them: two
 * processes writing the same file is what the page and the background job do.
 */
function together(int $count, string $code): void
{
    $script = tempDir() . '/child.php';
    file_put_contents($script, "<?php\ndeclare(strict_types=1);\nrequire " . var_export(SP_AUTOLOAD, true) . ";\n" . $code);
    $running = [];
    for ($i = 0; $i < $count; $i++) {
        $process   = proc_open([PHP_BINARY, '-n', $script, (string)$i], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $running[] = [$process, $pipes];
    }
    foreach ($running as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        if (proc_close($process) !== 0) {
            throw new RuntimeException('a child process failed: ' . trim($out));
        }
    }
}

/**
 * DirectAdmin as the adapter sees it: "METHOD /path" => [status, answer] or a closure (path, body) -> [status,
 * answer]. A * in a key matches anything (also /); the first matching key answers.
 */
final class FakeDa
{
    /** @var array<int,array{0:string,1:string,2:?string}> */
    public array $calls = [];

    /** @param array<string,mixed> $routes */
    public function __construct(public array $routes)
    {
    }

    public function api(string $user = 'u1'): Api
    {
        return Api::fake($user, function (string $method, string $path, ?string $body): array {
            $this->calls[] = [$method, $path, $body];
            foreach ($this->routes as $key => $answer) {
                [$m, $p] = explode(' ', $key, 2);
                if ($m === $method && ($p === $path || (str_contains($p, '*') && fnmatch($p, $path, FNM_NOESCAPE)))) {
                    $answer = $answer instanceof Closure ? $answer($path, $body) : $answer;

                    return [$answer[0], is_string($answer[1]) ? $answer[1] : (string)json_encode($answer[1])];
                }
            }

            return [404, '{"error":"not found"}'];
        });
    }

    public function count(string $method, string $prefix): int
    {
        return count(array_filter($this->calls, static fn (array $c): bool => $c[0] === $method && str_starts_with($c[1], $prefix)));
    }

    /** One user, two domains with one subdomain each; $broken: the subdomain list of the second domain fails. */
    public static function account(bool $broken = false): self
    {
        return new self([
            'GET /CMD_API_SHOW_USER_CONFIG*'   => [200, ['domain' => 'example.tld', 'email' => 'owner@example.tld']],
            'GET /api/domain-tls/domains'      => [200, [
                ['domain' => 'example.tld', 'username' => 'u1'],
                ['domain' => 'second.tld', 'username' => 'u1'],
                ['domain' => 'foreign.tld', 'username' => 'u2'],
            ]],
            'GET /CMD_SUBDOMAIN?domain=second.tld*' => $broken ? [200, ['error' => '1', 'result' => 'busy']] : [200, ['subdomains' => ['blog' => ['subdomain_name' => 'blog', 'public_html' => '/domains/second.tld/public_html/blog']]]],
            'GET /CMD_SUBDOMAIN*'              => [200, ['subdomains' => ['shop' => ['subdomain_name' => 'shop', 'public_html' => '/domains/example.tld/public_html/shop']]]],
            'GET /CMD_DOMAIN_POINTER*'         => [200, ['domain_pointers' => []]],
        ]);
    }
}

/** A certificate for $name (self-signed; the fake DirectAdmin does not say so) */
function certificate(string $name): string
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $csr = openssl_csr_new(['commonName' => $name], $key, ['digest_alg' => 'sha256']);
    $crt = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256']);
    openssl_x509_export($crt, $pem);

    return $pem;
}
