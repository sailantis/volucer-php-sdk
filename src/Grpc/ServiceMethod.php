<?php

declare(strict_types=1);

namespace Volucer\Grpc;

/**
 * One RPC method of a registered service, bound to its handler.
 *
 * A method qualifies when its signature is `(Context $ctx, Req $in): Reply` with
 * `Req` and `Reply` both message classes. A message class is one that can be built
 * with no arguments and round-trips through `mergeFromString()` / `serializeToString()`
 * — exactly what a protoc-generated class is. The SDK does not require a protobuf
 * runtime: it detects the shape, so an application without one simply has no RPC
 * methods to register, rather than a fatal error.
 *
 * Parsing the input and serialising the output happen here so a handler never
 * touches the wire format or the framing.
 */
final class ServiceMethod
{
    /**
     * @param \Closure(Context, string): object $call Takes the unframed request bytes, returns the reply message.
     */
    private function __construct(
        private readonly \Closure $call,
    ) {
    }

    /**
     * Parse the request message, call the handler, and return the reply.
     *
     * @param string $body The unframed request message bytes.
     */
    public function invoke(Context $ctx, string $body): object
    {
        return ($this->call)($ctx, $body);
    }

    /**
     * Bind a reflection method, or return null if it is not an RPC method.
     */
    public static function fromReflection(object $handler, \ReflectionMethod $method): ?self
    {
        $parameters = $method->getParameters();

        if (count($parameters) !== 2 || !self::acceptsContext($parameters[0]->getType())) {
            return null;
        }

        $input = self::messageClass($parameters[1]->getType());
        $output = self::messageClass($method->getReturnType());

        if ($input === null || $output === null) {
            return null;
        }

        return new self(self::bind($handler, $method, $input, $output));
    }

    /**
     * Whether a first parameter can receive the call's {@see Context}.
     *
     * A parameter with no declared type accepts anything. A declared one must be
     * `Context`, or one of the types that admits it: `object` or `mixed`.
     */
    private static function acceptsContext(?\ReflectionType $type): bool
    {
        if ($type === null) {
            return true;
        }

        if (!$type instanceof \ReflectionNamedType) {
            return false;
        }

        if ($type->isBuiltin()) {
            return in_array($type->getName(), ['mixed', 'object'], true);
        }

        return is_a(Context::class, $type->getName(), true);
    }

    /**
     * The message class a type declaration names, or null if it names none.
     *
     * A class that cannot be loaded answers null rather than raising: a message
     * runtime is the application's choice, and a handler type that names a class
     * nobody installed is not an RPC method — the same treatment any other
     * unsuitable signature gets.
     *
     * @return class-string|null
     */
    private static function messageClass(?\ReflectionType $type): ?string
    {
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }

        /** @var class-string $name */
        $name = $type->getName();

        if (!class_exists($name)) {
            return null;
        }

        return self::isMessageClass($name) ? $name : null;
    }

    /**
     * Whether a class has the shape of a protobuf message.
     *
     * @param class-string $class
     */
    private static function isMessageClass(string $class): bool
    {
        if (!method_exists($class, 'mergeFromString') || !method_exists($class, 'serializeToString')) {
            return false;
        }

        // A message is built with no arguments; reject classes whose constructor demands one.
        try {
            $constructor = new \ReflectionMethod($class, '__construct');
        } catch (\ReflectionException) {
            return true;
        }

        return $constructor->getNumberOfRequiredParameters() === 0;
    }

    /**
     * @param class-string $input
     * @param class-string $output
     */
    private static function bind(object $handler, \ReflectionMethod $method, string $input, string $output): \Closure
    {
        return static function (Context $ctx, string $body) use ($handler, $method, $input, $output): object {
            // An empty body means "the default message": a method whose request
            // has no fields set is sent as a zero-length message, not a missing one.
            /** @var object $message */
            $message = new $input();

            if ($body !== '') {
                try {
                    $message->mergeFromString($body);
                } catch (\Throwable $exception) {
                    throw GrpcStatusException::invalidArgument(
                        sprintf('the request could not be parsed as %s: %s', $input, $exception->getMessage()),
                    );
                }
            }

            /** @var mixed $reply */
            $reply = $method->invoke($handler, $ctx, $message);

            if (!$reply instanceof $output) {
                throw GrpcStatusException::internal(sprintf(
                    '%s() must return %s, but returned %s',
                    $method->getName(),
                    $output,
                    get_debug_type($reply),
                ));
            }

            return $reply;
        };
    }
}
