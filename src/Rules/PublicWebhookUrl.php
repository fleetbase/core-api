<?php

namespace Fleetbase\Rules;

use Fleetbase\Support\NetworkAddress;
use Illuminate\Contracts\Validation\Rule;

class PublicWebhookUrl implements Rule
{
    protected string $message = 'The :attribute must be a public HTTP or HTTPS URL.';

    public function passes($attribute, $value): bool
    {
        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_URL)) {
            return false;
        }

        $parts  = parse_url($value);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host   = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));

        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            return false;
        }

        if ($this->isBlockedHostname($host)) {
            return false;
        }

        $addresses = $this->resolveHost($host);

        foreach ($addresses as $address) {
            if ($this->isBlockedIp($address)) {
                return false;
            }
        }

        return true;
    }

    public function message(): string
    {
        return $this->message;
    }

    protected function isBlockedHostname(string $host): bool
    {
        return NetworkAddress::isBlockedHostname($host);
    }

    protected function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $addresses = [];
        $records   = @dns_get_record($host, DNS_A + DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                if (isset($record['ip'])) {
                    $addresses[] = $record['ip'];
                }

                if (isset($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        return array_values(array_unique(array_filter($addresses)));
    }

    protected function isBlockedIp(string $ip): bool
    {
        return NetworkAddress::isBlockedIp($ip);
    }

    protected function blockedIpv4Ranges(): array
    {
        return NetworkAddress::BLOCKED_IPV4_RANGES;
    }

    protected function ipv4InCidr(string $ip, string $cidr): bool
    {
        return NetworkAddress::ipv4InCidr($ip, $cidr);
    }
}
