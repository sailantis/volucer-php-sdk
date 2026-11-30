<?php

declare(strict_types=1);

namespace Volucer;

/**
 * Reaching live WebSocket connections from a process that serves no requests.
 *
 * # Why this class exists, and why it is separate from {@see WebSocket}
 *
 * {@see WebSocket} is what a *worker* is handed when an event arrives: its `send`, `publish` and `join`
 * all answer "this connection". This is the other side of the same namespace for a process that has no
 * connection of its own — a queue consumer, a cron script, a CLI tool — and which therefore has to name
 * what it is reaching.
 *
 * That is the whole of the difference, and it is the reason the two are not one class: an object that
 * sometimes means "this connection" and sometimes means "whatever you name" is an object whose
 * `publish` a reader has to check the context for. The namespace behind both is the same, so a
 * deployment cannot have one without the other.
 *
 * ```php
 * // A cron script: no worker slot, no request, and every socket in the room receives the frame.
 * $rpc = new Rpc(...);
 * $sockets = $rpc->websocket();
 * $sent = $sockets->publish('lobby', json_encode(['text' => 'the market opened']));
 * printf("reached %d, closed %d\n", $sent['delivered'], count($sent['closed']));
 * ```
 */
final class WebsocketClient
{
    /**
     * The call plane this reaches the server over.
     */
    private CallPlane $calls;

    /**
     * Constructed by {@see Rpc::websocket()}; not part of the public API.
     *
     * @internal
     */
    public function __construct(CallPlane $calls)
    {
        $this->calls = $calls;
    }

    /**
     * Send a message to every connection in a channel, optionally skipping one.
     *
     * **One call, N sockets, no PHP per recipient.** The bounds are the server's: a client that cannot
     * keep up is closed with `1011` and named in `closed`, rather than being allowed to grow a queue.
     *
     * `except` is how a broadcast excludes one connection — a worker relaying a message it just received
     * uses its own id, which is why this parameter exists on the client as well as in the protocol.
     *
     * @return array{delivered: int, closed: list<int>}
     */
    public function publish(string $channel, string $payload, bool $binary = false, ?int $except = null): array
    {
        $params = [
            'channel' => $channel,
            'data' => base64_encode($payload),
            'binary' => $binary,
        ];
        if ($except !== null) {
            $params['except'] = $except;
        }

        /** @var array{delivered: int, closed: list<int>} $answer */
        $answer = $this->calls->call('websocket.publish', $params);

        return $answer;
    }

    /**
     * Send a message to one connection, by id.
     *
     * An id is what a handler recorded — in `[kv.*]`, in its own database — when the connection opened.
     * One that names a closed connection is refused, which is the honest answer to "reach a socket that
     * has gone"; a caller that must know should read {@see WebsocketClient::lastCallError()}.
     */
    public function send(int $connection, string $payload, bool $binary = false): void
    {
        $this->calls->call('websocket.send', [
            'connection' => $connection,
            'data' => base64_encode($payload),
            'binary' => $binary,
        ]);
    }

    /**
     * Close one connection with a code.
     *
     * The four codes an application may send are `1000` (normal), `1001` (going away), `1008` (policy) and
     * `1011` (internal). `1005` and `1006` may not be sent at all, and the server refuses them by name.
     */
    public function close(int $connection, int $code = 1000): void
    {
        $this->calls->call('websocket.close', [
            'connection' => $connection,
            'code' => $code,
        ]);
    }

    /**
     * How many connections are in a channel, or in the whole deployment when `$channel` is `null`.
     *
     * A **count**, never a list: who else is connected is not something this server tells an
     * application.
     */
    public function connections(?string $channel = null): int
    {
        $params = $channel === null ? [] : ['channel' => $channel];
        /** @var array{connections: int} $answer */
        $answer = $this->calls->call('websocket.connections', $params);

        return $answer['connections'];
    }

    /**
     * The channels that have at least one connection.
     *
     * Names, not people: what a cron script needs in order to decide whether a broadcast is worth
     * sending.
     *
     * @return list<string>
     */
    public function channels(): array
    {
        /** @var array{channels: list<string>} $answer */
        $answer = $this->calls->call('websocket.channels', []);

        return $answer['channels'];
    }

    /**
     * Why the last call did not return a result, or `null` if it did.
     */
    public function lastCallError(): ?string
    {
        return $this->calls->lastCallError();
    }

    /**
     * Whether the last failed call may have taken effect.
     *
     * This is the call plane's own answer rather than a fixed `false`: a `publish` that reached the
     * server and then lost the connection before its `RETURN` arrived is an outcome this client
     * cannot know, so reporting `true` is the honest answer. It is `false` for a refusal the server
     * sent (`ok => false`), which is a definite "not served". Stated here, rather than omitted, so a
     * caller that handles the flag uniformly does not have to special-case this plane.
     */
    public function lastCallWasUnknown(): bool
    {
        return $this->calls->lastCallWasUnknown();
    }
}
