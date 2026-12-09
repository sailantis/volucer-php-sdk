<?php

declare(strict_types=1);

/**
 * Loading an application's gRPC registrations from `grpc-services.php`.
 *
 * Every case here is a decision an application meets on its first day: a project with no file, a
 * file that registers nothing, a file that is wrong. The wrong one is the interesting case — it is
 * a deploy-time mistake, and the difference between a worker that refuses to start and one that
 * answers `UNIMPLEMENTED` to every client with no explanation.
 */

require __DIR__ . '/../autoload.php';
require __DIR__ . '/Assert.php';

use Volucer\Grpc\Context;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\Grpc\ServiceRegistry;

/** A message-shaped object: the dispatcher needs no protobuf codec. */
final class RegistryMessage
{
    public function __construct(public string $payload = '')
    {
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

final class RegistryGreeter
{
    public function SayHello(Context $ctx, RegistryMessage $in): RegistryMessage
    {
        return new RegistryMessage('hi:' . $in->payload);
    }
}

/** @var list<string> $temporaryRoots */
$temporaryRoots = [];

/**
 * A throwaway project root, optionally containing `grpc-services.php`.
 */
function project_root(array &$roots, ?string $registrationFile = null): string
{
    $root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'volucer-registry-' . bin2hex(random_bytes(6));

    if (!mkdir($root, 0777, true) && !is_dir($root)) {
        throw new RuntimeException('could not create ' . $root);
    }

    $roots[] = $root;

    if ($registrationFile !== null) {
        file_put_contents($root . DIRECTORY_SEPARATOR . ServiceRegistry::FILE, $registrationFile);
    }

    return $root;
}

/** A dispatcher whose resolver builds handlers itself, as an application's would. */
function registry_dispatcher(): ServiceDispatcher
{
    return new ServiceDispatcher(static fn (string $class): object => new $class());
}

try {
    // ---------------------------------------------------------------- no file
    //
    // The common case for an application that serves only HTTP: registering nothing is not an
    // error, and the dispatcher comes back with nothing in it so every call is UNIMPLEMENTED.
    $empty = ServiceRegistry::load(registry_dispatcher(), project_root($temporaryRoots));
    Assert::same([], $empty->services(), 'a project with no registration file gets an empty dispatcher');

    // ------------------------------------------------------- a file that works
    $root = project_root($temporaryRoots, <<<'PHP'
        <?php

        use Volucer\Grpc\ServiceDispatcher;

        return static function (ServiceDispatcher $rpc): void {
            $rpc->service('greeter.v1.Greeter', RegistryGreeter::class);
        };
        PHP);

    $loaded = ServiceRegistry::load(registry_dispatcher(), $root);
    Assert::same(['greeter.v1.Greeter'], $loaded->services(), 'the file registers its services');
    Assert::true($loaded->has('greeter.v1.Greeter'), 'and the service answers has()');

    // The dispatcher it was handed is the one it returns: a caller can build the dispatcher (and
    // therefore its resolver and reporter) and have the file apply to that object.
    $base = registry_dispatcher();
    Assert::true(ServiceRegistry::load($base, $root) === $base, 'the dispatcher handed in is the one returned');

    // ------------------------------------------------- a file that registers nothing
    $noop = ServiceRegistry::load(registry_dispatcher(), project_root($temporaryRoots, '<?php return static function (): void {};'));
    Assert::same([], $noop->services(), 'a file that registers nothing is not an error');

    // ------------------------------------------------------------ a file that is wrong
    Assert::throws(
        static fn (): ServiceDispatcher => ServiceRegistry::load(
            registry_dispatcher(),
            project_root($temporaryRoots, '<?php return 42;'),
        ),
        'a file that does not return a callable is refused',
        'grpc-services.php must return a callable',
    );

    // --------------------------------------------------- a trailing separator
    //
    // A project root usually arrives from the framework, and both spellings occur; a missing file
    // must not be reported as present because the path had a doubled separator.
    $root = project_root($temporaryRoots, <<<'PHP'
        <?php
        use Volucer\Grpc\ServiceDispatcher;
        return static function (ServiceDispatcher $rpc): void {
            $rpc->service('a.B', RegistryGreeter::class);
        };
        PHP);

    foreach ([$root . '/', $root . '\\'] as $trailing) {
        Assert::same(
            ['a.B'],
            ServiceRegistry::load(registry_dispatcher(), $trailing)->services(),
            'a trailing separator on the project root still finds the file (' . $trailing . ')',
        );
    }
} finally {
    foreach ($temporaryRoots as $root) {
        @unlink($root . DIRECTORY_SEPARATOR . ServiceRegistry::FILE);
        @rmdir($root);
    }
}

exit(Assert::report('GrpcServiceRegistryTest'));
