<?php

namespace Fleetbase\Carriers;

/** What a carrier sent to an account's webhook address, untouched: the raw body is what a signature is made of. */
final class WebhookRequest
{
    /**
     * @param array<string, string> $headers by lower-case name
     * @param array<string, mixed>  $query
     */
    public function __construct(public readonly string $method, public readonly array $headers, public readonly string $body, public readonly array $query = [], public readonly ?string $ip = null)
    {
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /** The body as JSON, or an empty array. */
    public function json(?string $key = null, mixed $default = null): mixed
    {
        $all = json_decode($this->body, true);
        $all = is_array($all) ? $all : [];

        return $key === null ? $all : data_get($all, $key, $default);
    }
}
