<?php

declare(strict_types=1);

namespace SslPlugin\DirectAdmin;

/**
 * Calls DirectAdmin's own API on this server, always as ONE user:
 *   - on a plugin page with the visitor's session (the cookie DirectAdmin hands to the page), so the page can do
 *     no more than the user could do in DirectAdmin;
 *   - in the background job with a login key root asked DirectAdmin for (`directadmin api-url --user=X`), passed
 *     to the job in its environment and never written anywhere.
 *
 * DirectAdmin answers another user's domain with 404, so a wrong domain can never reach someone else's data.
 *
 * The call goes to the loopback address. Where DirectAdmin insists on its own host name (force_hostname), it answers
 * such a call with a redirect to https://that-name:port/...; the call is then made again under that name, with the
 * name tied to 127.0.0.1 for this one connection, so it still never leaves the machine whatever the name says.
 */
final class Api
{
    private const TIMEOUT = 60;

    /** "name:port:127.0.0.1" once DirectAdmin asked for its host name; null while the loopback address is accepted */
    private ?string $pin = null;

    /**
     * @param string $base  https://127.0.0.1:2222 (no trailing slash)
     * @param array<int,string> $headers Cookie or Authorization header for every call
     */
    private function __construct(
        private string $base,
        private readonly array $headers,
        public readonly string $user,
        private readonly ?\Closure $sender = null,
    ) {
    }

    /**
     * Tests: an Api whose calls go to $sender instead of DirectAdmin.
     *
     * @param \Closure(string,string,?string):array{0:int,1:string} $sender method, path (with query), body -> status, raw answer
     */
    public static function fake(string $user, \Closure $sender): self
    {
        return new self('https://127.0.0.1:2222', [], $user, $sender);
    }

    /** On a plugin page: the logged-in user's own session. */
    public static function fromPage(): self
    {
        $id   = (string)getenv('SESSION_ID');
        $key  = (string)getenv('SESSION_KEY');
        $user = (string)getenv('USERNAME');
        $port = (int)(getenv('SERVER_PORT') ?: 2222);
        if ($id === '' || $key === '' || !self::validUser($user)) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('The DirectAdmin session was not found.'));
        }

        return new self(self::local($port), ['Cookie: session=' . $id . '; key=' . $key], $user);
    }

    /**
     * In the background job: the URL `directadmin api-url` printed (https://user:key@host:port).
     * Only the user and the key are taken from it; the call always goes to this server itself.
     */
    public static function fromUrl(string $url): self
    {
        $part = parse_url(trim($url));
        $user = rawurldecode((string)($part['user'] ?? ''));
        $key  = rawurldecode((string)($part['pass'] ?? ''));
        if (!is_array($part) || !self::validUser($user) || $key === '') {
            throw new ApiException(\SslPlugin\I18n\Lang::t('The DirectAdmin login key for the background job is missing.'));
        }

        return new self(self::local((int)($part['port'] ?? 2222)), ['Authorization: Basic ' . base64_encode($user . ':' . $key)], $user);
    }

    public static function validUser(string $user): bool
    {
        return preg_match('/^[a-z][a-z0-9]{0,15}$/', $user) === 1;
    }

    /**
     * A call to the JSON API (/api/...).
     *
     * @param array<string,mixed>|null $body sent as JSON
     * @return array{status:int,data:mixed}
     * @throws ApiException when DirectAdmin cannot be reached
     */
    public function json(string $method, string $path, ?array $body = null): array
    {
        $headers = $this->headers;
        $payload = null;
        if ($body !== null) {
            $payload   = (string)json_encode($body, JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }
        [$status, $raw] = $this->send($method, $path, $headers, $payload);

        return ['status' => $status, 'data' => $raw === '' ? null : json_decode($raw, true)];
    }

    /**
     * A call to the older command API (CMD_API_...), answered in JSON.
     *
     * @param array<string,string> $fields
     * @return array<string,mixed>
     * @throws ApiException with DirectAdmin's reason when it refuses
     */
    public function command(string $command, array $fields, bool $post = true): array
    {
        $fields['json'] = 'yes';
        $query          = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
        $headers        = $this->headers;
        if ($post) {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        }
        [$status, $raw] = $this->send($post ? 'POST' : 'GET', '/' . $command . ($post ? '' : '?' . $query), $headers, $post ? $query : null);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('DirectAdmin gave an answer the plugin cannot read ({command}, HTTP {status}).', ['command' => $command, 'status' => $status]));
        }
        if (isset($data['error']) && (string)$data['error'] !== '' && (string)$data['error'] !== '0') {
            $reason = trim((string)($data['result'] ?? $data['details'] ?? $data['error']));
            throw new ApiException(($reason !== '' ? \SslPlugin\I18n\Lang::t('DirectAdmin refused the request: {reason}.', ['reason' => rtrim($reason, '.')]) : \SslPlugin\I18n\Lang::t('DirectAdmin refused the request without a reason.')));
        }

        return $data;
    }

    /**
     * @param array<int,string> $headers
     * @return array{0:int,1:string}
     */
    private function send(string $method, string $path, array $headers, ?string $body): array
    {
        if ($this->sender !== null) {
            return ($this->sender)($method, $path, $body);
        }
        if (!function_exists('curl_init')) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('PHP has no curl on this server.'));
        }
        [$status, $raw, $error, $moved] = $this->transfer($method, $path, $headers, $body);
        if ($moved !== '' && $this->pin === null && ($named = self::sameServer($moved, $path)) !== null) {
            // force_hostname: the same call again under the name DirectAdmin wants, still on this machine
            [$this->base, $this->pin] = $named;
            [$status, $raw, $error, $moved] = $this->transfer($method, $path, $headers, $body);
        }
        if ($raw === false || $status === 0) {
            throw new ApiException(($error !== '' ? \SslPlugin\I18n\Lang::t('DirectAdmin could not be reached on this server ({error}).', ['error' => $error]) : \SslPlugin\I18n\Lang::t('DirectAdmin could not be reached on this server.')));
        }
        if ($moved !== '') {
            throw new ApiException(\SslPlugin\I18n\Lang::t('DirectAdmin sends its own calls to another address ({address}) and the plugin cannot follow it there.', ['address' => (string)preg_replace('~^(https?://[^/?#]+).*$~i', '$1', $moved)]));
        }
        if ($status === 401 || $status === 403) {
            throw new ApiException(\SslPlugin\I18n\Lang::t('DirectAdmin did not accept the login (HTTP {status}). Please log in again.', ['status' => $status]));
        }

        return [$status, (string)$raw];
    }

    /**
     * Where a redirect of DirectAdmin leads, when it is the same call on this server under another host name:
     * the new base and the line that ties that name to the loopback address. Null for anything else.
     *
     * @return array{0:string,1:string}|null
     */
    public static function sameServer(string $location, string $path): ?array
    {
        $part   = parse_url($location);
        $scheme = strtolower((string)($part['scheme'] ?? ''));
        $host   = strtolower((string)($part['host'] ?? ''));
        if (!is_array($part) || !in_array($scheme, ['http', 'https'], true) || isset($part['user']) || preg_match('/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?$/', $host) !== 1) {
            return null;
        }
        if (($part['path'] ?? '') . (isset($part['query']) ? '?' . $part['query'] : '') !== $path) {
            return null;
        }
        $port = (int)($part['port'] ?? ($scheme === 'https' ? 443 : 80));

        return [$scheme . '://' . $host . ':' . $port, $host . ':' . $port . ':127.0.0.1'];
    }

    /**
     * @param array<int,string> $headers
     * @return array{0:int,1:string|false,2:string,3:string} status, raw answer, curl's error, where a redirect leads ('' = none)
     */
    private function transfer(string $method, string $path, array $headers, ?string $body): array
    {
        $curl = curl_init($this->base . $path);
        curl_setopt_array($curl, [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER     => array_merge($headers, ['Accept: application/json', 'Referer: ' . $this->base . '/']),
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            // the call goes to this very server by its loopback address: its certificate names the host name,
            // never 127.0.0.1 (and may be self-signed), so it is not checked; nothing leaves the machine
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ]);
        if ($body !== null) {
            curl_setopt($curl, CURLOPT_POSTFIELDS, $body);
        }
        if ($this->pin !== null) {
            curl_setopt($curl, CURLOPT_RESOLVE, [$this->pin]);
        }
        $raw    = curl_exec($curl);
        $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $moved  = in_array($status, [301, 302, 303, 307, 308], true) ? (string)curl_getinfo($curl, CURLINFO_REDIRECT_URL) : '';
        $error  = curl_error($curl);
        curl_close($curl);

        return [$status, $raw, $error, $moved];
    }

    private static function local(int $port): string
    {
        $port = $port > 0 && $port < 65536 ? $port : 2222;
        $ssl  = (string)getenv('SSL');

        return ($ssl === '0' ? 'http' : 'https') . '://127.0.0.1:' . $port;
    }
}
