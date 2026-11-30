<?php

declare(strict_types=1);

/**
 * The WebSocket surface a PHP application sees.
 *
 * A connection is not a process: the server owns the socket, parses the frames, and asks this worker
 * only when there is something to ask about. What this file pins is therefore not framing — that is
 * `volucer-websocket`'s own tests against RFC 6455's vectors — but the *shape* the application is handed,
 * and the calls its helpers make.
 *
 * A recording `CallPlane` stands in for the server, so every assertion below is about what an application
 * would send rather than about what this test's stub replies. That direction matters: the failure worth
 * catching is a helper that asks the wrong question, which a reply-shaped stub would confirm rather than
 * expose.
 */

require __DIR__ . '/../autoload.php';
require __DIR__ . '/Assert.php';

use Volucer\CallPlane;
use Volucer\WebSocket;
use Volucer\WebsocketClient;

/**
 * Records every call and answers with a shape the helpers can read.
 *
 * The answers are deliberately the *server's* shapes, copied from the namespace's own documentation, so
 * a helper that read the wrong key fails here rather than in a deployment.
 */
final class RecordingPlane implements CallPlane
{
    /** @var list<array{name: string, params: array<string, mixed>}> */
    public array $calls = [];

    public ?string $error = null;

    public bool $unknown = false;

    public function call(string $name, array $params = []): mixed
    {
        $this->calls[] = ['name' => $name, 'params' => $params];

        return match ($name) {
            'websocket.send' => ['delivered' => 1, 'closed' => []],
            'websocket.publish' => ['delivered' => 3, 'closed' => []],
            'websocket.close' => ['closing' => true],
            'websocket.join' => ['joined' => true],
            'websocket.leave' => ['left' => true],
            'websocket.channelsOf' => ['channels' => ['lobby', 'room-7']],
            'websocket.connections' => ['connections' => 42],
            'websocket.channels' => ['channels' => ['lobby', 'room-7']],
            default => null,
        };
    }

    public function lastCallError(): ?string
    {
        return $this->error;
    }

    public function lastCallWasUnknown(): bool
    {
        return $this->unknown;
    }

    /**
     * The single call recorded, or a failure naming how many there were.
     *
     * @return array{name: string, params: array<string, mixed>}
     */
    public function only(string $what): array
    {
        Assert::same(1, count($this->calls), "{$what} must make exactly one call");

        return $this->calls[0] ?? ['name' => '', 'params' => []];
    }
}

/** A connection the way the worker builds one from a request head. */
$socket = static function (RecordingPlane $plane, string $event = WebSocket::MESSAGE, string $payload = '', bool $binary = false): WebSocket {
    return new WebSocket(
        $plane,
        'example.com',
        17,
        '/ws?room=7&token=abc',
        $event,
        $payload,
        $binary,
        'chat.v1',
        [
            ['Authorization', 'Bearer t'],
            ['User-Agent', 'test'],
        ],
    );
};

// ---------------------------------------------------------------- the shape

$plane = new RecordingPlane();
$message = $socket($plane, WebSocket::MESSAGE, 'hello');

Assert::same('example.com', $message->site, 'the site travels with the event');
Assert::same(17, $message->connection, 'the connection id is the number the server logs');
Assert::same('/ws?room=7&token=abc', $message->uri, 'the handshake URI is kept whole');
Assert::same(WebSocket::MESSAGE, $message->event, 'the event names what happened');
Assert::same('hello', $message->payload, 'the body is the message, untouched');
Assert::same(false, $message->binary, 'a text message says so');
Assert::same('chat.v1', $message->protocol, 'the negotiated subprotocol is visible');

// **The client's own headers**, which is how an application authenticates once, at `open`, with the
// machinery it already has for an HTTP request. Case-insensitive, as HTTP requires.
Assert::same('Bearer t', $message->header('authorization'), 'a header is found case-insensitively');
Assert::same('test', $message->header('USER-AGENT'), 'and in any case at all');
Assert::same(null, $message->header('x-absent'), 'an absent header is null, not an empty string');

// The query is the URI's own, decoded — the server does not decide which part of a URL an application
// authenticates on.
$query = $message->query();
Assert::same('7', $query['room'] ?? null, 'the query is decoded');
Assert::same('abc', $query['token'] ?? null, 'and every parameter is there');

// ---------------------------------------------------------------- binary and JSON

$binary = $socket($plane, WebSocket::MESSAGE, "\x00\x01\x02", true);
Assert::same(true, $binary->binary, 'a binary frame is flagged');
Assert::same("\x00\x01\x02", $binary->payload, 'and its bytes are not reinterpreted');
Assert::same(null, $binary->json(), 'so a non-JSON payload decodes to null rather than throwing');

$json = $socket($plane, WebSocket::MESSAGE, '{"text":"hi","n":1}');
Assert::same(['text' => 'hi', 'n' => 1], $json->json(), 'a JSON payload decodes to its array');
Assert::same(null, $socket($plane, WebSocket::MESSAGE, '{bad json')->json(), 'and a malformed one is null');

// ---------------------------------------------------------------- the helper calls

$plane = new RecordingPlane();
$socket($plane, WebSocket::MESSAGE, 'hello')->send('pong');
$sent = $plane->only('send');
Assert::same('websocket.send', $sent['name'], 'a reply is a directed send');
Assert::same(17, $sent['params']['connection'] ?? null, 'to this connection');
Assert::same(base64_encode('pong'), $sent['params']['data'] ?? null, 'with the payload base64-encoded');
Assert::same(false, $sent['params']['binary'] ?? null, 'and the type the peer sent');

$plane = new RecordingPlane();
$socket($plane, WebSocket::MESSAGE, 'hello')->send('pong', binary: true);
$sent = $plane->only('send with an explicit type');
Assert::same(true, $sent['params']['binary'] ?? null, 'an explicit type overrides the peer\'s');

$plane = new RecordingPlane();
$socket($plane)->sendTo(99, 'hi');
$sent = $plane->only('sendTo');
Assert::same(99, $sent['params']['connection'] ?? null, 'a directed send names another connection');

// **The call that makes the architecture worth having**: one invocation, N sockets, no PHP per
// recipient. The `except` is the chat handler's own message not being echoed to itself.
$plane = new RecordingPlane();
$answer = $socket($plane)->publish('lobby', 'news', except: 17);
$sent = $plane->only('publish');
Assert::same('websocket.publish', $sent['name'], 'a broadcast names a channel, not a site');
Assert::same('lobby', $sent['params']['channel'] ?? null, 'the channel is what an application reasons about');
Assert::same(17, $sent['params']['except'] ?? null, 'and the sender can be skipped');
Assert::same(3, $answer['delivered'], 'the answer says how many were reached');
Assert::same([], $answer['closed'], 'and which could not keep up');

$plane = new RecordingPlane();
$socket($plane)->publish('lobby', 'news');
$sent = $plane->only('publish without an except');
Assert::same(false, array_key_exists('except', $sent['params']), 'an absent except is absent, not zero');

$plane = new RecordingPlane();
$socket($plane)->join('lobby');
$sent = $plane->only('join');
Assert::same('websocket.join', $sent['name'], 'membership is the server\'s, so it is a call');
Assert::same('lobby', $sent['params']['channel'] ?? null, 'naming the channel');

$plane = new RecordingPlane();
$socket($plane)->leave('lobby');
Assert::same('websocket.leave', $plane->only('leave')['name'], 'leaving likewise');

$plane = new RecordingPlane();
Assert::same(['lobby', 'room-7'], $socket($plane)->channels(), 'the channels come from the registry');
Assert::same('websocket.channelsOf', $plane->only('channels')['name'], 'per connection');

// The four codes an application may send. `1008` is the one to refuse a message with; `1005`/`1006` may
// not be sent at all, and the server refuses them by name rather than passing them through.
$plane = new RecordingPlane();
$socket($plane)->close(1008);
$closed = $plane->only('close');
Assert::same(1008, $closed['params']['code'] ?? null, 'a refusal is code 1008');

$plane = new RecordingPlane();
$socket($plane)->close();
Assert::same(1000, $plane->only('close with no code')['params']['code'] ?? null, 'the default is a normal close');

// A **count**, never a list: who else is connected is not something this server tells an application.
$plane = new RecordingPlane();
Assert::same(42, $socket($plane)->connectionCount(), 'a count is answered');
Assert::same('websocket.connections', $plane->only('connectionCount')['name'], 'from the namespace');

Assert::same(
    ['lobby', 'room-7'],
    $socket($plane)->deploymentChannels(),
    'the deployment\'s channels are a list of *names*, not of connections',
);

// ---------------------------------------------------------------- the rpc client

// A process with **no worker slot at all** ? a cron script, a queue consumer ? reaches the same
// namespace through `[rpc]`. The shape differs in one way that matters: it names what it reaches,
// because it has no connection of its own.
$plane = new RecordingPlane();
$client = new WebsocketClient($plane);

$sent = $client->publish('lobby', 'the market opened');
$call = $plane->only('a broadcast from a process with no connection');
Assert::same('websocket.publish', $call['name'], 'the same namespace a worker uses');
Assert::same('lobby', $call['params']['channel'] ?? null, 'naming the channel');
Assert::same(3, $sent['delivered'], 'and the answer is the count');

$plane = new RecordingPlane();
$client = new WebsocketClient($plane);
$client->send(42, 'hi', binary: true);
$call = $plane->only('a directed send from a process with no connection');
Assert::same(42, $call['params']['connection'] ?? null, 'it names the connection, having none of its own');
Assert::same(true, $call['params']['binary'] ?? null, 'and the frame type');

$plane = new RecordingPlane();
Assert::same(42, (new WebsocketClient($plane))->connections(), 'a count is answered here too');
Assert::same(
    ['lobby', 'room-7'],
    (new WebsocketClient($plane))->channels(),
    'and the deployment\'s channels',
);

// **The namespace is shared, so the two clients cannot disagree.** A broadcast from a worker and one from
// a cron script go to the same registry, which is the whole reason a push from outside a request is not a
// second mechanism.
$planeA = new RecordingPlane();
$planeB = new RecordingPlane();
$socket($planeA)->publish('lobby', 'x');
(new WebsocketClient($planeB))->publish('lobby', 'x');
Assert::same(
    $planeA->calls[0]['name'],
    $planeB->calls[0]['name'],
    'the worker and the rpc client call the same method',
);
Assert::same(
    $planeA->calls[0]['params'],
    $planeB->calls[0]['params'],
    'with the same parameters, so a registry cannot tell them apart ? which is the point',
);

// ---------------------------------------------------------------- summary

if (Assert::$failures !== []) {
    foreach (Assert::$failures as $failure) {
        fwrite(STDERR, "FAIL {$failure}\n");
    }
    fwrite(STDERR, sprintf("%d assertion(s) failed\n", count(Assert::$failures)));
    exit(1);
}

fwrite(STDOUT, sprintf("ok %d assertions\n", Assert::$passed));
