<?php

declare(strict_types=1);

namespace Nixforest\AutoBot\Crawler;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

use function dns_get_record;
use function filter_var;
use function gethostbynamel;
use function in_array;
use function is_array;
use function is_callable;
use function min;
use function parse_url;
use function str_ends_with;
use function strlen;
use function strtolower;
use function trim;

use const DNS_A;
use const DNS_AAAA;
use const FILTER_FLAG_NO_PRIV_RANGE;
use const FILTER_FLAG_NO_RES_RANGE;
use const FILTER_VALIDATE_IP;

/**
 * SSRF-hardened HTTP client for crawlers.
 * Enforces http/https schemes, blocks private/loopback/link-local IP ranges (both literal and DNS-resolved),
 * enforces optional domain allowlists, caps response size, and re-validates every redirect target.
 */
final class SafeHttpClient
{
    private const MAX_REDIRECTS = 3;

    private readonly ClientInterface $client;

    /** @var (callable(string): list<string>)|null */
    private readonly mixed $dnsResolver;

    /**
     * @param ClientInterface|null $client Optional Guzzle HTTP client (inject MockHandler for testing).
     * @param (callable(string): list<string>)|null $dnsResolver Optional DNS resolver returning IP list for a hostname.
     */
    public function __construct(
        ?ClientInterface $client = null,
        ?callable $dnsResolver = null,
        private readonly string $userAgent = 'NixforestAutoBot/1.0 (+https://nixforest.com)',
    ) {
        $this->client = $client ?? new Client([
            'http_errors' => false,
            'allow_redirects' => false,
        ]);
        $this->dnsResolver = $dnsResolver;
    }

    /**
     * Performs a safe HTTP GET request after verifying URL, DNS resolution, and domain allowlist.
     *
     * @param list<string> $domainAllowlist
     * @param array<string, string> $headers
     */
    public function get(
        string $url,
        array $domainAllowlist = [],
        array $headers = [],
        int $timeoutSeconds = 10,
        int $maxBytes = 2_097_152,
    ): HttpResponse {
        $currentUrl = trim($url);
        $redirects = 0;

        while (true) {
            $this->assertSafeUrl($currentUrl, $domainAllowlist);

            $requestHeaders = array_merge([
                'User-Agent' => $this->userAgent,
                'Accept' => 'text/html,application/xhtml+xml,application/xml,application/rss+xml,application/atom+xml,application/json;q=0.9,*/*;q=0.8',
            ], $headers);

            try {
                $response = $this->client->request('GET', $currentUrl, [
                    'allow_redirects' => false,
                    'http_errors' => false,
                    'timeout' => $timeoutSeconds,
                    'connect_timeout' => min(5, $timeoutSeconds),
                    'headers' => $requestHeaders,
                ]);
            } catch (Throwable $e) {
                throw new RuntimeException('HTTP request failed: ' . $e->getMessage(), 0, $e);
            }

            $status = $response->getStatusCode();
            if ($status >= 300 && $status < 400 && $response->hasHeader('Location')) {
                if ($redirects >= self::MAX_REDIRECTS) {
                    throw new RuntimeException('Too many redirects while fetching URL.');
                }
                $location = trim($response->getHeaderLine('Location'));
                if ($location === '') {
                    throw new RuntimeException('Empty redirect Location header.');
                }
                $resolvedUri = UriResolver::resolve(new Uri($currentUrl), new Uri($location));
                $currentUrl = (string) $resolvedUri;
                $redirects++;
                continue;
            }

            $body = (string) $response->getBody();
            if (strlen($body) > $maxBytes) {
                throw new RuntimeException('Response exceeds maximum allowed byte size (' . $maxBytes . ' bytes).');
            }

            if ($status < 200 || $status >= 400) {
                throw new RuntimeException('HTTP request returned error status ' . $status . '.');
            }

            return new HttpResponse(
                statusCode: $status,
                body: $body,
                effectiveUrl: $currentUrl,
                headers: $response->getHeaders(),
            );
        }
    }

    /**
     * Validates scheme, credentials, domain allowlist, and resolved IP addresses against SSRF.
     *
     * @param list<string> $domainAllowlist
     */
    public function assertSafeUrl(string $url, array $domainAllowlist = []): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new InvalidArgumentException('Malformed URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only http and https URLs are permitted.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('Embedded credentials in URLs are forbidden.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), "[] \t\n\r\0\x0B"));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw new InvalidArgumentException('Target host is not permitted.');
        }

        if ($domainAllowlist !== [] && !$this->matchesDomainAllowlist($host, $domainAllowlist)) {
            throw new InvalidArgumentException('Host "' . $host . '" is not in the configured domain allowlist.');
        }

        // Literal IP check
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            if (!$this->isPublicIp($host)) {
                throw new InvalidArgumentException('Private or reserved IP address is forbidden: ' . $host);
            }
            return;
        }

        // Resolve DNS and reject any private/reserved/link-local IP
        $ips = $this->resolveHostIps($host);
        if ($ips === []) {
            throw new RuntimeException('Unable to resolve DNS for host: ' . $host);
        }

        foreach ($ips as $ip) {
            if (!$this->isPublicIp($ip)) {
                throw new InvalidArgumentException('Host "' . $host . '" resolves to forbidden private/reserved IP: ' . $ip);
            }
        }
    }

    /**
     * @param list<string> $allowlist
     */
    private function matchesDomainAllowlist(string $host, array $allowlist): bool
    {
        foreach ($allowlist as $allowed) {
            $normalized = strtolower(trim($allowed));
            if ($normalized === '') {
                continue;
            }
            if ($host === $normalized || str_ends_with($host, '.' . $normalized)) {
                return true;
            }
        }

        return false;
    }

    private function isPublicIp(string $ip): bool
    {
        return filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
        ) !== false;
    }

    /**
     * @return list<string>
     */
    private function resolveHostIps(string $host): array
    {
        if (is_callable($this->dnsResolver)) {
            /** @var list<string> */
            return ($this->dnsResolver)($host);
        }

        $ips = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip'])) {
                    $ips[] = (string) $record['ip'];
                } elseif (isset($record['ipv6'])) {
                    $ips[] = (string) $record['ipv6'];
                }
            }
        }

        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                foreach ($v4 as $ip) {
                    $ips[] = (string) $ip;
                }
            }
        }

        return $ips;
    }
}
