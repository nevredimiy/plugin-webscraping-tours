<?php

declare(strict_types=1);

namespace EventImporter\Http;

final class HttpResponse
{
    /** @param array<string, string> $headers Lowercase header names. */
    public function __construct(
        public readonly string $url,
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = [],
    ) {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /** @return array<mixed> */
    public function json(): array
    {
        $data = json_decode($this->body, true);
        if (!is_array($data)) {
            throw HttpException::invalid($this->url, 'body is not a JSON object/array (' . json_last_error_msg() . ')');
        }

        return $data;
    }
}
