<?php

declare(strict_types=1);

/**
 * Drive `example/serve-grpc.php` with no gRPC client, and no server either.
 *
 *     php example/grpc-client.php
 *
 * A real gRPC client needs the `grpc` extension, which is a C client library, and
 * a real deployment needs the server. Neither is required to see this work: the
 * example worker speaks the volucer protocol over stdin/stdout, so this script can
 * be the other end of that pipe. It writes the handshake and a `REQUEST` frame,
 * reads the answer, and decodes it — which is also the honest demonstration that
 * the dispatcher produces what a client would parse.
 *
 * Run it after `composer install` and `protoc`, like the worker it drives: the
 * messages are real protobuf messages, so the runtime that decodes them is the same
 * one the service needs.
 *
 * What it exercises, in order:
 *
 *  1. `HELLO` / `HELLO_ACK` — the handshake, including what this worker claims it
 *     can do.
 *  2. A successful call: framed protobuf in, framed protobuf out, `grpc-status: 0`.
 *  3. A call the handler answers with a status instead: `grpc-status: 7` (permission
 *     denied) and no message body — still HTTP 200, because gRPC reads the result
 *     from the trailers.
 *  4. A call to a method nobody registered: `UNIMPLEMENTED`, with the implemented
 *     method names in the reason.
 *  5. An HTTP request reaching a gRPC-only worker: the 404 that says by name that
 *     this process has no routes.
 *
 * Point this at the example worker, which is the default:
 *
 *     php example/grpc-client.php
 *
 * ...or at any worker file, to check it answers the same way:
 *
 *     php example/grpc-client.php example/worker.php
 */

// The Composer autoloader. It maps all three namespaces the example needs:
// `Volucer\` (the SDK), `Greeter\` and `GPBMetadata\` (the generated messages),
// and — through the `google/protobuf` dev dependency — the runtime those messages
// extend. `composer install` is what makes a generated class constructible at all.
$composer = __DIR__ . '/../vendor/autoload.php';

if (!is_file($composer)) {
    fwrite(STDERR, "Install the dependencies first:\n\n"
        . "    composer install\n\n");
    exit(1);
}

require $composer;

use Greeter\V1\HelloReply;
use Greeter\V1\HelloRequest;
use Volucer\Frame;
use Volucer\Header;
use Volucer\MessageType;

$workerFile = $argv[1] ?? __DIR__ . '/serve-grpc.php';
$service = 'greeter.v1.Greeter';

if (!class_exists(HelloRequest::class)) {
    fwrite(STDERR, "The generated message classes are missing. Regenerate them:\n\n"
        . "    protoc --php_out=example/gen example/grpc.proto\n\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// One call: spawn the worker, hand it a request, read the answer.
// ---------------------------------------------------------------------------

/**
 * Frame one protobuf message the way a gRPC client does.
 *
 * One compression-flag byte (zero: uncompressed), a big-endian `u32` length, then
 * the message. The SDK ships `MessageFramer` for this, and using it here would be
 * the shorter line — but writing it out is the point of the example: this is the
 * entire gRPC-specific part of the request body, and it is five bytes of prefix.
 */
function frame_message(string $message): string
{
    return "\x00" . pack('N', strlen($message)) . $message;
}

/**
 * Run one request through a fresh worker process and return what came back.
 *
 * A fresh process per call, rather than one long-lived worker, because a script
 * that spawns it has to close stdin to make the loop end — and a test that can
 * start and stop a worker is easier to reason about than one that keeps a process
 * around between assertions.
 *
 * @param array<string, mixed> $metadata The REQUEST head, as the server writes it.
 * @return array{head: array<string, mixed>, headers: array<string, string>, body: string, status: int}
 */
function call(string $workerFile, array $metadata): array
{
    $metadata += ['body_len' => strlen((string) ($metadata['body'] ?? ''))];

    $wire = (new Frame(
        MessageType::HELLO,
        0,
        json_encode(['protocol_version' => Header::PROTOCOL_VERSION], JSON_THROW_ON_ERROR),
        Header::FLAG_LAST,
    ))->encode();

    $body = (string) ($metadata['body'] ?? '');
    unset($metadata['body']);

    $wire .= (new Frame(
        MessageType::REQUEST,
        1,
        json_encode($metadata, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        Header::FLAG_LAST,
    ))->encode();

    if ($body !== '') {
        $wire .= (new Frame(MessageType::BODY, 1, $body, Header::FLAG_LAST))->encode();
    }

    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($workerFile);

    $pipes = [];
    $process = proc_open($command, [
        0 => ['pipe', 'r'],   // protocol in
        1 => ['pipe', 'w'],   // protocol out
        2 => ['pipe', 'w'],   // the worker's stderr, for diagnostics
    ], $pipes);

    if (!is_resource($process)) {
        throw new RuntimeException('could not start ' . $workerFile);
    }

    // The whole exchange is written up front and stdin is closed, so the worker
    // reads everything, answers, and exits on end-of-file. That is a legal
    // exchange — the protocol is a stream, not a lock-step ping-pong.
    fwrite($pipes[0], $wire);
    fclose($pipes[0]);

    $answer = ['head' => [], 'headers' => [], 'body' => '', 'status' => 0];
    $offset = 0;
    $buffer = '';

    while (!feof($pipes[1])) {
        $chunk = fread($pipes[1], 65536);

        if ($chunk === false || $chunk === '') {
            continue;
        }

        $buffer .= $chunk;

        // Parse every complete frame in the buffer; a read may end mid-frame.
        while ($offset + Header::HEADER_LEN <= strlen($buffer)) {
            $header = Header::decode(substr($buffer, $offset, Header::HEADER_LEN));

            if ($offset + Header::HEADER_LEN + $header->payloadLen > strlen($buffer)) {
                break;
            }

            $offset += Header::HEADER_LEN;
            $payload = substr($buffer, $offset, $header->payloadLen);
            $offset += $header->payloadLen;

            switch ($header->messageType) {
                case MessageType::HELLO_ACK:
                    $answer['head'] = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    break;

                case MessageType::RESPONSE:
                    /** @var array{status: int, headers: list<array{0: string, 1: string}>} $head */
                    $head = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    $answer['status'] = $head['status'];

                    foreach ($head['headers'] as [$name, $value]) {
                        $answer['headers'][strtolower($name)] = $value;
                    }
                    break;

                case MessageType::BODY:
                    $answer['body'] .= $payload;
                    break;

                case MessageType::LOG:
                    /** @var array{level: string, message: string} $log */
                    $log = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                    fwrite(STDERR, "  [worker {$log['level']}] {$log['message']}\n");
                    break;
            }
        }

        $buffer = substr($buffer, $offset);
        $offset = 0;
    }

    $stderr = stream_get_contents($pipes[2]) ?: '';
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);

    if ($stderr !== '') {
        // The worker's own diagnostics. A worker that failed to boot says so here,
        // which is the only place it can: stdout is the protocol.
        fwrite(STDERR, $stderr);
    }

    return $answer;
}

/** Unframe one reply message. */
function unframe_message(string $framed): string
{
    if (strlen($framed) < 5) {
        throw new RuntimeException('the reply is shorter than a gRPC frame header: ' . bin2hex($framed));
    }

    /** @var array{1: int} $length */
    $length = unpack('N', substr($framed, 1, 4));
    $message = substr($framed, 5);

    if (strlen($message) !== $length[1]) {
        throw new RuntimeException(sprintf(
            'the reply frame declares %d message bytes but carries %d',
            $length[1],
            strlen($message),
        ));
    }

    return $message;
}

/** The metadata a gRPC call arrives with. */
function grpc_metadata(string $workerFile, string $path, string $framedBody, array $headers = []): array
{
    return [
        'method' => 'POST',
        'uri' => $path,
        'protocol' => 'HTTP/2',
        'headers' => [
            ['content-type', 'application/grpc+proto'],
            ['te', 'trailers'],
            ...$headers,
        ],
        'remote_addr' => '127.0.0.1',
        'script_filename' => $workerFile,
        'https' => false,
        'body' => $framedBody,
    ];
}

function ok(bool $condition, string $what): void
{
    echo $condition ? "  ok   " : "  FAIL ", $what, "\n";

    if (!$condition) {
        exit(1);
    }
}

// ---------------------------------------------------------------------------
// 1. The handshake
//
// Before any request, the worker says who it is and what it can do. Both halves
// matter: a server that knows the protocol version can refuse a worker it cannot
// speak to at boot rather than on the first request, and the capability flags are
// how a feature can be added to a live protocol without a second version.
// ---------------------------------------------------------------------------
echo "worker: {$workerFile}\n\n";

$first = call($workerFile, grpc_metadata($workerFile, '/' . $service . '/SayHello', frame_message((new HelloRequest())->serializeToString())));

echo "handshake\n";
ok(($first['head']['protocol_version'] ?? null) === Header::PROTOCOL_VERSION, 'protocol_version is ' . Header::PROTOCOL_VERSION);
ok(isset($first['head']['pid']), 'the worker reports its pid (' . ($first['head']['pid'] ?? '?') . ')');
echo '  --   capabilities: stream_request_body=' . var_export($first['head']['stream_request_body'] ?? null, true)
    . ' answers_ping=' . var_export($first['head']['answers_ping'] ?? null, true)
    . ' no_checksum=' . var_export($first['head']['no_checksum'] ?? null, true) . "\n\n";

// ---------------------------------------------------------------------------
// 2. A successful call
// ---------------------------------------------------------------------------
$request = new HelloRequest(['name' => 'ada', 'excitement' => 2]);

$answer = call($workerFile, grpc_metadata(
    $workerFile,
    '/' . $service . '/SayHello',
    frame_message($request->serializeToString()),
    [['x-trace-id', 'abc123'], ['x-tenant', 'acme']],
));

echo "SayHello\n";
ok($answer['status'] === 200, 'the HTTP status is 200 (gRPC reports the outcome in trailers)');
ok(($answer['headers']['grpc-status'] ?? null) === '0', 'grpc-status is 0');
ok(($answer['headers']['content-type'] ?? '') === 'application/grpc+proto', 'content-type is application/grpc+proto');
ok(!isset($answer['headers']['grpc-message']), 'a success has no grpc-message');

$reply = new HelloReply();
$reply->mergeFromString(unframe_message($answer['body']));

echo '  --   message: ', $reply->getMessage(), "\n";
ok(str_contains($reply->getMessage(), 'Hello ada!!'), 'the name and excitement survived the round trip');
ok(str_contains($reply->getMessage(), 'trace=abc123'), 'call metadata reached the handler');
ok(str_contains($reply->getMessage(), 'tenant=acme'), 'and so did a second metadata value');
ok($reply->getServedAtMs() > 0, 'the reply carries a second field, so this is not a string echo');
echo "\n";

// ---------------------------------------------------------------------------
// 3. A call the handler refuses
// ---------------------------------------------------------------------------
$answer = call($workerFile, grpc_metadata(
    $workerFile,
    '/' . $service . '/Refuse',
    frame_message((new HelloRequest(['name' => 'bob']))->serializeToString()),
));

echo "Refuse\n";
ok($answer['status'] === 200, 'a failed call is still HTTP 200');
ok(($answer['headers']['grpc-status'] ?? null) === '7', 'grpc-status is 7 (PERMISSION_DENIED)');
ok(($answer['headers']['grpc-message'] ?? '') === 'this example refuses everyone: bob', 'the reason is in grpc-message');
ok($answer['body'] === '', 'a failed call carries no message');
echo "\n";

// ---------------------------------------------------------------------------
// 4. A method nobody registered
//
// The dispatcher answers this itself, and the reason names what *is* implemented —
// which is the difference between a caller that can fix its call and one that has
// to guess.
// ---------------------------------------------------------------------------
$answer = call($workerFile, grpc_metadata(
    $workerFile,
    '/' . $service . '/NoSuchMethod',
    frame_message((new HelloRequest(['name' => 'ada']))->serializeToString()),
));

echo "NoSuchMethod\n";
ok(($answer['headers']['grpc-status'] ?? null) === '12', 'grpc-status is 12 (UNIMPLEMENTED)');
echo '  --   reason: ', $answer['headers']['grpc-message'] ?? '(none)', "\n\n";

// ---------------------------------------------------------------------------
// 5. An HTTP request reaching a gRPC-only worker
//
// The same process serves both protocols, so this is not a special case in the
// worker — but this particular worker has no routes, and says so by name.
// ---------------------------------------------------------------------------
$answer = call($workerFile, [
    'method' => 'GET',
    'uri' => '/nope',
    'protocol' => 'HTTP/1.1',
    'headers' => [['Host', 'example.test']],
    'remote_addr' => '127.0.0.1',
    'script_filename' => '',
    'https' => false,
    'body' => '',
]);

echo "HTTP request\n";
ok($answer['status'] === 404, 'the status is 404');
ok(!isset($answer['headers']['grpc-status']), 'and it is not answered as a gRPC call');
echo '  --   body: ', trim($answer['body']), "\n\n";

echo "all checks passed\n";
