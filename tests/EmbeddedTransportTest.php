<?php

declare(strict_types=1);

/**
 * EmbeddedTransport behaviour with stubbed module functions.
 *
 * The stubs stand in for `volucer_php`'s `Volucer\Worker\*` functions and Envelope class,
 * defined only when the real module is absent so a run under the extension still works.
 */

namespace Volucer\Worker {

    if (!class_exists('Volucer\\Worker\\BodyException', false)) {
        class BodyException extends \RuntimeException
        {
        }
    }

    if (!class_exists('Volucer\\Worker\\Envelope', false)) {
        final class Envelope
        {
            /**
             * @param array<string, string> $headers
             * @param array<string, string> $server
             * @param list<string> $chunks
             */
            public function __construct(
                private readonly string $method,
                private readonly string $uri,
                private readonly array $headers,
                private readonly array $server,
                private readonly string $body = '',
                private readonly ?string $contentType = null,
                private array $chunks = [],
                private readonly bool $streamed = false,
                private readonly ?int $errorStatus = null,
            ) {
            }

            public function method(): string
            {
                return $this->method;
            }

            public function uri(): string
            {
                return $this->uri;
            }

            /** @return array<string, string> */
            public function headers(): array
            {
                return $this->headers;
            }

            /** @return array<string, string> */
            public function serverVars(): array
            {
                return $this->server;
            }

            public function contentType(): ?string
            {
                return $this->contentType;
            }

            public function bodyStreamed(): bool
            {
                return $this->streamed;
            }

            public function readBody(int $maxBytes = 65536): string|false
            {
                if ($this->errorStatus !== null) {
                    throw new BodyException('the request body could not be read', $this->errorStatus);
                }
                if ($this->chunks === []) {
                    return false;
                }

                return (string) array_shift($this->chunks);
            }

            public function body(): string
            {
                if ($this->errorStatus !== null) {
                    throw new BodyException('the request body could not be read', $this->errorStatus);
                }

                return $this->body;
            }
        }
    }

    if (!function_exists(__NAMESPACE__ . '\\take_request')) {
        /** @param list<Envelope> $envelopes */
        function embedded_test_reset(array $envelopes, bool $accept = true, bool $beginThrows = false): void
        {
            $GLOBALS['embedded_test'] = [
                'queue' => $envelopes,
                'sent' => [],
                'stream' => [],
                'accept' => $accept,
                'beginThrows' => $beginThrows,
            ];
        }

        function take_request(): ?Envelope
        {
            return array_shift($GLOBALS['embedded_test']['queue']);
        }

        function send_response(int $status, array $headers, string $body): void
        {
            $GLOBALS['embedded_test']['sent'][] = [
                'status' => $status,
                'headers' => $headers,
                'body' => $body,
            ];
        }

        function stream_begin(int $status, array $headers): bool
        {
            if ($GLOBALS['embedded_test']['beginThrows']) {
                throw new \RuntimeException('stream refused');
            }
            $GLOBALS['embedded_test']['stream'][] = ['begin', $status, $headers];

            return true;
        }

        function stream_write(string $chunk): bool
        {
            $GLOBALS['embedded_test']['stream'][] = ['write', $chunk];

            return $GLOBALS['embedded_test']['accept'];
        }

        function stream_end(bool $complete = true): void
        {
            $GLOBALS['embedded_test']['stream'][] = ['end', $complete];
        }
    }
}

namespace {

    require __DIR__ . '/../autoload.php';
    require __DIR__ . '/Assert.php';

    use Volucer\EmbeddedTransport;
    use Volucer\Request;
    use Volucer\Response;
    use Volucer\StreamedResponse;
    use Volucer\Worker\BodyException;
    use Volucer\Worker\Envelope;

    // Buffered request in, Response out (pair-list headers forwarded verbatim).
    \Volucer\Worker\embedded_test_reset([
        new Envelope(
            'GET',
            '/hello?x=1',
            ['Host' => 'example.test', 'X-Test' => 'yes'],
            [
                'SERVER_PROTOCOL' => 'HTTP/1.1',
                'REMOTE_ADDR' => '10.0.0.1',
                'SCRIPT_FILENAME' => '/app/index.php',
                'HTTPS' => 'on',
            ],
            'raw-body',
        ),
    ]);
    $seen = null;
    (new EmbeddedTransport())->run(static function (Request $request, EmbeddedTransport $transport) use (&$seen): Response {
        $seen = [
            $request->method,
            $request->uri,
            $request->protocol,
            $request->headers,
            $request->remoteAddr,
            $request->scriptFilename,
            $request->https,
            $request->body,
            $transport instanceof EmbeddedTransport,
        ];

        return new Response(201, [['Content-Type', 'text/plain'], ['Set-Cookie', 'a=1'], ['Set-Cookie', 'b=2']], 'hi');
    });
    Assert::same(
        ['GET', '/hello?x=1', 'HTTP/1.1', ['Host' => 'example.test', 'X-Test' => 'yes'], '10.0.0.1', '/app/index.php', true, 'raw-body', true],
        $seen,
        'the embedded envelope becomes a Request with its fields',
    );
    Assert::same(
        [[
            'status' => 201,
            'headers' => [['Content-Type', 'text/plain'], ['Set-Cookie', 'a=1'], ['Set-Cookie', 'b=2']],
            'body' => 'hi',
        ]],
        $GLOBALS['embedded_test']['sent'],
        'the Response reaches send_response with pair-list headers intact',
    );

    // Streamed multipart body: chunks feed Multipart, post/files reach the handler, body is empty.
    $boundary = 'BOUNDARY';
    $raw = "--{$boundary}\r\nContent-Disposition: form-data; name=\"field\"\r\n\r\nhello\r\n"
        . "--{$boundary}\r\nContent-Disposition: form-data; name=\"file\"; filename=\"a.txt\"\r\n"
        . "Content-Type: text/plain\r\n\r\nfile-bytes\r\n--{$boundary}--\r\n";
    $chunks = str_split($raw, 7);
    \Volucer\Worker\embedded_test_reset([
        new Envelope(
            'POST',
            '/upload',
            ['Content-Type' => "multipart/form-data; boundary={$boundary}"],
            ['SERVER_PROTOCOL' => 'HTTP/1.1'],
            '',
            "multipart/form-data; boundary={$boundary}",
            $chunks,
            true,
        ),
    ]);
    $upload = null;
    (new EmbeddedTransport())->run(static function (Request $request) use (&$upload): Response {
        $upload = [
            'post' => $request->post(),
            'files' => $request->files(),
            'body' => $request->body,
        ];

        return Response::text('ok');
    });
    Assert::same('hello', $upload['post']['field'] ?? null, 'the multipart text field is parsed');
    Assert::same('a.txt', $upload['files']['file']['name'] ?? null, 'the multipart file part is parsed');
    Assert::same(10, $upload['files']['file']['size'] ?? null, 'the multipart file size is parsed');
    Assert::same('', $upload['body'], 'the raw streamed multipart body is not retained');

    // Streamed response: begin -> write each non-empty chunk -> end(true).
    \Volucer\Worker\embedded_test_reset([
        new Envelope('GET', '/stream', [], []),
    ]);
    (new EmbeddedTransport())->run(static fn (): StreamedResponse => new StreamedResponse(
        ['a', '', 'b'],
        206,
        [['Content-Type', 'text/plain']],
    ));
    Assert::same(
        [
            ['begin', 206, [['Content-Type', 'text/plain']]],
            ['write', 'a'],
            ['write', 'b'],
            ['end', true],
        ],
        $GLOBALS['embedded_test']['stream'],
        'a StreamedResponse opens, writes non-empty chunks and ends complete',
    );
    Assert::same([], $GLOBALS['embedded_test']['sent'], 'a streamed response does not also use send_response');

    // Generator error mid-stream: end(false), lane continues.
    \Volucer\Worker\embedded_test_reset([
        new Envelope('GET', '/stream', [], []),
        new Envelope('GET', '/after', [], []),
    ]);
    $calls = 0;
    (new EmbeddedTransport())->run(static function () use (&$calls): Response|StreamedResponse {
        $calls++;
        if ($calls === 1) {
            return new StreamedResponse((static function (): \Generator {
                yield 'a';
                throw new \RuntimeException('boom');
            })());
        }

        return Response::text('second');
    });
    Assert::same(
        [['begin', 200, []], ['write', 'a'], ['end', false]],
        $GLOBALS['embedded_test']['stream'],
        'a generator failure after the head truncates the stream',
    );
    Assert::same('second', $GLOBALS['embedded_test']['sent'][0]['body'] ?? null, 'the lane keeps serving after a stream failure');

    // stream_write false (client gone) stops iteration and truncates.
    \Volucer\Worker\embedded_test_reset([
        new Envelope('GET', '/stream', [], []),
    ], accept: false);
    (new EmbeddedTransport())->run(static fn (): StreamedResponse => new StreamedResponse(['a', 'b']));
    Assert::same(
        [['begin', 200, []], ['write', 'a'], ['end', false]],
        $GLOBALS['embedded_test']['stream'],
        'a refused chunk stops the writer and marks the stream incomplete',
    );

    // BodyException while reading a streamed multipart body -> 413, handler not run.
    \Volucer\Worker\embedded_test_reset([
        new Envelope(
            'POST',
            '/upload',
            ['Content-Type' => "multipart/form-data; boundary={$boundary}"],
            [],
            '',
            "multipart/form-data; boundary={$boundary}",
            [],
            true,
            413,
        ),
    ]);
    $ran = false;
    (new EmbeddedTransport())->run(static function () use (&$ran): Response {
        $ran = true;

        return Response::text('should not run');
    });
    Assert::same(false, $ran, 'a body read error never reaches the handler');
    Assert::same(413, $GLOBALS['embedded_test']['sent'][0]['status'] ?? null, 'a too-large body is answered with 413');
    Assert::true(
        str_contains((string) ($GLOBALS['embedded_test']['sent'][0]['body'] ?? ''), 'could not be read'),
        'the body error message is the response body',
    );

    // Handler returning a string or null follows the Worker contract.
    \Volucer\Worker\embedded_test_reset([new Envelope('GET', '/s', [], [])]);
    (new EmbeddedTransport())->run(static fn (): string => 'plain');
    Assert::same('plain', $GLOBALS['embedded_test']['sent'][0]['body'] ?? null, 'a string return is an HTML body');
    Assert::same(200, $GLOBALS['embedded_test']['sent'][0]['status'] ?? null, 'a string return is 200');

    \Volucer\Worker\embedded_test_reset([new Envelope('GET', '/n', [], [])]);
    (new EmbeddedTransport())->run(static function (): void {
        echo 'echoed';
    });
    Assert::same('echoed', $GLOBALS['embedded_test']['sent'][0]['body'] ?? null, 'null uses captured output as the body');

    // BodyException is a RuntimeException with the HTTP status as code.
    Assert::true(is_subclass_of(BodyException::class, \RuntimeException::class), 'BodyException extends RuntimeException');

    if (Assert::$failures !== []) {
        foreach (Assert::$failures as $failure) {
            fwrite(STDERR, "FAIL {$failure}\n");
        }
        exit(1);
    }

    fwrite(STDOUT, 'ok   EmbeddedTransportTest (' . Assert::$passed . " assertions)\n");
    exit(0);
}
