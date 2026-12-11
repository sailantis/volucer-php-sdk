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
     * The SDK's ordered pair list — **or** the map a PSR-7 response already holds.
     *
     * `list<array{0: string, 1: string}>` is the wire shape and is what the other SDKs also send
     * (`volucer_worker.message.Response.headers`, `Volucer::Response.headers`). It preserves the
     * order the application chose, which a map cannot: a `Set-Cookie` must precede the body, and
     * two `Cache-Control` values must keep their order. That is why this stays the canonical form.
     *
     * A `array<string, list<string>>` is also accepted, **unchanged** — it is what
     * `Response::getHeaders()` returns on every PSR-7 implementation, and what a framework hands an
     * application. The server unfolds it, emitting one header line per value, so `Set-Cookie` keeps
     * every value. A flat `array<string, string>` is accepted too.
     *
     * Pass the map straight through; do not convert it here. The conversion is available — the
     * server used to require it — but it is a per-request loop in every application, and a
     * conversion written once and copied is how a list value ends up stringified as `"Array"` in a
     * response nobody notices is wrong. That is not hypothetical: the Ruby SDK carries two copies
     * of exactly this loop for exactly that reason.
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
