<?php

declare(strict_types=1);

/**
 * A gRPC service, served from a volucer worker.
 *
 * The whole path, end to end, with nothing invented:
 *
 *     protoc --php_out=example/gen example/grpc.proto
 *     php example/serve-grpc.php
 *
 * The second line waits, because a worker speaks the volucer protocol rather than
 * HTTP. Point a `worker` backend at this file — the TOML is at the bottom of this
 * comment — and a gRPC client reaches it. With no client handy, the companion
 * `example/grpc-client.php` speaks the protocol directly, so you can see a reply
 * without installing anything either.
 *
 * **What the SDK does and what the server does** is the thing worth seeing here.
 * The server never parses gRPC: it routes `/package.Service/Method` by path, hands
 * the worker the framed message bytes the client sent, and moves the worker's
 * `grpc-status` and `grpc-message` headers into the trailer section, where a gRPC
 * client reads them. Everything between the framed bytes and your method is the
 * dispatcher's job, and everything below is what is left for an application: a
 * method, a message type, and nothing about the wire.
 *
 * **Protobuf is optional for the SDK, not for this example.** `google/protobuf`
 * (Composer) and `ext-protobuf` (a PHP extension) both provide the runtime that a
 * `protoc`-generated class needs. The SDK itself imports neither — it only requires
 * `mergeFromString()` and `serializeToString()` on the objects a handler declares —
 * so an application that serves only HTTP installs no codec at all. A worker that
 * serves *messages* needs one, which is why `google/protobuf` is a dev dependency
 * here and `composer install` is the first step.
 */

use Greeter\V1\HelloReply;
use Greeter\V1\HelloRequest;
use Volucer\Grpc\Context;
use Volucer\Grpc\GrpcStatusException;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\Request;
use Volucer\Response;
use Volucer\Worker;

// ---------------------------------------------------------------------------
// 1. Load the generated classes
//
// The Composer autoloader maps all three namespaces this example needs:
// `Volucer\` (the SDK), `Greeter\` and `GPBMetadata\` (the generated messages), and
// — through the `google/protobuf` dev dependency — the runtime those messages
// extend. `composer install` is what makes a generated class constructible.
//
// `GPBMetadata\…` is the descriptor table `protoc` emits beside each message
// class; it is loaded lazily by the runtime, on the first message of the file.
// ---------------------------------------------------------------------------
$composer = __DIR__ . '/../vendor/autoload.php';

if (!is_file($composer)) {
    fwrite(STDERR, "Install the dependencies first:\n\n"
        . "    composer install\n\n");
    exit(1);
}

require $composer;

if (!class_exists(HelloRequest::class)) {
    fwrite(STDERR, "The generated message classes are missing. Regenerate them:\n\n"
        . "    protoc --php_out=example/gen example/grpc.proto\n\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// 2. The service
//
// A handler is an ordinary class. It does not implement an interface — a
// `protoc` plugin's `GreeterInterface` declares *its* framework's context type as
// the first parameter, so no adapter could satisfy it. The dispatcher matches on
// the shape of the method instead: `(Context $ctx, Req $in): Reply`, where `Req`
// and `Reply` are message classes.
//
// The service name in `$dispatcher->service()` is the call path's first segment,
// which `protoc` builds from the proto `package` and `service` — see
// `GreeterService::NAME` below.
// ---------------------------------------------------------------------------
final class GreeterService
{
    /**
     * `greeter.v1` (the proto package) `.` `Greeter` (the proto service).
     *
     * This is the string the client puts in the path, and the string the backend
     * must be allowed to route — all three have to agree, and they are one value
     * written three times.
     */
    public const NAME = 'greeter.v1.Greeter';

    /**
     * The one RPC.
     *
     * Everything about the wire is already done by the time this runs: the frame
     * is stripped, the request message is parsed, and the reply it returns is
     * serialised and framed for the client. `$ctx` is where the call's metadata
     * lives — the client's headers, minus the HTTP envelope — and it is also how a
     * handler sees the peer address, cookies and TLS state, none of which a
     * worker's SAPI would otherwise provide.
     */
    public function SayHello(Context $ctx, HelloRequest $in): HelloReply
    {
        $name = $in->getName();

        // A status a client reads. Throwing is how a handler chooses one; any
        // other exception becomes `INTERNAL` and is logged rather than sent, so
        // the two are deliberately different ways of saying "this failed".
        if ($name === '') {
            throw GrpcStatusException::invalidArgument('name must not be empty');
        }

        // Metadata is the client's own headers. A real service would use it for a
        // trace id, a tenant, or an authorization token; here it is echoed back so
        // you can see it survive the hop.
        $trace = $ctx->metadataValue('x-trace-id') ?? 'none';
        $tenant = $ctx->metadataValue('x-tenant') ?? 'none';

        $excitement = max(1, $in->getExcitement());
        $message = sprintf(
            'Hello %s%s (trace=%s tenant=%s peer=%s)',
            $name,
            str_repeat('!', $excitement),
            $trace,
            $tenant,
            $ctx->peerAddress(),
        );

        return new HelloReply([
            'message' => $message,
            'served_at_ms' => (int) round(microtime(true) * 1000),
        ]);
    }

    /**
     * A method that answers with a status instead of a message.
     *
     * Kept separate from `SayHello` because the two are different outcomes on the
     * wire: this one has `grpc-status: 7` in the trailers and no message body, and
     * it is worth seeing that a failed call still arrives as HTTP 200. gRPC reports
     * every outcome in the trailer section, so a 500 here would be a status the
     * client cannot read.
     */
    public function Refuse(Context $ctx, HelloRequest $in): HelloReply
    {
        throw GrpcStatusException::permissionDenied('this example refuses everyone: ' . $in->getName());
    }
}

// ---------------------------------------------------------------------------
// 3. The dispatcher
//
// Two seams are injected, and they are the reason this class is in the SDK rather
// than in each adapter:
//
//  - the resolver, which turns a class name into an object. Here it is the
//    constructor; an adapter passes its container, so a handler is auto-wired
//    exactly like a controller.
//  - the reporter, where an unexpected failure goes. Here it is stderr; an
//    adapter passes its logger. A gRPC client reads only a status code, so without
//    this a failure would leave no trace anywhere.
//
// Handlers are resolved once, at registration, not per call.
// ---------------------------------------------------------------------------
$dispatcher = new ServiceDispatcher(
    static fn (string $class): object => new $class(),
    static function (string $message, Throwable $error): void {
        fwrite(STDERR, "[grpc] {$message}\n");
    },
);

$dispatcher->service(GreeterService::NAME, GreeterService::class);

// ---------------------------------------------------------------------------
// 4. Serve
//
// `onGrpc()` registers the handler and `run()` starts the loop, which is the shape
// a worker needs when it also serves HTTP. `grpc()` is the same thing for a worker
// that serves *only* calls — it registers the handler and serves with a 404 for
// any HTTP request that reaches it, because a process that exists to answer calls
// should say so rather than inventing routes.
//
// Registering the handler is all it takes: a call is identified by its content
// type, so one process serves both protocols and this only decides who answers a
// call.
// ---------------------------------------------------------------------------
$worker = Worker::connect();

// The one registration that makes this a gRPC worker. A call is identified by its
// content type, so the same process serves HTTP and calls; this only decides who
// answers a call. The dispatcher handles every case, including the ones it cannot
// serve: an unregistered service or method is `UNIMPLEMENTED`, a malformed frame is
// `INVALID_ARGUMENT`, and it never throws — so one bad call cannot cost the worker
// the calls queued behind it.
$worker->onGrpc(static function (Request $request, Worker $worker) use ($dispatcher): \Volucer\GrpcResponse {
    return $dispatcher->handle($request);
});

$worker->run(static fn (Request $request): Response => Response::text(
    "this worker serves gRPC calls; no HTTP route for {$request->uri}\n",
    404,
));

/*
 * The backend configuration, so this file is self-contained. Save it and point
 * the server at it:
 *
 *     [server]
 *     http = "0.0.0.0:8001"
 *
 *     [backends.grpc]
 *     kind = "worker"
 *     command = "php /absolute/path/to/example/serve-grpc.php"
 *     workers = 2
 *
 *     # Tell the server which services this backend may serve. Without one of
 *     # these three keys the call is refused before a worker is involved, and the
 *     # refusal names the missing key.
 *     grpc_services = ["greeter.v1.Greeter"]
 *
 *     # Or, instead of listing names, let the server read them from the proto:
 *     # grpc_proto = ["example/grpc.proto"]
 *     # grpc_serve_any = true
 *
 * Then call it. Any gRPC client works, and `curl` speaks enough of it without
 * HTTP/2 support: volucer serves gRPC over HTTP/1.1 as well, which is what makes
 * this check possible on a machine with no `grpc` extension and no `grpcurl`.
 * Write a framed `HelloRequest{name:"ada", excitement:2}` — five prefix bytes, then
 * the message — and post it with the two headers gRPC requires:
 *
 *     printf '\x00\x00\x00\x00\x07\x0a\x03ada\x10\x02' > request.bin
 *     curl -sS -X POST \
 *          -H 'content-type: application/grpc+proto' \
 *          -H 'te: trailers' \
 *          -H 'x-trace-id: abc123' -H 'x-tenant: acme' \
 *          --data-binary @request.bin -D - -o reply.bin \
 *          http://127.0.0.1:8001/greeter.v1.Greeter/SayHello
 *
 * The head says `HTTP/1.1 200 OK`, `trailer: grpc-status, grpc-message` and
 * `grpc-status: 0`; `reply.bin` is one framed message. Ask for a method that does
 * not exist and the same 200 comes back with `grpc-status: 12` and the reason in
 * `grpc-message`, which is the whole point of gRPC putting the outcome in the
 * trailers: the status is the same whatever happened.
 *
 * `example/grpc-client.php` does all of this in PHP and decodes the reply, which
 * is easier to read than a hex dump — see the README. It needs neither a server
 * nor a client library, only `php`.
 */
