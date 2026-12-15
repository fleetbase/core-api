<?php

namespace Fleetbase\Support;

/**
 * Removes credentials from what is kept about a request, such as the API request and webhook
 * logs shown in the console. A log is for seeing what happened; the key, token or password
 * that came with the request must not be readable from it.
 */
class CredentialRedactor
{
    public const REDACTED = '[redacted]';

    /** Request headers that carry a credential, lowercase. */
    public const HEADERS = ['authorization', 'proxy-authorization', 'x-api-key', 'cookie', 'set-cookie', 'customer-token', 'x-xsrf-token', 'x-csrf-token'];

    /** Body and meta fields that hold a credential, lowercase. */
    public const FIELDS = ['password', 'password_confirmation', 'current_password', 'new_password', 'secret', 'client_secret', 'api_secret', 'api_key', 'token', 'access_token', 'refresh_token'];

    /**
     * Replace credential header values. For Authorization the scheme is kept (for example
     * "Bearer [redacted]"), so a log still shows how the request signed in.
     */
    public static function headers(mixed $headers): mixed
    {
        if (!is_array($headers)) {
            return $headers;
        }

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !in_array(strtolower($name), static::HEADERS, true)) {
                continue;
            }

            $headers[$name] = is_array($value) ? array_map([static::class, 'headerValue'], $value) : static::headerValue($value);
        }

        return $headers;
    }

    /**
     * Replace the values of credential fields, at any depth.
     */
    public static function fields(mixed $data): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), static::FIELDS, true) && $value !== null && $value !== '') {
                $data[$key] = static::REDACTED;
            } elseif (is_array($value)) {
                $data[$key] = static::fields($value);
            }
        }

        return $data;
    }

    /**
     * Redact a raw JSON body. Anything that is not a JSON object or list is kept as it is.
     */
    public static function rawJson(mixed $raw): mixed
    {
        if (!is_string($raw) || $raw === '') {
            return $raw;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? json_encode(static::fields($decoded)) : $raw;
    }

    protected static function headerValue(mixed $value): string
    {
        $value = (string) $value;
        if (preg_match('/^(Bearer|Basic|Token)\s+/i', $value, $match)) {
            return $match[1] . ' ' . static::REDACTED;
        }

        return static::REDACTED;
    }
}
