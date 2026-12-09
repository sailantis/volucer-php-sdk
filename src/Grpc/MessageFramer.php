<?php

declare(strict_types=1);

namespace Volucer\Grpc;

/**
 * gRPC's message framing: one compression-flag byte, a big-endian `u32` length,
 * then that many bytes.
 *
 * Volucer deliberately does not parse gRPC. It routes a call by path, hands the
 * worker the framed body the client sent, and relays the framed body the worker
 * returns. So the framing has to be undone somewhere before a protobuf message can
 * be parsed, and redone before a reply can be sent — and doing it here is what lets
 * a handler take and return plain message objects.
 *
 * Every method served this way is unary. Volucer's reply path buffers one message
 * and does not carry a server-streaming body, so a request frame that declares more
 * than one message is refused rather than silently answered with the first.
 */
final class MessageFramer
{
    /** One flag byte and a `u32` length. */
    public const HEADER_LEN = 5;

    /** The compression flag a client sets when the message is compressed. */
    private const FLAG_COMPRESSED = 0x01;

    /**
     * Unframe one request message.
     *
     * @throws GrpcStatusException when the body is not exactly one uncompressed message.
     */
    public static function unframe(string $body): string
    {
        if (strlen($body) < self::HEADER_LEN) {
            // An empty body is not an error: a method with no request fields is
            // still sent as a five-byte frame, but a client that sent nothing at
            // all means "the default message", which parses to an empty one.
            if ($body === '') {
                return '';
            }

            throw GrpcStatusException::invalidArgument(
                sprintf(
                    'a gRPC request must be a framed message: %d bytes is fewer than the %d-byte '
                    . 'frame header',
                    strlen($body),
                    self::HEADER_LEN,
                ),
            );
        }

        $flags = ord($body[0]);

        if (($flags & self::FLAG_COMPRESSED) !== 0) {
            // The server forwards the bytes untouched, so decompressing them here
            // would mean the adapter owning an encoding negotiation the application
            // never took part in.
            throw GrpcStatusException::unimplemented(
                'this service received a compressed gRPC message, which it cannot decode'
            );
        }

        /** @var array{1: int} $length */
        $length = unpack('N', substr($body, 1, 4));

        $message = substr($body, self::HEADER_LEN);

        if (strlen($message) !== $length[1]) {
            throw GrpcStatusException::invalidArgument(
                sprintf(
                    'a gRPC request frame declares %d message bytes but carries %d',
                    $length[1],
                    strlen($message),
                ),
            );
        }

        return $message;
    }

    /**
     * Frame one reply message for the client.
     *
     * The compression flag is always zero: the adapter never compresses, and the
     * server relays the bytes as given.
     */
    public static function frame(string $message): string
    {
        return "\x00" . pack('N', strlen($message)) . $message;
    }
}
