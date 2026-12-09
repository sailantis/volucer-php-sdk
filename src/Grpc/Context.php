<?php

declare(strict_types=1);

namespace Volucer\Grpc;

use Volucer\Request;

/**
 * What a gRPC handler is told about the call it is serving.
 *
 * Volucer hands the worker the whole request — headers, cookies, peer address,
 * scheme — because a gRPC call arrives as an ordinary HTTP request whose body
 * happens to be framed protobuf. There is no separate metadata representation to
 * translate: `metadata()` is the request's headers, minus the ones that describe
 * the HTTP body rather than the call.
 *
 * Handlers may also stash values on it with {@see withValue()}, which is how a
 * middleware-style wrapper can carry something forward to the method it wraps.
 */
final class Context
{
    /**
     * Headers that describe the HTTP envelope, not the call. A gRPC client's
     * metadata is everything else it sent.
     */
    private const ENVELOPE_HEADERS = [
        'content-type',
        'content-length',
        'te',
        'connection',
        'transfer-encoding',
        'host',
        'user-agent',
    ];

    /**
     * @param array<string, mixed> $values
     */
    private function __construct(
        private readonly Request $request,
        private array $values = [],
    ) {
    }

    /**
     * Build the context for one call.
     */
    public static function fromRequest(Request $request): self
    {
        return new self($request);
    }

    /**
     * The call's metadata: every header the client sent except the HTTP envelope.
     *
     * @return array<string, string>
     */
    public function metadata(): array
    {
        $metadata = [];

        foreach ($this->request->headers as $name => $value) {
            if (in_array(strtolower($name), self::ENVELOPE_HEADERS, true)) {
                continue;
            }

            $metadata[strtolower($name)] = $value;
        }

        return $metadata;
    }

    /**
     * One metadata value by name, case-insensitively, or null.
     */
    public function metadataValue(string $name): ?string
    {
        return $this->metadata()[strtolower($name)] ?? null;
    }

    /**
     * The address the call came from.
     */
    public function peerAddress(): string
    {
        return $this->request->remoteAddr;
    }

    /**
     * The service and method, as `[service, method]`, or null if the path is not a call path.
     *
     * @return array{0: string, 1: string}|null
     */
    public function method(): ?array
    {
        return $this->request->grpcMethod();
    }

    /**
     * Whether the call arrived over TLS.
     */
    public function isSecure(): bool
    {
        return $this->request->https;
    }

    /**
     * The cookies the client sent, in the form PHP's `$_COOKIE` would hold.
     *
     * A worker has no SAPI, so an application that reads a session off a gRPC call
     * needs this rather than a superglobal.
     *
     * @return array<string, string>
     */
    public function cookies(): array
    {
        return $this->request->cookies();
    }

    /**
     * A value carried forward by a wrapper, or null.
     */
    public function getValue(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    /**
     * All carried values.
     *
     * @return array<string, mixed>
     */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * A copy of this context with one more value on it.
     */
    public function withValue(string $key, mixed $value): self
    {
        $context = clone $this;
        $context->values[$key] = $value;

        return $context;
    }
}
