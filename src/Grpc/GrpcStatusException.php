<?php

declare(strict_types=1);

namespace Volucer\Grpc;

use Volucer\GrpcResponse;

/**
 * Throw from a gRPC method to choose the status code the client receives.
 *
 * The whole point of the exception is the status code: Volucer carries the outcome
 * out of the application as a `grpc-status` header and moves it into the response
 * trailers, so an exception is how a handler says "this call failed, and here is the
 * code the client should see". Any other exception is reported as
 * {@see GrpcResponse::INTERNAL}, because a failure the application could not describe
 * is exactly what that code means.
 */
final class GrpcStatusException extends \RuntimeException
{
    public function __construct(
        string $message = '',
        private readonly int $statusCode = GrpcResponse::INTERNAL,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    public static function cancelled(string $message = 'Cancelled'): self
    {
        return new self($message, GrpcResponse::CANCELLED);
    }

    public static function unknown(string $message = 'Unknown'): self
    {
        return new self($message, GrpcResponse::UNKNOWN);
    }

    public static function invalidArgument(string $message = 'Invalid Argument'): self
    {
        return new self($message, GrpcResponse::INVALID_ARGUMENT);
    }

    public static function deadlineExceeded(string $message = 'Deadline Exceeded'): self
    {
        return new self($message, GrpcResponse::DEADLINE_EXCEEDED);
    }

    public static function notFound(string $message = 'Not Found'): self
    {
        return new self($message, GrpcResponse::NOT_FOUND);
    }

    public static function alreadyExists(string $message = 'Already Exists'): self
    {
        return new self($message, GrpcResponse::ALREADY_EXISTS);
    }

    public static function permissionDenied(string $message = 'Permission Denied'): self
    {
        return new self($message, GrpcResponse::PERMISSION_DENIED);
    }

    public static function resourceExhausted(string $message = 'Resource Exhausted'): self
    {
        return new self($message, GrpcResponse::RESOURCE_EXHAUSTED);
    }

    public static function failedPrecondition(string $message = 'Failed Precondition'): self
    {
        return new self($message, GrpcResponse::FAILED_PRECONDITION);
    }

    public static function aborted(string $message = 'Aborted'): self
    {
        return new self($message, GrpcResponse::ABORTED);
    }

    public static function outOfRange(string $message = 'Out of Range'): self
    {
        return new self($message, GrpcResponse::OUT_OF_RANGE);
    }

    public static function unimplemented(string $message = 'Unimplemented'): self
    {
        return new self($message, GrpcResponse::UNIMPLEMENTED);
    }

    public static function internal(string $message = 'Internal'): self
    {
        return new self($message, GrpcResponse::INTERNAL);
    }

    public static function unavailable(string $message = 'Unavailable'): self
    {
        return new self($message, GrpcResponse::UNAVAILABLE);
    }

    public static function unauthenticated(string $message = 'Unauthenticated'): self
    {
        return new self($message, GrpcResponse::UNAUTHENTICATED);
    }

    /**
     * The gRPC status code for this exception.
     */
    public function statusCode(): int
    {
        return $this->statusCode;
    }
}
