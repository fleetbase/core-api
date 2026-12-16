<?php

namespace Fleetbase\Support;

/**
 * The body and metadata of a file downloaded by SafeRemoteFetch.
 *
 * For images fetched with SafeRemoteFetch::fetchImage(), `contentType` and
 * `extension` come from the detected image type, never from the upstream
 * Content-Type header or the URL.
 */
class RemoteFile
{
    public function __construct(
        public readonly string $body,
        public readonly string $contentType,
        public readonly string $url,
        public readonly ?string $extension = null,
    ) {
    }

    public function size(): int
    {
        return strlen($this->body);
    }
}
