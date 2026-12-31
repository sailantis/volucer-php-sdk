<?php

declare(strict_types=1);

namespace Volucer;

/**
 * A channel that serves HTTP requests one at a time.
 *
 * Implemented by {@see Worker} (the pipe/socket protocol) and {@see EmbeddedTransport}
 * (an `embedded_language` worker lane). An adapter such as azera-volucer depends on this
 * interface so one HTTP loop serves both transports.
 */
interface Transport
{
    /**
     * Serve requests until the channel closes.
     *
     * The handler receives the request and this transport. Returning a `Response` or a
     * `StreamedResponse` sends it; a string is an HTML body; null uses captured output.
     *
     * @param callable(Request, static): (Response|StreamedResponse|string|null) $handler
     */
    public function run(callable $handler): void;

    /**
     * Emit a diagnostic outside any response.
     */
    public function emitLog(string $message, string $level = 'info'): void;
}
