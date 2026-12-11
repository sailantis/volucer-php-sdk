<?php

declare(strict_types=1);

namespace Volucer;

/**
 * A response the application produced.
 *
 * Header order is preserved as given, because the server relays it verbatim.
 */
final class Response
{
    /**
     * Either the SDK's own pair list or the map a PSR-7 response already holds.
     *
     * `list<array{0: string, 1: string}>` is the wire shape and stays first-class. A
     * `array<string, list<string>>` — what `Response::getHeaders()` returns on every PSR-7
     * implementation, and what a framework hands an application — is accepted **unchanged**: the
     * server unfolds it, emitting one header line per value, so a repeated field such as
     * `Set-Cookie` keeps every value. A flat `array<string, string>` is accepted too.
     *
     * Pass the map straight through. Converting it here would put a per-request loop in every
     * application that answers a request, and a conversion written once and copied everywhere is
     * how a list value ends up stringified as `"Array"` in a response nobody notices is wrong.
     *
     * @param list<array{0: string, 1: string}>|array<string, string|list<string>> $headers
     */
    public function __construct(
        public int $status = 200,
        public array $headers = [],
        public string $body = '',
    ) {
    }

    public static function json(mixed $value, int $status = 200): self
    {
        $encoded = json_encode($value, JSON_THROW_ON_ERROR);

        return new self($status, [['Content-Type', 'application/json']], $encoded);
    }

    public static function text(string $body, int $status = 200): self
    {
        return new self($status, [['Content-Type', 'text/plain; charset=utf-8']], $body);
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, [['Content-Type', 'text/html; charset=utf-8']], $body);
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[] = [$name, $value];
        return $this;
    }

    public function withStatus(int $status): self
    {
        $this->status = $status;
        return $this;
    }

    public function withBody(string $body): self
    {
        $this->body = $body;
        return $this;
    }
}
