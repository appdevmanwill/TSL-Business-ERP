<?php

namespace App\Services;

use DomainException;

class WebhookTransport
{
    public function hosts(): array
    {
        return array_values(array_unique(array_map('strtolower', config('tsl.webhook_hosts', []))));
    }

    public function enabled(): bool
    {
        return extension_loaded('curl') && $this->hosts() !== [];
    }

    public function approvedHost(string $url): string
    {
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (! $this->enabled() || ! filter_var($url, FILTER_VALIDATE_URL) || strtolower($parts['scheme'] ?? '') !== 'https'
            || array_intersect(['user', 'pass', 'query', 'fragment'], array_keys($parts ?: []))
            || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url)
            || ($parts['port'] ?? 443) !== 443 || ! preg_match('/\.[a-z][a-z0-9-]*\z/', $host)
            || ! filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) || filter_var($host, FILTER_VALIDATE_IP)
            || ! in_array($host, $this->hosts(), true)) {
            throw new DomainException('Enter an HTTPS URL on an approved webhook hostname, with no credentials, query or fragment.');
        }

        return $host;
    }

    public function send(string $url, string $body, array $headers): ?int
    {
        $host = $this->approvedHost($url);
        $addresses = $this->resolvePublicAddresses($host);
        if ($addresses === []) {
            return null;
        }

        // Use the checked DNS answer for the connection while retaining HTTPS hostname verification.
        $address = $addresses[0];
        $destination = str_contains($address, ':') ? '['.$address.']' : $address;
        $curl = curl_init($url);
        if ($curl === false) {
            return null;
        }
        $bytes = 0;
        $bodyLimit = false;
        $protocols = defined('CURLOPT_PROTOCOLS_STR') ? [CURLOPT_PROTOCOLS_STR => 'https'] : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if (! curl_setopt_array($curl, $protocols + [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RESOLVE => [$host.':443:'.$destination],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT_MS => 2500,
            CURLOPT_TIMEOUT_MS => 5000,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes, &$bodyLimit): int {
                $length = strlen($chunk);
                $bytes += $length;
                $bodyLimit = $bytes > 8192;

                return $bodyLimit ? 0 : $length;
            },
        ])) {
            return null;
        }
        $completed = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return ($completed !== false || $bodyLimit) && $status >= 200 && $status <= 599 ? $status : null;
    }

    public function resolvePublicAddresses(string $host): array
    {
        $addresses = $this->dnsAddresses($host);
        foreach ($addresses as $address) {
            $public = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE);
            $packed = $public ? inet_pton($address) : false;
            if ($packed === false || (strlen($packed) === 4 ? ord($packed[0]) >= 224 : (ord($packed[0]) & 0xE0) !== 0x20)) {
                throw new DomainException('The webhook host must resolve only to globally routable unicast addresses.');
            }
        }

        return array_values(array_unique($addresses));
    }

    protected function dnsAddresses(string $host): array
    {
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        return array_values(array_filter(array_map(fn ($record) => $record['ip'] ?? $record['ipv6'] ?? null, $records ?: [])));
    }
}
