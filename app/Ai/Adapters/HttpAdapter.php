<?php

namespace App\Ai\Adapters;

use App\Ai\ProviderError;
use App\Support\PublicHost;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The HTTP plumbing both adapters share: time limits, errors in one shape,
 * and a key that never reaches an error message. The key goes only to the
 * saved address: public addresses only, pinned to the address checked, and
 * redirects are never followed (quality review M4: a redirect would carry the
 * key header to another host).
 */
abstract class HttpAdapter implements Adapter
{
    public function __construct(
        protected readonly string $baseUrl,
        #[\SensitiveParameter] protected readonly string $apiKey,
        protected readonly array $options = [],
    ) {}

    /** Headers that carry the key, plus any the provider requires. */
    abstract protected function headers(): array;

    /** @throws ProviderError when the address is not a public https host */
    protected function client(): PendingRequest
    {
        $timeout = (int) ($this->options['timeout'] ?? \App\Ai\Providers::DEFAULT_TIMEOUT);
        $parts = parse_url($this->baseUrl);
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || $host === '' || isset($parts['user'])) {
            throw new ProviderError('The provider address must be a plain https:// address.');
        }
        $checked = PublicHost::check($host);
        if (isset($checked['refused'])) {
            throw $checked['refused'] === 'none'
                ? new ProviderError("No address found for {$host}.", retryable: true)
                : new ProviderError("{$host} points to a private or local address. Keys are only sent to public addresses.");
        }

        return Http::baseUrl(rtrim($this->baseUrl, '/'))
            ->withOptions(['curl' => [CURLOPT_RESOLVE => [PublicHost::pin($host, (int) ($parts['port'] ?? 443), $checked['ip'])]]])
            ->withoutRedirecting()
            ->withHeaders($this->headers())
            ->acceptJson()
            ->asJson()
            ->connectTimeout(10)
            ->timeout(max(5, $timeout));
    }

    /** @throws ProviderError */
    protected function call(string $method, string $path, array $body = []): array
    {
        try {
            $response = $method === 'get' ? $this->client()->get($path, $body) : $this->client()->post($path, $body);
        } catch (ConnectionException $e) {
            throw new ProviderError('No answer from the provider: '.$this->clean($e->getMessage()), retryable: true);
        }

        if ($response->redirect()) {
            throw new ProviderError('The provider answered with a redirect (HTTP '.$response->status().'). Redirects are not followed, so the key stays with the saved address. Check the address.', $response->status());
        }
        if ($response->failed()) {
            throw ProviderError::fromStatus($response->status(), $this->clean($this->errorText($response)));
        }

        $data = $response->json();
        if (! is_array($data)) {
            throw new ProviderError('The provider sent a reply that is not JSON.', $response->status());
        }

        return $data;
    }

    private function errorText(Response $response): string
    {
        $error = $response->json('error');
        $text = is_array($error) ? ($error['message'] ?? $error['type'] ?? '') : (is_string($error) ? $error : '');

        return $text !== '' ? $text : mb_substr(strip_tags($response->body()), 0, 200);
    }

    /** Short, single line, and without the key or anything that looks like one. */
    protected function clean(string $text): string
    {
        if ($this->apiKey !== '') {
            $text = str_replace($this->apiKey, '[key]', $text);
        }
        $text = preg_replace('/\b(sk|key)-[A-Za-z0-9_\-*.]{6,}/i', '[key]', $text) ?? '';

        return mb_substr(trim(preg_replace('/\s+/', ' ', $text) ?? ''), 0, 200);
    }

    protected static function elapsed(float $started): int
    {
        return (int) round((hrtime(true) - $started) / 1e6);
    }
}
