<?php

declare(strict_types=1);

namespace Volucer;

use Volucer\Worker\BodyException;
use Volucer\Worker\Envelope;

/**
 * Transport for a volucer `embedded_language` worker lane.
 *
 * The interpreter runs inside volucer's process: the module hands out requests with
 * `\Volucer\Worker\take_request()` and accepts responses with `send_response()` /
 * `stream_begin()`/`stream_write()`/`stream_end()`. Only ordinary HTTP requests are served
 * here; gRPC, WebSocket events and `call()` live on the pipe {@see Worker}.
 */
final class EmbeddedTransport implements Transport
{
    public function __construct()
    {
        if (!\function_exists('Volucer\\Worker\\take_request') || !\function_exists('Volucer\\Worker\\send_response')) {
            throw new ProtocolException(
                'EmbeddedTransport needs the volucer embedded module; start the process as an '
                . 'embedded_language worker lane',
            );
        }
    }

    /**
     * @param callable(Request, self): (Response|StreamedResponse|string|null) $handler
     */
    public function run(callable $handler): void
    {
        while (($envelope = \Volucer\Worker\take_request()) !== null) {
            $multipart = null;
            try {
                try {
                    [$request, $multipart] = $this->buildRequest($envelope);
                    $response = $this->dispatch($handler, $request);
                } catch (BodyException $error) {
                    $status = \in_array($error->getCode(), [413, 408, 502], true) ? $error->getCode() : 502;
                    $response = Response::text($error->getMessage(), $status);
                } catch (\Throwable $error) {
                    $this->diagnose($error);
                    $response = Response::text("Internal Server Error\n", 500);
                }
            } finally {
                $multipart?->cleanup();
            }
            try {
                $this->send($response);
            } catch (\Throwable $error) {
                $this->emitLog('unhandled error while sending: ' . $error->getMessage(), 'error');
            }
        }
    }

    public function emitLog(string $message, string $level = 'info'): void
    {
        error_log(sprintf('[%s] %s', $level, $message));
    }

    /**
     * @return array{0: Request, 1: ?Multipart}
     */
    private function buildRequest(Envelope $envelope): array
    {
        $server = $envelope->serverVars();
        $contentType = $envelope->contentType();
        $post = [];
        $files = [];
        $body = '';
        $multipart = null;

        if ($envelope->bodyStreamed() && $contentType !== null && Multipart::isMultipart($contentType)) {
            $multipart = new Multipart($contentType);
            while (($chunk = $envelope->readBody()) !== false) {
                $multipart->feed($chunk);
            }
            $multipart->finish();
            $post = $multipart->post();
            $files = $multipart->files();
        } else {
            $body = $envelope->body();
        }

        $https = $server['HTTPS'] ?? '';

        return [
            new Request(
                method: $envelope->method(),
                uri: $envelope->uri(),
                protocol: $server['SERVER_PROTOCOL'] ?? 'HTTP/1.1',
                headers: $envelope->headers(),
                remoteAddr: $server['REMOTE_ADDR'] ?? '',
                scriptFilename: $server['SCRIPT_FILENAME'] ?? '',
                https: $https !== '' && strtolower($https) !== 'off',
                body: $body,
                server: $server,
                post: $post,
                files: $files,
            ),
            $multipart,
        ];
    }

    /**
     * @param callable(Request, self): (Response|StreamedResponse|string|null) $handler
     */
    private function dispatch(callable $handler, Request $request): Response|StreamedResponse
    {
        $level = ob_get_level();
        ob_start();
        try {
            $result = $handler($request, $this);
        } finally {
            $captured = '';
            while (ob_get_level() > $level) {
                $captured = (string) ob_get_clean() . $captured;
            }
        }

        if ($result instanceof Response || $result instanceof StreamedResponse) {
            return $result;
        }
        if (\is_string($result)) {
            return Response::html($result);
        }
        if ($result === null) {
            return Response::html($captured);
        }

        throw new ProtocolException(
            'a transport handler must return a Response, a StreamedResponse, a string or null, got '
            . get_debug_type($result),
        );
    }

    private function send(Response|StreamedResponse $response): void
    {
        if ($response instanceof Response) {
            \Volucer\Worker\send_response($response->status, $response->headers, $response->body);

            return;
        }

        try {
            \Volucer\Worker\stream_begin($response->status, $response->headers);
        } catch (\Throwable) {
            $body = '';
            foreach ($response->stream() as $chunk) {
                $body .= $chunk;
            }
            \Volucer\Worker\send_response($response->status, $response->headers, $body);

            return;
        }

        $complete = true;
        try {
            foreach ($response->stream() as $chunk) {
                if ($chunk === '') {
                    continue;
                }
                if (!\Volucer\Worker\stream_write($chunk)) {
                    $complete = false;
                    break;
                }
            }
        } catch (\Throwable $error) {
            $complete = false;
            $this->diagnose($error);
        } finally {
            \Volucer\Worker\stream_end($complete);
        }
    }

    private function diagnose(\Throwable $error): void
    {
        $this->emitLog(sprintf(
            'uncaught %s: %s in %s:%d',
            $error::class,
            $error->getMessage(),
            $error->getFile(),
            $error->getLine(),
        ), 'error');
    }
}
