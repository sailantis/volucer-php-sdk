<?php

declare(strict_types=1);

namespace Volucer\Grpc;

/**
 * Loads an application's gRPC service registrations from `grpc-services.php`.
 *
 * Registering services is the one piece of a gRPC worker that has nothing to do with a framework.
 * A dispatcher already carries the resolver that builds handlers, so reading a file and applying
 * what it returns needs no container at all — which is why this lives here rather than being
 * copied into every adapter.
 *
 * The file sits in the project root and returns a callable receiving the {@see ServiceDispatcher}:
 *
 *     <?php
 *     use Volucer\Grpc\ServiceDispatcher;
 *
 *     return static function (ServiceDispatcher $rpc): void {
 *         $rpc->service('greeter.v1.Greeter', \App\Grpc\GreeterService::class);
 *     };
 *
 * A service name is the first segment of a call path — the `.proto` file's `package` plus
 * `service` — and a handler is whatever the dispatcher's resolver understands.
 *
 * **A file rather than configuration**, because a handler is a class name and configuration is
 * often read before the application has finished booting; a class behind a deferred provider would
 * not be autoloadable at that point. The file is required when the worker starts, which is late
 * enough, and it can return a closure that captures whatever the application built.
 *
 * A `ServiceRegistry` rather than a list of services because that is what it produces: a
 * dispatcher with services registered on it, ready to answer calls.
 */
final class ServiceRegistry
{
    /** The file an application puts its registrations in, relative to the project root. */
    public const FILE = 'grpc-services.php';

    /**
     * Apply the project's registrations to a dispatcher.
     *
     * A project with no file gets its dispatcher back unchanged: every call is then
     * `UNIMPLEMENTED`, which is the truthful answer for an application that has no gRPC services,
     * and it means a worker serving both protocols does not need the file to exist.
     *
     * A file that does not return a callable is refused rather than ignored. That is a
     * deploy-time mistake, and a worker that started anyway would answer `UNIMPLEMENTED` to every
     * client with nothing to say why.
     *
     * @param string $projectRoot Absolute path to the application root, the directory holding composer.json.
     *
     * @throws \RuntimeException when the file exists but does not return a callable.
     */
    public static function load(ServiceDispatcher $dispatcher, string $projectRoot): ServiceDispatcher
    {
        $file = rtrim($projectRoot, '/\\') . DIRECTORY_SEPARATOR . self::FILE;

        if (!is_file($file)) {
            return $dispatcher;
        }

        /** @var mixed $registrations */
        $registrations = require $file;

        if (!is_callable($registrations)) {
            throw new \RuntimeException(self::FILE . ' must return a callable.');
        }

        $registrations($dispatcher);

        return $dispatcher;
    }
}
