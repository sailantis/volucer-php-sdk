<?php

declare(strict_types=1);

/**
 * The gRPC service dispatcher: framing, message binding and status mapping.
 *
 * There is no protobuf runtime here — a message is any object with the two methods
 * protobuf's runtime provides. These tests use fake message classes shaped like one,
 * which is exactly the contract the dispatcher relies on.
 */

require __DIR__ . '/../autoload.php';
require __DIR__ . '/Assert.php';

use Volucer\Grpc\Context;
use Volucer\Grpc\GrpcStatusException;
use Volucer\Grpc\MessageFramer;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\Request;

/** A stand-in for a protoc-generated message: no protobuf needed, same wire shape. */
class FakeMessage
{
    public string $payload;

    public function __construct(string $payload = '')
    {
        $this->payload = $payload;
    }

    public function mergeFromString(string $bytes): void
    {
        $this->payload = $bytes;
    }

    public function serializeToString(): string
    {
        return $this->payload;
    }
}

final class EchoService
{
    public ?Context $seen = null;

    public function SayHello(Context $ctx, FakeMessage $in): FakeMessage
    {
        $this->seen = $ctx;

        return new FakeMessage('hello:' . $in->payload);
    }

    public function Helper(): void
    {
        // Not an RPC method: no parameters.
    }
}

final class FailingService
{
    public function NotFound(Context $ctx, FakeMessage $in): FakeMessage
    {
        throw GrpcStatusException::notFound('no such thing');
    }

    public function Boom(Context $ctx, FakeMessage $in): FakeMessage
    {
        throw new RuntimeException('kaboom');
    }
}

function call_request(string $path, string $body = '', array $headers = []): Request
{
    return new Request(
        method: 'POST',
        uri: $path,
        protocol: 'HTTP/2',
        headers: ['content-type' => 'application/grpc+proto', 'te' => 'trailers'] + $headers,
        remoteAddr: '192.0.2.10',
        scriptFilename: '/srv/app',
        https: true,
        body: $body,
    );
}

/** A dispatcher whose resolver records the class it was asked for. */
function recording_dispatcher(): array
{
    $record = new class {
        /** @var list<string> */
        public array $seen = [];
    };

    $dispatcher = new ServiceDispatcher(static function (string $class) use ($record): object {
        $record->seen[] = $class;

        return new $class();
    });

    return [$dispatcher, $record];
}

// ------------------------------------------------------------- framing
$dispatcher = new ServiceDispatcher(static fn (string $class): object => new $class());
$dispatcher->service('test.Echo', EchoService::class);
Assert::true($dispatcher->has('test.Echo'), 'a registered service is reported as present');
Assert::same(false, $dispatcher->has('test.Missing'), 'an unregistered service is not');

$reply = $dispatcher->handle(call_request('/test.Echo/SayHello', MessageFramer::frame('abc')));
Assert::true($reply->isOk(), 'a good call is ok, got status ' . $reply->status);
Assert::same(MessageFramer::frame('hello:abc'), $reply->payload, 'the reply is framed');

$reply = $dispatcher->handle(call_request('/test.Echo/SayHello', 'not-a-frame'));
Assert::same(3, $reply->status, 'an unframed body is INVALID_ARGUMENT');

$reply = $dispatcher->handle(call_request('/test.Echo/SayHello', "\x00\x00\x00\x00\x05ab"));
Assert::same(3, $reply->status, 'a truncated frame is INVALID_ARGUMENT');

$reply = $dispatcher->handle(call_request('/test.Echo/SayHello', "\x01\x00\x00\x00\x00"));
Assert::same(12, $reply->status, 'the compressed flag is UNIMPLEMENTED');

$reply = $dispatcher->handle(call_request('/test.Echo/SayHello', ''));
Assert::true($reply->isOk(), 'an empty body is the default message');

// ------------------------------------------------------------- routing
$reply = $dispatcher->handle(call_request('/other.Service/SayHello', ''));
Assert::same(12, $reply->status, 'an unregistered service is UNIMPLEMENTED');

$reply = $dispatcher->handle(call_request('/test.Echo/NoSuchMethod', ''));
Assert::same(12, $reply->status, 'an unregistered method is UNIMPLEMENTED');

$reply = $dispatcher->handle(call_request('/not-a-path', ''));
Assert::same(3, $reply->status, 'a path without /service/method is INVALID_ARGUMENT');

// ------------------------------------------------------------- status mapping
$reported = [];
$failing = new ServiceDispatcher(
    static fn (string $class): object => new $class(),
    static function (string $message, \Throwable $exception) use (&$reported): void {
        $reported[] = [$message, $exception];
    },
);
$failing->service('test.Fail', FailingService::class);

$reply = $failing->handle(call_request('/test.Fail/NotFound', MessageFramer::frame('x')));
Assert::same(5, $reply->status, 'a GrpcStatusException carries its code');
Assert::same('no such thing', $reply->reason, 'and its message');

$reply = $failing->handle(call_request('/test.Fail/Boom', MessageFramer::frame('x')));
Assert::same(13, $reply->status, 'an unexpected exception is INTERNAL');
Assert::same('the application failed while serving this call', $reply->reason, 'and hides the exception message');
Assert::same(1, count($reported), 'the unexpected exception is reported through the injected logger');
Assert::contains('kaboom', $reported[0][0], 'the report names the failure');

// ------------------------------------------------------------- resolution
[$resolving, $record] = recording_dispatcher();
$resolving->service('test.Echo', EchoService::class);
Assert::same(['EchoService'], $record->seen, 'the resolver is called with the class name');
$resolving->handle(call_request('/test.Echo/SayHello', MessageFramer::frame('x')));
Assert::same(['EchoService'], $record->seen, 'the handler is resolved once, at registration');

$instance = new EchoService();
$byInstance = new ServiceDispatcher(static function (): object {
    throw new RuntimeException('resolver must not run for an instance');
});
$byInstance->service('test.Echo', $instance);
$reply = $byInstance->handle(call_request('/test.Echo/SayHello', MessageFramer::frame('y')));
Assert::true($reply->isOk(), 'an instance is used as-is');

// ------------------------------------------------------------- context
$echo = new EchoService();
$ctx = new ServiceDispatcher(static function (): object {
    throw new RuntimeException('the resolver is not used for an instance');
});
$ctx->service('test.Echo', $echo);
$ctx->handle(call_request('/test.Echo/SayHello', MessageFramer::frame('z'), ['x-trace' => 'abc123']));
Assert::same('abc123', $echo->seen?->metadataValue('x-trace'), 'metadata reaches the handler');
Assert::same('192.0.2.10', $echo->seen?->peerAddress(), 'the peer address reaches the handler');
Assert::true($echo->seen?->isSecure() === true, 'the scheme reaches the handler');
Assert::same(['test.Echo', 'SayHello'], $echo->seen?->method(), 'method() reports service and method');

// Values are carried without touching the original.
$base = Context::fromRequest(call_request('/a.B/M'));
$carried = $base->withValue('k', 'v');
Assert::same('v', $carried->getValue('k'), 'withValue carries a value');
Assert::same(null, $base->getValue('k'), 'and leaves the original alone');

// ------------------------------------------------------------- registration errors
try {
    (new ServiceDispatcher(static fn (string $class): object => new $class()))
        ->service('test.Empty', stdClass::class);
    Assert::true(false, 'a class with no RPC methods is rejected');
} catch (InvalidArgumentException) {
    Assert::true(true, 'a class with no RPC methods is rejected');
}

exit(Assert::report('GrpcDispatchTest'));
