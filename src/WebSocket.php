<?php

declare(strict_types=1);

namespace Volucer;

/**
 * One event on a WebSocket connection, as an application sees it.
 *
 * A connection is *not* a process. The socket belongs to the server, which parses its frames — so a
 * thousand idle connections hold no PHP process at all, and one that sends a message costs whatever its
 * handler takes and nothing more. That is why this object exists rather than a socket: the application
 * is handed what happened, and it answers, and the server puts the answer on the wire.
 *
 * ```php
 * $worker->serveWebSocket(function (WebSocket $socket, Worker $worker): ?string {
 *     return match ($socket->event) {
 *         WebSocket::OPEN => null,                  // authenticated; no greeting to send
 *         WebSocket::MESSAGE => $socket->json()['text'] ?? null,
 *         WebSocket::CLOSE => null,                 // nothing to say to a closed connection
 *     };
 * });
 * ```
 *
 * A handler that also wants to join a channel does so as a separate statement rather than as a
 * `match` arm, because {@see WebSocket::join()} returns `void` — a `void` call is not a value a
 * `match` arm can yield:
 *
 * ```php
 * $worker->serveWebSocket(function (WebSocket $socket, Worker $worker): ?string {
 *     if ($socket->event === WebSocket::OPEN) {
 *         $socket->join('lobby');
 *     }
 *
 *     return null;
 * });
 * ```
 *
 * # Why `close` is delivered at all
 *
 * Because a connection that keeps per-connection state — who this client is, which room it is in — has
 * to be told when to forget it. No reply is sent for a `close`: there is nowhere to send it, and the
 * server ignores one. A handler that allocates per connection must free here rather than wait for a
 * timeout that will not come.
 *
 * # Why the id matters
 *
 * Because it is how a handler reaches a *different* connection. A chat room's fan-out is
 * `$socket->publish('lobby', $message, except: $socket->connection)` — one call, every socket in the
 * room, no PHP per recipient. The id is the same number the server logs and the same one
 * {@see WebSocket::sendTo()} takes.
 */
final class WebSocket
{
    /**
     * The handshake completed and the connection is live.
     *
     * This is where an application authenticates — {@see WebSocket::$uri} and {@see WebSocket::$headers}
     * are the client's own, so the machinery it already has for an HTTP request works. The reply to an
     * `open` is sent to the client; its *status* is not consulted, so refusing a connection is
     * {@see WebSocket::close()}, not an exception.
     */
    public const OPEN = 'open';

    /**
     * One message arrived. {@see WebSocket::$payload} is its bytes.
     *
     * The reply is sent back as a frame of the same type the message arrived as. To send the other type,
     * use {@see WebSocket::send()}.
     */
    public const MESSAGE = 'message';

    /**
     * The connection ended, for any reason including a deploy. No reply is sent.
     */
    public const CLOSE = 'close';

    /**
     * The site that owns this connection.
     *
     * The same name the site has in the configuration, and the same one a `websocket.publish` would be
     * scoped to if it needed to be — which it does not, because a channel name is unique in a
     * deployment.
     */
    public readonly string $site;

    /**
     * This connection's id, as the server numbers it.
     *
     * The value to pass to {@see WebSocket::sendTo()}, and the one that appears in `except:` for a
     * fan-out. It is a number rather than a handle because the connection lives in the server's
     * registry, not in this process: a connection outlives *every* request, including this one.
     */
    public readonly int $connection;

    /**
     * The client's request target, exactly as it sent it — `/ws?room=7&token=abc`.
     *
     * **Kept as one string rather than split**, because an application already knows how to read a
     * query string and the server has no business deciding which part of a URL it authenticates on.
     * {@see WebSocket::query()} is the convenience for the common case.
     */
    public readonly string $uri;

    /**
     * Which of the three events this is: {@see WebSocket::OPEN}, {@see WebSocket::MESSAGE} or
     * {@see WebSocket::CLOSE}.
     */
    public readonly string $event;

    /**
     * The message's bytes, or `''` for an `open` or a `close`.
     *
     * Binary messages arrive here unchanged, which is why this is a `string` and not decoded: PHP strings
     * are byte strings, and an application that expects JSON calls {@see WebSocket::json()}.
     */
    public readonly string $payload;

    /**
     * Whether the message arrived as a binary frame.
     *
     * Meaningful for {@see WebSocket::MESSAGE} only. It says what the client *sent*, so it is also the
     * right answer for that connection's own frame type on a reply — which the server applies without
     * asking.
     */
    public readonly bool $binary;

    /**
     * The subprotocol that was negotiated, or `null` when the endpoint names none.
     *
     * `null` and `''` are different answers: the first means the endpoint implements no named protocol,
     * the second cannot occur because a handshake offering none is refused by an endpoint that requires
     * one.
     */
    public readonly ?string $protocol;

    /**
     * The client's headers, with the names spelled the way it sent them.
     *
     * The same list an HTTP request carries, so a token in `Authorization` is read here exactly as it is
     * there. Lookup is case-insensitive through {@see WebSocket::header()}.
     *
     * @var list<array{0: string, 1: string}>
     */
    public readonly array $headers;

    /**
     * The user the server's `basic_auth` admitted the handshake for, or `''`.
     *
     * The same on every event of the connection: the handshake is the only request the client sends.
     */
    public readonly string $remoteUser;

    /**
     * The verified client certificate's subject DN, or `''` when the connection presented none.
     *
     * The same on every event of the connection, like {@see WebSocket::$remoteUser}.
     */
    public readonly string $clientCertSubject;

    /**
     * The verified client certificate's common name, or `''` when it has none.
     */
    public readonly string $clientCertCn;

    /**
     * The call plane, for the helpers below.
     *
     * Held rather than passed to each method so that `$socket->publish(...)` reads as one thing, and so
     * an application needs no second handle to reach a connection it is already holding.
     */
    private CallPlane $calls;

    /**
     * Constructed by the worker from a `REQUEST`'s head; not part of the public API.
     *
     * @param list<array{0: string, 1: string}> $headers
     *
     * @internal
     */
    public function __construct(
        CallPlane $calls,
        string $site,
        int $connection,
        string $uri,
        string $event,
        string $payload,
        bool $binary,
        ?string $protocol,
        array $headers,
        string $remoteUser = '',
        string $clientCertSubject = '',
        string $clientCertCn = '',
    ) {
        $this->calls = $calls;
        $this->site = $site;
        $this->connection = $connection;
        $this->uri = $uri;
        $this->event = $event;
        $this->payload = $payload;
        $this->binary = $binary;
        $this->protocol = $protocol;
        $this->headers = $headers;
        $this->remoteUser = $remoteUser;
        $this->clientCertSubject = $clientCertSubject;
        $this->clientCertCn = $clientCertCn;
    }

    /**
     * A header's value, case-insensitively, or `null` when the client did not send it.
     */
    public function header(string $name): ?string
    {
        foreach ($this->headers as [$key, $value]) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The query string's parameters, decoded.
     *
     * `parse_str` of the part after the first `?`, so a `?room=7` gives `['room' => '7']`. A repeated key
     * becomes the last value, which is what PHP does everywhere else and therefore what an application
     * already expects.
     *
     * @return array<string, string>
     */
    public function query(): array
    {
        $mark = strpos($this->uri, '?');
        if ($mark === false) {
            return [];
        }

        $parsed = [];
        parse_str(substr($this->uri, $mark + 1), $parsed);

        /** @var array<string, string> $parsed */
        return $parsed;
    }

    /**
     * The payload decoded as JSON, or `null` when it is not JSON.
     *
     * `null` rather than an exception: a text frame is not required to be JSON, and a handler that
     * threw on a malformed message would take the connection down for a client's mistake. An
     * application that *requires* JSON should check and {@see WebSocket::close()} with code `1008`.
     *
     * @return mixed
     */
    public function json(): mixed
    {
        if ($this->payload === '') {
            return null;
        }

        try {
            return json_decode($this->payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }

    /**
     * Send a message to **this** connection.
     *
     * `$binary` defaults to the type the peer last sent, which makes a reply to a text message a text
     * message without the handler having to say so. Pass it explicitly to send the other type.
     */
    public function send(string $payload, ?bool $binary = null): void
    {
        $this->sendTo($this->connection, $payload, $binary ?? $this->binary);
    }

    /**
     * Send a message to **another** connection, by id.
     *
     * The call is a `websocket.send` on the call plane, which means it costs a round trip to the server
     * and **no** PHP per recipient — a thousand sockets are reached from one handler invocation.
     *
     * An id that names a closed connection is not an error worth handling: connections close between a
     * handler reading an id and acting on it, and the server's refusal is the honest answer. The
     * exception {@see WebSocket::publish()} documents is the one worth catching.
     */
    public function sendTo(int $connection, string $payload, bool $binary = false): void
    {
        $this->calls->call('websocket.send', [
            'connection' => $connection,
            'data' => base64_encode($payload),
            'binary' => $binary,
        ]);
    }

    /**
     * Send a message to every connection in a channel, optionally skipping one.
     *
     * **The one call that makes this architecture worth having.** One producer, one `CALL`, N sockets
     * reached by the server's registry, **zero worker slots consumed** — where a process-per-connection
     * model would need a process to write each one.
     *
     * The answer names how many were reached and, in `closed`, which connections could not keep up and
     * are being closed with `1011`. An application that must know its broadcast was seen should read
     * that list rather than assume.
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
     * Join a channel, so a {@see WebSocket::publish()} reaches this connection.
     *
     * **Channel membership is the server's, not this object's.** It has to be: a `publish` from another
     * connection's handler, or from a cron script over `[rpc]`, has to see the membership this handler
     * established — so the list lives in the connection registry, where every publisher can reach it.
     * That is why this is a `CALL` and not a field.
     *
     * Joining a channel the connection is already in changes nothing, so a handler that re-authenticates
     * or retries cannot accumulate memberships.
     */
    public function join(string $channel): void
    {
        $this->calls->call('websocket.join', [
            'connection' => $this->connection,
            'channel' => $channel,
        ]);
    }

    /**
     * Leave a channel. Leaving a channel the connection is not in changes nothing.
     */
    public function leave(string $channel): void
    {
        $this->calls->call('websocket.leave', [
            'connection' => $this->connection,
            'channel' => $channel,
        ]);
    }

    /**
     * The channels this connection is in.
     *
     * @return list<string>
     */
    public function channels(): array
    {
        /** @var array{channels: list<string>} $answer */
        $answer = $this->calls->call('websocket.channelsOf', [
            'connection' => $this->connection,
        ]);

        return $answer['channels'];
    }

    /**
     * Close this connection with a code.
     *
     * The four codes an application may send are the ones that describe a *reason*: `1000` (normal),
     * `1001` (going away), `1008` (policy — the one to refuse a message with) and `1011` (internal). The
     * protocol's own codes are the server's to send, and `1005`/`1006` may not be sent at all.
     */
    public function close(int $code = 1000, string $reason = ''): void
    {
        $this->calls->call('websocket.close', [
            'connection' => $this->connection,
            'code' => $code,
            'reason' => $reason,
        ]);
    }

    /**
     * How many connections are in a channel, or in the whole deployment when `$channel` is `null`.
     *
     * A **count**, never a list. Who else is connected is not something this server tells an
     * application, and an application that needs it keeps it itself — in `[kv.*]`, in its own database,
     * wherever it already keeps per-user state.
     */
    public function connectionCount(?string $channel = null): int
    {
        $params = $channel === null ? [] : ['channel' => $channel];
        /** @var array{connections: int} $answer */
        $answer = $this->calls->call('websocket.connections', $params);

        return $answer['connections'];
    }

    /**
     * The channels this deployment has at least one connection in.
     *
     * @return list<string>
     */
    public function deploymentChannels(): array
    {
        /** @var array{channels: list<string>} $answer */
        $answer = $this->calls->call('websocket.channels', []);

        return $answer['channels'];
    }
}
