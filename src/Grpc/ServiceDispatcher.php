<?php

declare(strict_types=1);

namespace Volucer\Grpc;

use Volucer\GrpcResponse;
use Volucer\Request;

/**
 * Registry of gRPC services, and the bridge from a Volucer call to a handler method.
 *
 * Volucer identifies a call by its path — `/pkg.Service/Method` — and hands the
 * worker the framed message the client sent. A gRPC service is a fixed contract,
 * unlike free-form HTTP routes, so registration is per **service**, not per
 * method, and this class does the three things a handler should not have to:
 *
 *  - resolve the handler through the application's own container or factory, so a
 *    service is written with constructor injection exactly like a controller;
 *  - unframe the request, parse it into the method's declared message class, and
 *    frame the reply — see {@see MessageFramer};
 *  - turn a thrown exception into the status code a client reads.
 *
 * A handler method is any public method whose signature is
 * `(Context $ctx, Req $in): Reply`, where `$in` and the return type are message
 * classes. Methods that do not have that shape are ignored, so a service may keep
 * helper methods alongside its RPCs.
 */
final class ServiceDispatcher
{
    /**
     * Registered services, keyed by gRPC service name (`pkg.Service`).
     *
     * @var array<string, array<string, ServiceMethod>>
     */
    private array $services = [];

    /**
     * @param callable(string): object $resolver Resolve a handler class name to an object.
     *        Throw if the class cannot be built; the exception is reported as INTERNAL.
     * @param (callable(string, \Throwable): void)|null $report Where unexpected failures go.
     *        A gRPC client reads only the status code, so a failure needs a second
     *        channel to be diagnosable. Defaults to `error_log()`.
     */
    public function __construct(
        private $resolver,
        private $report = null,
    ) {
    }

    /**
     * Register a service handler for one gRPC service name.
     *
     * The handler may be an object, or a class name to resolve through the factory
     * given at construction. Registration inspects the handler's public methods, so a
     * handler with no method of the right shape is rejected here rather than on the
     * first call it receives.
     *
     * @param string        $service The gRPC service name, e.g. `greeter.Greeter` (the path's first segment).
     * @param object|string $handler A handler instance, or a class name to resolve.
     * @return $this
     */
    public function service(string $service, object|string $handler): static
    {
        $instance = $this->resolve($handler);

        $methods = $this->methodsOf($instance);

        if ($methods === []) {
            throw new \InvalidArgumentException(sprintf(
                'gRPC service handler %s has no RPC method: a method takes '
                . '(Volucer\Grpc\Context, <a message class>) and returns a message',
                get_class($instance),
            ));
        }

        $this->services[$service] = $methods;

        return $this;
    }

    /**
     * The registered service names.
     *
     * @return list<string>
     */
    public function services(): array
    {
        return array_keys($this->services);
    }

    /**
     * Whether a service name is registered.
     */
    public function has(string $service): bool
    {
        return isset($this->services[$service]);
    }

    /**
     * Answer one call, returning the reply Volucer should send.
     *
     * This never throws: a gRPC client reads the outcome from the trailers, so
     * every failure becomes a {@see GrpcResponse} with a status rather than an
     * exception that would abandon the call.
     */
    public function handle(Request $request): GrpcResponse
    {
        $method = $request->grpcMethod();

        if ($method === null) {
            // A gRPC content type on a path that is not `/service/method`. The
            // server only routes well-formed paths here, so this is a client that
            // built the path wrong.
            return GrpcResponse::fail(
                GrpcResponse::INVALID_ARGUMENT,
                'a gRPC call path must be /pkg.Service/Method',
            );
        }

        [$service, $calledMethod] = $method;

        if (!isset($this->services[$service])) {
            return GrpcResponse::fail(
                GrpcResponse::UNIMPLEMENTED,
                sprintf(
                    'this application registered no gRPC service %s; registered: %s',
                    $service,
                    $this->services === [] ? 'none' : implode(', ', $this->services()),
                ),
            );
        }

        $rpc = $this->services[$service][$calledMethod] ?? null;

        if ($rpc === null) {
            return GrpcResponse::fail(
                GrpcResponse::UNIMPLEMENTED,
                sprintf(
                    'method %s is not implemented on gRPC service %s; implemented: %s',
                    $calledMethod,
                    $service,
                    implode(', ', array_keys($this->services[$service])),
                ),
            );
        }

        try {
            $reply = $rpc->invoke(Context::fromRequest($request), MessageFramer::unframe($request->body));

            return GrpcResponse::message(MessageFramer::frame($this->serialize($reply)));
        } catch (GrpcStatusException $exception) {
            return GrpcResponse::fail($exception->statusCode(), $exception->getMessage());
        } catch (\Throwable $exception) {
            // A failure the application could not describe. The detail goes to the
            // log; the client is told only that the call failed, because an exception
            // message is as likely to hold a connection string as an explanation.
            $this->report(
                sprintf('gRPC %s/%s failed: %s', $service, $calledMethod, $exception->getMessage()),
                $exception,
            );

            return GrpcResponse::fail(GrpcResponse::INTERNAL, 'the application failed while serving this call');
        }
    }

    /**
     * Serialise a reply message.
     *
     * `serializeToString()` belongs to the message class rather than to the SDK, so a
     * reply is checked for it rather than assumed to have it. A message runtime is the
     * application's choice: the SDK only requires the handful of methods the wire
     * format needs.
     */
    private function serialize(object $reply): string
    {
        if (!method_exists($reply, 'serializeToString')) {
            throw GrpcStatusException::internal(sprintf(
                'a gRPC handler returned %s, which cannot be serialised; the reply must be a message class '
                . 'with a serializeToString() method',
                get_class($reply),
            ));
        }

        /** @var mixed $bytes */
        $bytes = $reply->serializeToString();

        if (!is_string($bytes)) {
            throw GrpcStatusException::internal(sprintf('%s::serializeToString() did not return a string.', get_class($reply)));
        }

        return $bytes;
    }

    /**
     * Resolve a handler to an object.
     */
    private function resolve(object|string $handler): object
    {
        if (is_object($handler)) {
            return $handler;
        }

        if (!class_exists($handler)) {
            throw new \InvalidArgumentException(sprintf('gRPC service handler class %s does not exist.', $handler));
        }

        $resolved = ($this->resolver)($handler);

        if (!is_object($resolved)) {
            throw new \RuntimeException(sprintf(
                'the handler resolver returned %s for %s; it must return an object',
                get_debug_type($resolved),
                $handler,
            ));
        }

        return $resolved;
    }

    /**
     * Collect a handler's RPC methods, keyed by the name a call path uses.
     *
     * @return array<string, ServiceMethod>
     */
    private function methodsOf(object $handler): array
    {
        $methods = [];

        foreach ((new \ReflectionObject($handler))->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->isAbstract()) {
                continue;
            }

            $rpc = ServiceMethod::fromReflection($handler, $method);

            if ($rpc !== null) {
                $methods[$method->getName()] = $rpc;
            }
        }

        return $methods;
    }

    /**
     * Report an unexpected failure, defaulting to the error log.
     */
    private function report(string $message, \Throwable $exception): void
    {
        if ($this->report !== null) {
            ($this->report)($message, $exception);

            return;
        }

        error_log($message . ' in ' . $exception->getFile() . ':' . $exception->getLine());
    }
}
