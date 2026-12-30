# volucer-worker — the PHP SDK

The PHP end of the [volucer worker
protocol](https://github.com/sailantis/volucer/blob/2bc32cd50bdad61dba68b0c526802171a47ec488/docs/worker-protocol.md):
a persistent PHP process that boots your application once and serves many requests over
stdin/stdout.

The server itself — the process that spawns and supervises workers — is
[`sailantis/volucer`](https://github.com/sailantis/volucer). This package is only the PHP
half; it is useful on its own but does nothing without a server to speak to.

The protocol link above is pinned to a commit rather than to a branch: a branch link would
silently start describing a later protocol than the one this release implements.

It is **stdlib-only**. No extensions, no FFI, no build step, and no Composer requirement just to
_run_ a worker. The core is a handful of classes and a codec; the gRPC dispatcher adds a few more.

## What it is not

It is a **transport, not a framework**. There is no router, no container, no middleware pipeline,
and no PSR-7 dependency — because forcing one would mean this package could not be used from the
many applications that use a different one. `Request` and `Response` are plain value objects;
adapting them to whatever your application already speaks is a few lines.

## Quick start

```php
<?php
require __DIR__ . '/vendor/autoload.php';   // or: require 'path/to/volucer-worker/autoload.php';

use Volucer\Request;
use Volucer\Response;
use Volucer\Worker;

Worker::connect()->run(function (Request $request): Response {
    return Response::text('hello ' . $request->uri);
});
```

Start it with `php worker.php`. It will sit waiting, because a worker speaks the protocol over
stdin/stdout rather than HTTP — point volucer at it, or see
[Example](#example) for how to poke it by hand.

`Worker::connect()` is `Worker::create()` with one extra step: when the server has set
`VOLUCER_WORKER_SOCKET` — which it does on the `socket` transport, **the default on Windows** —
the protocol runs over that socket instead of stdio. Use `connect()` in a worker that a
`volucer` backend starts, and `create()` when you are binding streams yourself.

The variable carries either form, and `connect()` decides from its prefix:

| value                             | transport                                                 |
| --------------------------------- | --------------------------------------------------------- |
| `127.0.0.1:34567`                 | loopback TCP — the ephemeral port the server bound        |
| `unix:/run/volucer/worker.0.sock` | a unix socket, from `socket = "unix:/run/volucer/worker"` |

`unix:` is the same convention the server's configuration uses for `external`, `attach` and the
worker `socket` key, so there is one spelling rather than a fourth. Nothing else in a worker
changes: `Worker::unixPath()` is the whole of the decision, and it returns `null` for a TCP
address so the connection code has one branch.

This is not cosmetic on Windows. A worker that calls `create()` cannot read a socket, so under
the default transport it reads `php://stdin` — which the server has set to end-of-file — and exits
during its handshake. The server reports that at startup, naming `connect()` as the fix, so it
fails fast and loudly rather than hanging; but `connect()` is the call to use. It is backward
compatible either way: with no address in the environment it is exactly `create()`.

### The socket transport disables Nagle, and that is not a detail

`connect()` opens the socket with `tcp_nodelay` set. Without it every request costs about
**39 ms** instead of 0.06 ms, which is enough to make the transport look broken rather than
merely slower.

The reason is the protocol's shape. A frame is written as a header write followed by a payload
write, and the exchange is a strict ping-pong: request, answer, request. Nagle holds the second
small write until the first is acknowledged, TCP delays the acknowledgement by up to 40 ms, and
the two processes do it to each other once per request. Measured on loopback with a
protocol-shaped ping-pong:

|                    | per request  |
| ------------------ | ------------ |
| TCP, Nagle on      | **38.96 ms** |
| TCP, `TCP_NODELAY` | **0.06 ms**  |
| AF_UNIX socket     | 0.06 ms      |

On the whole `/items` route this was the difference between a 2,334 rps arm and a 24 rps one. The
server has always disabled Nagle on its side; this closes the same gap on the worker's.

## The two rules

Both are enforced by the SDK, not merely documented. They are the two things that go wrong in
every persistent-PHP protocol, so it is worth knowing they are handled for you.

### 1. stdout is the protocol channel

Every frame goes to `php://stdout`. Anything the _application_ writes there would land inside a
frame and desynchronise the stream permanently.

So application output is not banned — it is **captured**:

- `ob_start()` runs around each request, so `echo` and template output are collected rather than
  written.
- `ini_set('display_errors', 'stderr')` sends warnings and notices to stderr, which is not part
  of the protocol.

The captured output becomes the response body when your handler returns `null`. That means **a
plain PHP script works as a worker without being changed** — if it echoes, that echo is the
response. If your handler returns a `Response`, the captured output is discarded.

To talk to the server _outside_ a request, use `emitLog()` / `emitMetric()`. Those are the reason
this protocol exists instead of using FastCGI: a worker can speak first.

The residual risk is a write made directly to the `STDOUT` constant
(`fwrite(STDOUT, …)`, `file_put_contents('php://stdout', …)`), which no output buffer can
intercept. Nothing in PHP or any framework produces output that way, and if it happens the
consequence is a checksum mismatch the server reports clearly rather than silent corruption.

### 2. Shutdown by construction

When the server wants the worker to stop it closes the child's stdin. The loop reads that as a
clean EOF and returns from `run()`, so the worker exits on its own. There is **no signal to
catch** and no flag to poll — which is why the server never has to ask twice before killing.

## Attaching instead of spawning

The `worker` backend starts your process. The `attach` backend does not: it _dials_ a relay that a
supervisor in your own process listens on, and holds one connection per slot. That is the shape that
lets a supervisor fork its workers after booting the application once, so every child inherits the
interpreter, the loaded classes and the OPcache segment instead of mapping them again.

The split matters: **volucer cannot own the fork.** It has to happen in the application's process,
because a PHP process cannot hand a file descriptor to another one — `ext/sockets` has no
`SCM_RIGHTS`, so the side that owns the listening socket has to be the side that owns the fork. So
the fork lives in `Volucer\Supervisor`, and you call it:

```php
<?php
// supervisor.php — boot once, then fork
require __DIR__ . '/vendor/autoload.php';

$app = new App();
$app->bootstrap();                  // boot before the fork, or every child boots its own

Volucer\Supervisor::serve(
    static fn (Volucer\Request $request): Volucer\Response => new Volucer\Response(
        200,
        [['Content-Type', 'text/html; charset=utf-8']],
        $app->handle($request),
    ),
);
```

```toml
[backends.app]
kind    = "attach"
workers = 16
```

The handler is the same callable `Worker::run()` takes, so a worker file usually becomes a
supervisor by replacing its last line and nothing else. The relay is optional and usually the
environment's to name, so it is not in that call at all.

**The address can be written once.** With no relay argument the supervisor reads
`VOLUCER_RELAY_SOCKET`, and so does the server when `relay` is omitted:

```ini
# the unit file, or a container's environment
Environment=VOLUCER_RELAY_SOCKET=unix:/run/app/workers.sock
```

That is the counterpart of `VOLUCER_WORKER_SOCKET`, and it exists for the mirror-image reason. That
one is set _by_ the server on a child it spawned, so a supervisor cannot read it: no child was
spawned, and the value there would be whatever an enclosing environment left behind. This one is
set by the operator, and both sides read it. A value passed to `serve()`, or a `relay` key in the
file, still wins — so a stale variable in a shell cannot move a deployment, and a hand-run
supervisor that names its own socket still means it. `Supervisor::relay($relay = null)` is that
resolution on its own, for a caller that wants to decide what "missing" means.

**Four shapes, selected by the second argument.** A relay is never `is_callable()`, because it
always carries the colon of `unix:` or of `host:port`; that is what lets the handler be the only
argument without the address being guessed at:

| Call                           | Relay comes from | Child cap |
| ------------------------------ | ---------------- | --------- |
| `serve($handler)`              | the environment  | no cap    |
| `serve($handler, children: 4)` | the environment  | `4`       |
| `serve($relay, $handler)`      | the argument     | no cap    |
| `serve($relay, $handler, 4)`   | the argument     | `4`       |

A lone address is refused as a missing handler rather than mistaken for one. In the short form a
positional second argument occupies the handler's slot, so a cap there has to be named —
`serve($handler, 4)` is refused with a message that shows `children: 4`.

Each child serves exactly one connection and exits. That is what makes recycling cheap — when
`max_requests` is reached volucer closes the slot, the child sees end-of-file, exits, and the
supervisor forks a replacement for the next connection. The supervisor reaps its children, so a
long-lived one does not fill the process table with zombies.

**`children` needs no tuning.** The third argument caps how many children may run at once, and the
default (`0`) is _no cap_, which is what an `attach` deployment wants: volucer dials `workers` times
and holds one connection per slot, so the live children are already bounded by that number. A cap
below `workers` is not a queue — the surplus dials sit unaccepted in the listen backlog while the
pool waits for a handshake no child is there to send. In the short form it is passed by name, as
`children: 4`.

**Unix only.** Windows has no `pcntl`, and `serve()` raises there rather than silently running a
single process:

```text
Volucer\Supervisor needs the pcntl extension (pcntl_fork is missing, and pcntl does not exist on
Windows); use a `worker` or `upstream` backend there, or run the supervisor on a PHP built with
ext-pcntl
```

What that leaves on Windows, so the choice is an informed one:

| | Unix | Windows |
| --- | --- | --- |
| the relay | `unix:/path` (or `host:port`) | `host:port` only — there is no `AF_UNIX` to bind, and `relay` does not parse a named pipe |
| the master | this class, or your own `fork()` loop | your own, with no `fork`: one child at a time, or threads |
| what children inherit | the master's loaded classes and OPcache segment | nothing — threads share the heap but PHP's OPcache is per-process, so the saving that `attach` exists for is not available |
| deploying | a master hand-over, gap-free | restart the master; a sweep reports the pool as unmanaged |

`kind = "worker"` is usually the better answer there: it starts a process per slot and pays one
framework boot each, which is exactly the cost `attach` avoids — but on Windows that cost is being
paid anyway.

**Boot before the fork, connect after it.** A container, loaded classes and a warm template cache
are inherited by every child, which is the saving. An _open database connection_ must not be: every
child would inherit the socket and they would take turns reading from it. Open connections lazily,
per child, on the first request — doctrine's `EntityManager` and PDO both do this already.

**If your PHP loads `grpc`, start the supervisor with `GRPC_ENABLE_FORK_SUPPORT=1`.** grpc starts an
executor, a resolver and a timer thread at module init, and a `fork()` after that inherits locks no
surviving thread will release — so the child deadlocks inside `exit()`, inside grpc's own module
shutdown. It does not crash: it stays in state `S` for ever, `SIGCHLD` never fires, the master never
reaps it, and a supervisor with a `children` cap stops accepting once the cap is reached. Measured
on a CLI PHP that loads grpc: nine stuck children after eight recycles, and none with the variable
set. It has to be an environment variable — not `-d grpc.enable_fork_support=1`, and not
`putenv()` from PHP, which is the first thing worth trying and does not work: grpc starts those
threads in its module init, before any script runs. `Supervisor::grpcForkHazard()` reports the
state and `serve()` warns about it, but neither can undo it.

```bash
GRPC_ENABLE_FORK_SUPPORT=1 php worker.php       # or Environment= in a unit file
```

### Deploying with a supervisor hand-over

Workers inherit the master's loaded classes and OPcache state, so restarting workers does not
load new code. Deploy by starting a successor master, transferring the relay, and draining the
previous master. `Supervisor::listen()` publishes the socket path with an atomic rename; existing
connections continue through the old inode while new connections reach the successor. Each master
removes the path on exit only if it still owns it, and drains when it detects a successor.

Deployment sequence:

```text
1. Deploy the new code atomically, for example to a fresh directory followed by a symlink switch.
2. Start the new master; it takes over the relay after booting.
3. Send `SIGUSR2` to volucer to re-dial idle slots. Review any `stale` slots and repeat the sweep.
4. Send `SIGUSR2` to the old master to stop accepting, drain serving children, and exit.
```

The sweep can run before or after the successor starts. If it runs first, slots report `stale`;
repeat it after the successor is listening. On the master, `SIGUSR2`, `SIGTERM` and `SIGINT`
initiate a graceful drain; `SIGHUP` is ignored with a message. `SIGUSR2` sent to volucer instead
starts its relay sweep.

`Supervisor::bootId()` is the Unix-millisecond timestamp reported by children as `boot_id`.
It identifies the master generation during hand-over; worker PIDs change on each recycle.

### Writing a supervisor yourself

`Supervisor::serve()` is a convenience, not the contract. What `attach` needs from any supervisor is
that it serves a connection **it** opened, which is `Worker::create()`:

```php
$listener = stream_socket_server('unix:///run/app/workers.sock', $errno, $errstr);

while (true) {
    $connection = stream_socket_accept($listener, -1);
    $pid = pcntl_fork();

    if ($pid !== 0) {
        fclose($connection);        // the master must drop its copy
        continue;
    }

    fclose($listener);
    Worker::create($connection, $connection)->run($handler);
    exit(0);                        // not a return: a child must not run the master's shutdown
}
```

Two details are load-bearing and easy to miss. `Worker::create()`, not `connect()` — the connection
already exists and is handed over. And the accept has to happen in the master, before the fork: the
kernel wakes one waiter per connection and does it unfairly, so N children sharing one listener can
leave one holding two connections and another none, which for volucer is a slot whose connection
nobody is reading.

## Writing a handler

The handler receives the `Request` and returns one of:

| Return     | Result                               |
| ---------- | ------------------------------------ |
| `Response` | sent exactly as given                |
| `string`   | sent as a `200` `text/html` body     |
| `null`     | the captured output becomes the body |

If the handler throws, the SDK logs it to stderr, answers `500`, and **keeps serving**. One bad
request does not take the worker down.

```php
Worker::create()->run(function (Request $request, Worker $worker): ?Response {
    // Telemetry never touches the response.
    $worker->emitMetric('request_count', 1.0, 'count');
    $worker->emitLog("serving {$request->uri}");

    if ($request->uri === '/health') {
        return Response::json(['status' => 'ok']);
    }

    // Echo case: the captured output is the body, so a plain script works.
    echo 'you asked for ', htmlspecialchars($request->uri, ENT_QUOTES);

    return null;
});
```

### `Request`

| Member                                  | Notes                                                          |
| --------------------------------------- | -------------------------------------------------------------- |
| `method`, `uri`, `protocol`             | as sent                                                        |
| `headers`                               | `name => value`; `header($name)` looks up case-insensitively   |
| `body`                                  | the raw request body                                           |
| `contentType()`                         | shorthand for the `Content-Type` header                        |
| `query()`                               | the query string parsed the way PHP populates `$_GET`          |
| `cookies()`                             | the `Cookie` header parsed the way PHP populates `$_COOKIE`    |
| `post()`                                | the form fields, the way PHP populates `$_POST`                |
| `files()`                               | the uploads, the way PHP populates `$_FILES`                   |
| `serverVars()`                          | CGI-style variables derived from the request (for legacy code) |
| `input()`                               | the `$_REQUEST` merge: form fields over the query string       |
| `remoteAddr`, `scriptFilename`, `https` | as sent                                                        |

### CGI superglobals

By default, the SDK fills `$_SERVER`, `$_GET`, `$_POST`, `$_COOKIE`, `$_FILES` and `$_REQUEST` for every HTTP request, then clears them so one request's data cannot reach the next. This keeps `php-cgi` applications working unchanged.

To skip this work, call `withoutCgiGlobals()` when connecting the worker:

```php
Worker::connect()->withoutCgiGlobals()->run($handler);
```

The `Request` API remains available either way. Only disable globals if the application does not rely on them.

#### What `$_SERVER` contains, and what it cannot

The worker protocol provides `script_filename`; other values are derived to match `php-cgi`:

- **`SCRIPT_NAME` and `PHP_SELF`** contain the request path, not the script path. This matters for front-controller applications where the script path differs from the requested path.
- **`DOCUMENT_ROOT`** is the directory of `script_filename`.
- **`SERVER_ADDR` and `SERVER_PORT`** are omitted because the protocol does not provide the listener address.

`$_REQUEST` merges form fields over query parameters; cookies are not included.

#### A handler that calls `exit`

If a handler calls `exit`, the SDK sends the captured response from a shutdown handler before the worker is replaced. Note these limitations:

- **Status is `200` and `app_status` is `0`** because shutdown handlers cannot access the exit code.
- **Headers cannot be recovered** under this SAPI; the response uses `text/html`.
- **Output from later shutdown handlers is discarded** to protect the worker protocol stream.

### Uploads and forms

`application/x-www-form-urlencoded` and `multipart/form-data` are both parsed, so
`$request->post()` and `$request->files()` — and `$_POST` and `$_FILES` — are populated exactly as a
`php-cgi` deployment would populate them. As in a SAPI, only a `POST` is parsed and a `charset`
parameter does not disqualify the type; both were confirmed against a real `php-cgi`. The parser is
incremental: it consumes the body as the
`BODY` frames arrive and writes each file part straight to its temp file, so **peak memory is the
size of the largest text field, not the size of the upload**.

#### A large upload does not have to be held by the server either

The SDK advertises `stream_request_body` in its `HELLO_ACK`, which tells the server it can read a
body whose length was not declared. A server that sees it forwards the frames as the client produces
them instead of buffering the whole body first: `$request->body` is built from the frames exactly as
before, so nothing an application does changes — what changes is that a 256 MiB upload costs the
server a few hundred kilobytes rather than 256 MiB. An SDK that does not advertise keeps receiving
`body_len` and the old buffered behaviour, which is why the field exists rather than the server
deciding for itself.

Because the frames arrive rather than being handed over whole, the parser's streaming spooling and
the server's streaming are the two halves of the same idea, and they compose: neither the server nor
the application has to hold the upload.

#### The one thing a worker cannot do

`is_uploaded_file()` and `move_uploaded_file()` consult a hash the **PHP SAPI** fills while it parses
multipart. A worker is not a SAPI, so both return `false` for a file the worker wrote — there is no
API to add to that hash. This is a PHP engine boundary, not a gap in volucer; RoadRunner has the
same one.

**FFI does not solve it**, and it was measured rather than assumed. The engine does export
`sapi_globals_id`, `sapi_globals_offset` and `zend_hash_str_add`, so the hash is reachable in
principle — but `rfc1867_uploaded_files` is a _field_ inside `sapi_globals_struct` whose offset is a
compile-time constant of one specific build, and no header ships with a binary PHP distribution to
read it from. Writing a probe `zend_array` at the one plausible offset returned `false` from
`is_uploaded_file()` and then killed the process with a heap-corruption exit; a structural scan for
the real offset died with an access violation. On top of that, `ffi.enable` defaults to `preload` and
is `PHP_INI_SYSTEM`, so `ini_set` cannot turn it on from inside an application. An offset that must
be hard-coded per PHP version, architecture and ZTS setting, and that corrupts memory when it is
wrong on the next patch release, is not a foundation to build a security-relevant answer on.

A C extension could do it — that is how FrankenPHP gets real `$_FILES` — but that is a shipping
surface per PHP ABI, built to change two function return values. `Volucer\Uploads::move()` costs one
call and works today.

Everything downstream of the temp file works, because it operates on a path. What differs is only
these two functions:

|                                              | `php-cgi` / `php-fpm` | worker                                              |
| -------------------------------------------- | --------------------- | --------------------------------------------------- |
| `$_POST` / `$_FILES` populated               | yes                   | yes                                                 |
| `is_uploaded_file()`, `move_uploaded_file()` | yes                   | **no**                                              |
| `rename()`, `copy()`, `fopen()`              | yes                   | yes                                                 |
| Laravel `$file->store()`, `get()`            | yes                   | yes                                                 |
| Symfony `$file->move()`, `isValid()`         | yes                   | yes, _through the bridge's flag — see below_        |
| PSR-7 / Spiral `moveTo()`                    | yes                   | yes (`Nyholm` uses `rename()` under `PHP_SAPI=cli`) |

So there is one call to use instead of `move_uploaded_file()`:

```php
use Volucer\Uploads;

// in either mode
Uploads::move($_FILES['doc'], '/srv/storage/doc.pdf');
```

`Uploads::move()` tries `move_uploaded_file()` first — so in CGI mode nothing changes, including
PHP's own bookkeeping — and falls back to `rename()`. `Uploads::isOk()`, `movedFromClient()`,
`errorMessage()` and `discard()` are there for the rest of the difference.

**The framework bridges need one flag, and it is not the application's business.** Symfony's
`UploadedFile::isValid()` calls `is_uploaded_file()` unless the object was built with `test = true`.
The Laravel and Symfony bridges build the files that way, so `isValid()` and `move()` work. Laravel
additionally needs `Illuminate\Http\UploadedFile`, not the Symfony base class, because
`createFromBase()` rebuilds the latter with the flag cleared. Spiral needs nothing, because Nyholm
already branches on `PHP_SAPI`.

#### What is deliberately a superset of PHP

PHP consumes the body while parsing it, so `php://input` is **empty** for a multipart request under a
SAPI. A worker keeps the raw bytes as well: `$request->body` is still the multipart body, _and_
`$_FILES` is populated. Applications that read `php://input`, or that parse multipart themselves,
therefore keep working.

#### Not populated

`$_ENV` is left empty: it is a process setting `variables_order` decides, and a worker has no
meaningful environment to project. `$_SESSION` is started by `session_start()` as usual, which reads
`$_COOKIE` and works normally. `$_REQUEST` _is_ populated — see [the superglobals
section](#the-superglobals-at-no-cost-to-the-request).

### `Response`

```php
Response::text('plain');                       // 200, text/plain
Response::html('<h1>hi</h1>');                 // 200, text/html
Response::json(['ok' => true]);                // 200, application/json
new Response(404, [['Content-Type', 'text/plain']], 'not found');

$response->withStatus(201)->withHeader('X-Trace', 'abc')->withBody('…');
```

`withHeader()` **appends** rather than replaces, so `Set-Cookie` can be sent more than once.

### `StreamedResponse`

A `Response` declares its body's length, so the server has to hold the whole thing before the status
line goes out. That is right for a page and wrong for a CSV export or an SSE feed. `StreamedResponse`
declares no length, so the server answers the head first and forwards each chunk as it is produced —
**the peak memory of the response stops being the size of the response.**

```php
use Volucer\StreamedResponse;

// A generator, so nothing is produced until the server is ready to forward it.
return StreamedResponse::text(static function (): \Generator {
    foreach (rows() as $row) {
        yield $row . "\n";
    }
});

// SSE: the headers an intermediary needs in order not to buffer it.
return StreamedResponse::events(static function (): \Generator {
    while (true) {
        yield 'data: ' . json_encode(tick()) . "\n\n";
        sleep(1);
    }
});
```

- **`LAST` is set for you**, on the last non-empty chunk. It is the only end signal a streamed body
  has, so it is the one thing the SDK cannot let a handler get wrong.
- **A throw inside the generator is a truncated response, not a `500`.** The head is already on the
  wire with its status, so there is no status left to change; the body simply stops without `LAST`
  and the client is told the transfer did not finish. Whatever was yielded before the failure is
  still sent.
- **The closure runs before the head is sent**, so a factory that fails _immediately_ is still a
  `500` — only a failure part way through the body is unreportable.
- **No `Content-Length`, and no compression.** Both need the whole body. A download that is a file
  is better served with `X-Sendfile`, whose response does carry a length and does support ranges.
- The server relays it only when the deployment allows streaming (`stream_threshold_bytes > 0`) and
  the status is 2xx. Otherwise the chunks are collected and sent whole, exactly as before, and the
  handler does not have to know which happened.

### `Worker`

| Method | Description |
| --- | --- |
| `Worker::create($in?, $out?)` | Use explicit streams (default: stdio) and send PHP errors to stderr. |
| `Worker::connect()` | Create a worker and honor `VOLUCER_WORKER_SOCKET` when set (`host:port` or `unix:/path`). |
| `run($handler)` | Perform the handshake and serve requests until EOF. |
| `emitLog($message, $level)` | Send an unsolicited log record. |
| `emitMetric($name, $value, $unit)` | Send an unsolicited metric. `$name` must match `[a-zA-Z_][a-zA-Z0-9_]*` and be declared in the server's `[metrics.collect]`. |
| `recycle()` | Ask the server to replace the worker after the current request. |
| `currentRequestId()` | Return the in-flight request ID for telemetry correlation. |
| `kv($storage = 'default')` | Get a key-value storage handle; see the server's `docs/08-SERVICES.md`. |
| `lock()` | Get a resource-lock handle. |
| `queue($pipeline)` | Get a queue handle for producing messages. |
| `onGrpc($handler)` | Register a gRPC handler without starting the worker loop; see [gRPC](#grpc). |
| `grpc($handler)` | Register a gRPC handler and serve until EOF; for gRPC-only workers. |
| `onWebSocket($handler)` | Register a WebSocket event handler without starting the loop; see [WebSocket](#websocket). |
| `serveWebSocket($handler)` | Register a WebSocket handler and serve until EOF; for WebSocket-only workers. |

### `gRPC`

A gRPC call arrives as a worker request with content type `application/grpc`. The server routes it by
`/pkg.Service/Method`, forwards the framed message, and moves the response's `grpc-status` and
`grpc-message` headers into trailers. The SDK handles gRPC framing, binds handler methods by
reflection, and maps exceptions to status codes.

**The SDK does not include or require a protobuf codec.** Message classes must provide
`mergeFromString(string): void` and `serializeToString(): string`, as `protoc`-generated classes do.
Install `google/protobuf` **and** `ext-protobuf` if you can: the extension is faster, but it does not
declare `GPBMetadata\…` or provide the files an editor resolves the generated classes against, so the
package is needed either way. Applications that serve only HTTP do not need a codec.

```php
use Volucer\Grpc\Context;
use Volucer\Grpc\ServiceDispatcher;
use Volucer\Grpc\ServiceRegistry;
use Volucer\Worker;

$dispatcher = new ServiceDispatcher(
    // Resolve handler class names through the container.
    static fn (string $class): object => new $class(),
    // Optional error logger; defaults to error_log().
    static fn (string $message, \Throwable $e): void => error_log($message),
);

// Apply `grpc-services.php` from the project root, if the application has one.
ServiceRegistry::load($dispatcher, __DIR__);

Worker::connect()->onGrpc($dispatcher->handle(...)); // Use ->grpc() to serve only gRPC calls.
```

```php
final class Greeter
{
    public function SayHello(Context $ctx, HelloRequest $in): HelloReply
    {
        return new HelloReply(['message' => 'Hello ' . $in->getName()]);
    }
}
```

A handler method must be public and match `(Context $ctx, Req $in): Reply`, where `Req` and `Reply`
are message classes. Other methods are ignored, so handlers can include helpers. The context
parameter may use any type that accepts a `Context`, including `Context`, `object`, `mixed`, or no
type declaration.

| Type | Purpose |
| --- | --- |
| `Volucer\Grpc\ServiceDispatcher` | Registers services; `handle(Request): GrpcResponse` handles one call. |
| `Volucer\Grpc\ServiceRegistry` | Reads `grpc-services.php` from the project root and applies it to a dispatcher. |
| `Volucer\Grpc\ServiceMethod` | Binds a reflected method; created by the dispatcher. |
| `Volucer\Grpc\MessageFramer` | Adds or removes the five-byte message prefix with `frame()` and `unframe()`. |
| `Volucer\Grpc\Context` | Provides metadata (request headers without the HTTP envelope), peer address, cookies, TLS status, and wrapper values. |
| `Volucer\Grpc\GrpcStatusException` | Lets a handler select the status returned to the client. |

Notes:

- **Status handling:** Throw `GrpcStatusException` to choose a status. Other exceptions map to
  `INTERNAL` and are passed to the configured logger; exception details are not sent to the client.
- **Handler resolution:** Class-name handlers are resolved once during registration through the
  resolver callable. Passing an instance skips resolution.
- **Unary calls:** Each call carries one message. Requests with multiple frames are rejected with
  `INVALID_ARGUMENT`.
- **Service registration:** Register services, not individual methods. `service()` rejects a class
  that has no methods matching the handler signature.
- **Backend access:** Allow services with `grpc_services`, `grpc_proto`, or `grpc_serve_any` in the
  backend configuration; otherwise the call is not routed to a worker.

### `Rpc`

The call plane for an application that has **no worker channel** — a `php-fpm` or `php-cgi`
deployment behind volucer, which exists for one request and can only answer what it was handed. It
speaks the same frames to volucer's `[rpc]` listener, so `Kv`, `Lock` and `Jobs` work unchanged over
either transport; both implement the three-method `CallPlane` interface those clients are written
against.

```php
$rpc = Rpc::connect();                  // reads VOLUCER_RPC / VOLUCER_RPC_TOKEN

$rpc->kv('cache')->set('greeting', 'hello');
$id = $rpc->lock()->acquire('pdf:create');
$rpc->queue('mail')->push('{"to":"a@b"}');
```

| Method                                        | Purpose                                                     |
| --------------------------------------------- | ----------------------------------------------------------- |
| `Rpc::connect($address?, $token?, $timeout?)` | build one, from the request's environment unless overridden |
| `call($name, $params)`                        | one round trip                                              |
| `kv()`, `lock()`, `queue()`                   | the same handles `Worker` returns                           |
| `websocket()`                                | reach live connections ? see [`WebsocketClient`](#websocket) |
| `lastCallError()`, `lastCallWasUnknown()`     | why a call failed, and whether it may have taken effect     |
| `close()`                                     | drop the socket; the next call reconnects                   |
| `address()`                                   | which call plane this is, for a diagnostic                  |

**Nothing has to be configured on this side.** The address and the backend's identity are put into
the request by volucer — `VOLUCER_RPC` and `VOLUCER_RPC_TOKEN` as CGI parameters, or
`X-Volucer-Rpc` and `X-Volucer-Rpc-Token` as headers for an `upstream` origin. A backend whose
`services` list is empty is handed neither, and gets a refused call naming the missing variable
rather than an unexplained failure.

Two consequences of the transport are worth knowing, and both differ from `Worker`:

- **A call has a deadline.** `Worker::call()` blocks with none, because the protocol guarantees an
  answer and a timeout on a Windows pipe would need `stream_select`, which is meaningless there.
  This client reads a _socket_, so `Rpc::connect(timeout: 30.0)` works and matters: a call that
  legitimately takes longer than the default 10 s — a `lock()->acquire()` with a long `$wait` — needs
  a deadline that covers it. `[rpc].call_timeout_seconds` is the _server's_ write deadline and does
  not govern how long you may wait.
- **`lastCallWasUnknown()` is reachable on a path a worker never has.** A connection that breaks or
  times out after the call was written may still have been served; a connection that was never
  established certainly was not. The client distinguishes them, so a retry is a decision rather than
  a gamble.

### `WebSocket`

For `worker` and `attach` backends, Volucer owns the WebSocket connection and invokes your handler for
events and messages. It handles the handshake, RFC 6455 frames, pings, and close codes. Each message
becomes an ordinary request whose body is the message, preserving the pool's one-request-at-a-time
model. Idle connections use no PHP worker slot; a message uses one while its handler runs.

Configure the endpoint in the server's `volucer.toml`:

```toml
[sites.example.websockets]
path     = "/ws"
backend  = "app"          # must be a `worker` or `attach` backend
subprotocols = ["chat.v1"]
```

and serve it:

```php
$worker->serveWebSocket(function (WebSocket $socket, Worker $worker): ?string {
    if ($socket->event === WebSocket::OPEN) {
        $socket->join('lobby');   // authenticated: the URI and headers are the client's, so read the
                                  // token here. `join()` returns void, so it cannot be a match arm.
        return null;              // an `open` may also send a greeting by returning a string
    }

    return match ($socket->event) {
        WebSocket::MESSAGE => handle($socket->json(), $socket),
        WebSocket::CLOSE   => null,   // free per-connection state here
        default            => null,
    };
});
```

The return value determines the reply: a string sends a frame with the same type as the incoming frame;
`null` sends nothing. `CLOSE` events cannot be answered. If a handler throws, the error is reported and
an empty response is sent; the connection remains open. Close it deliberately with
`$socket->close(1008)`.

A worker that serves **pages and sockets** registers both and calls `run()` once:

```php
$worker->onWebSocket($handleMessage);
$worker->run($servePage);
```

| `WebSocket` member                     | Purpose                                                                                  |
| -------------------------------------- | ---------------------------------------------------------------------------------------- |
| `$event`                               | `OPEN`, `MESSAGE` or `CLOSE`                                                             |
| `$connection`                          | This connection's ID, used by `sendTo()` and `except`                                  |
| `$payload`, `$binary`, `json()`        | Message bytes, frame type, and decoded JSON (`null` if it is not JSON)                  |
| `$uri`, `query()`, `header($name)`     | Handshake request target, decoded query, and client headers                             |
| `$protocol`, `$site`                   | Negotiated subprotocol and owning site                                                  |
| `$remoteUser`, `$clientCertSubject`, `$clientCertCn` | The authenticated user and the verified client certificate's subject and CN (empty when none) |
| `send($payload, $binary?)`             | Send a frame on this connection                                                         |
| `sendTo($connection, $payload, ?)`     | Send to another connection by ID                                                        |
| `publish($channel, $payload, ?)`       | Send to every connection in a channel                                                   |
| `join()`, `leave()`, `channels()`      | Manage channel membership in the server registry                                       |
| `close($code)`, `connectionCount()`    | Close with a code; count connections                                                    |

`publish()` sends to a channel in one call, with no worker slot per recipient. It returns
`['delivered' => n, 'closed' => [...]]`; `closed` lists clients that could not keep up and are being
disconnected with `1011`.

> **PHP handles events; it does not poll sockets.** Between requests, the worker waits for work. A handler
> can send through the `WebSocket` helpers, while a cron job or queue consumer can publish through
> `Rpc::websocket()`. Volucer delivers to each recipient without a separate PHP call.

### `WebsocketClient`

Use `WebsocketClient` from a process that does not serve requests, such as a cron job, queue consumer, or
CLI tool:

```php
$rpc = Rpc::connect();
$sent = $rpc->websocket()->publish('lobby', json_encode(['text' => 'the market opened']));
```

It targets connections by channel or ID: `publish($channel, ?)`, `send($connection, ?)`,
`close($connection, $code)`, `connections($channel?)`, and `channels()`. These methods use the same
`websocket.*` calls as worker handlers. The backend's `services` must include `websocket` to grant access.

### `Supervisor`

The `attach` half, in its own class because it is a different call: `Worker` serves one connection
the server opened, and `Supervisor` serves many, forking one child each. See
[Attaching instead of spawning](#attaching-instead-of-spawning).

| Method                                               | Purpose                                                                                       |
| ---------------------------------------------------- | --------------------------------------------------------------------------------------------- |
| `Supervisor::serve($handler, …)`                     | the relay from the environment; `$children` named — see [the four shapes](#attaching-instead-of-spawning) |
| `Supervisor::serve($relay, $handler, $children = 0)` | listen on `unix:/path` or `host:port`, fork per connection, block                             |
| `Supervisor::listen($relay)`                         | bind only, for an application that owns its own accept loop; binds a temporary name and renames onto the path, so a live sibling is never unlinked |
| `Supervisor::relayPath($relay)`                      | the path of a `unix:` relay, or `null` for a TCP one                                          |
| `Supervisor::grpcForkHazard()`                       | why a forking PHP will stall, or `null` — see [the grpc note](#attaching-instead-of-spawning) |
| `Supervisor::bootId()`                               | the master boot every child reports as `boot_id`, or `0` before `serve()` stamps it            |
| `Supervisor::UNIX_PREFIX`                            | `'unix:'` — volucer's convention, not PHP's                                                   |

`recycle()` is what an application calls when it has put itself into a state it cannot clean up —
a leaked global, a stuck connection, a fat static cache. The server sees `keep_alive = false` in
`END` and boots a replacement; the request that asked is still answered normally, so a handler
never has to choose between responding and being cleaned up.

### `Session`

A worker is not a SAPI, so the session half of what PHP normally does for an application is
missing: nothing reads the `Cookie` header, and `header()`/`setcookie()` cannot deliver the
`Set-Cookie` back. `Volucer\Session` does both, and every framework bridge should use it rather
than reimplement it.

| Method                       | Purpose                                                                            |
| ---------------------------- | ---------------------------------------------------------------------------------- |
| `begin($request)`            | adopt the session the request presented, and relax PHP's cookie handling           |
| `beginWithCookies($cookies)` | the same, for a request that is not a `Volucer\Request` (PSR-7, a framework's own) |
| `applyTo($response)`         | **add the `Set-Cookie` and end the request** — the normal call                     |
| `cookie()`                   | the `Set-Cookie` value alone, for a response object this SDK does not own          |
| `end()`                      | end the session and forget the id, if you did not use `applyTo()`                  |

```php
$session = new Session();

$handler = static function (Request $request, Worker $worker) use ($session): Response {
    $session->begin($request);

    session_start();              // the application's own choice, as under FPM
    $_SESSION['seen'] = true;

    return $session->applyTo(Response::text('ok'));
};
```

**`applyTo()` ends the request as well, deliberately.** `session_id()` outlives the request, so a
client arriving with no cookie would otherwise inherit the previous client's session — and reading
the id _after_ ending the session yields `''`, which means a caller that gets the order wrong drops
the cookie **silently**: the session is created on every request, and nothing logs a word. Fusing
the two removes the opportunity. Calling `end()` as well is harmless.

A session is not started for you. A request that never calls `session_start()` — a 404, a static
file — creates no session and gets no cookie, exactly as under FPM.

Each `END` frame reports `peak_memory_bytes` for **that request**, not for the process. The worker
reads `memory_get_peak_usage(true)` and then calls `memory_reset_peak_usage()`, so a spike in one
request does not make the server recycle the worker after every later one. That reset exists on
PHP 8.2+, which is the SDK's floor; a version below the stated minimum would leave the figure cumulative, so a
`memory_limit_mb` threshold recycles more eagerly there. The same figure is available between
requests via the `report` control.

## Example

[`example/worker.php`](example/worker.php) is a runnable worker with `/`, `/health`, `/echo`,
`/big`, `/boom` and `/recycle` routes — including a route that throws (to show that a failing
request does not kill the process) and one that asks to be recycled. `/echo` also echoes the raw
request body back, which is how the pool tests confirm a body arrived as bytes rather than merely
arrived.

To drive it by hand you need something that speaks the protocol; the test below does exactly
that, over a real pipe. It lives in the server repository, because it is the Rust side that
drives this PHP file — clone
[`sailantis/volucer`](https://github.com/sailantis/volucer) and run it there:

```bash
cargo test -p volucer-worker --test php_worker
```

And the server side of the contract — spawning, handshaking, recycling, shutdown — is covered
against real worker processes by:

```bash
cargo test -p volucer-server --test worker_pool
```

Those tests are also the honest answer to "how do you know it works": a Rust client writes
REQUEST frames into a live `php worker.php` and reads the RESPONSE back, so both implementations
are held to the same wire format with a real process in between. They skip themselves, with a
printed reason, when no `php` is on `PATH`.

[`example/supervisor.php`](example/supervisor.php) is a runnable supervisor, so the two files can be
compared directly:

```bash
php example/supervisor.php unix:/tmp/workers.sock
```

It serves `/`, `/health` and `/boom` (which throws, to show that one failing request does not take
the supervisor with it). `/health` reports the pid and how long ago the master booted — ask it twice
and you get two pids and the same boot time, which is the fork working.

[`example/rpc.php`](example/rpc.php) is the third shape: a plain script served by `php-cgi`, which
reaches the same services through `[rpc]` instead of a channel. The TOML it needs is in its own
header comment. Its `/rpc.php/cache`, `/rpc.php/lock` and `/rpc.php/boom` routes cover the three
things a FastCGI application does with the call plane — store, coordinate, and report a refusal.

### A runnable gRPC service

[`example/serve-grpc.php`](example/serve-grpc.php) is a complete gRPC service: a proto file, the
`protoc` output, a handler, and the backend TOML in its header comment.

```bash
composer install                       # google/protobuf, for the runtime and the editor
php example/serve-grpc.php             # waits for the server, as any worker does
```

The generated classes are committed, so a fresh clone works with no `protoc`. Regenerate them after
editing the proto:

```bash
protoc --php_out=example/gen example/grpc.proto
```

`composer install` is required, not merely convenient: a generated class extends
`\Google\Protobuf\Internal\Message` and calls `GPBMetadata\…::initOnce()` in its constructor, so
without the runtime it cannot even be constructed. The `google/protobuf` dev dependency supplies that
runtime — and the files an editor indexes to resolve the parent class, which is why installing it
matters even when `ext-protobuf` is also loaded. With both, the extension wins at runtime.

Both examples therefore share one setup: `composer install`, then run. [`example/grpc-client.php`](example/grpc-client.php)
is the other end of the worker pipe, so you can see the whole exchange without a server and without
the `grpc` extension:

```bash
php example/grpc-client.php
```

It performs the handshake, then five separate calls through real worker processes, and checks what
comes back at each step — a successful call, a call the handler refuses with a status, a method
nobody registered, and an HTTP request reaching a gRPC-only worker. Everything is asserted against
the bytes, so a passing run is the evidence: `grpc-status: 0` with a decoded `HelloReply`, then
`grpc-status: 7` and `12` with their reasons, then a 404 that is not answered as a call. It prints
each check as it goes rather than only a verdict, because the point of an example is to be read.

Against a real server the same thing looks like this — volucer serves gRPC over HTTP/1.1 too, so
`curl` is enough:

```bash
printf '\x00\x00\x00\x00\x07\x0a\x03ada\x10\x02' > request.bin
curl -sS -X POST -H 'content-type: application/grpc+proto' -H 'te: trailers' \
     --data-binary @request.bin -D - -o reply.bin \
     http://127.0.0.1:8001/greeter.v1.Greeter/SayHello
```

The response head carries `trailer: grpc-status, grpc-message` and `grpc-status: 0`; `reply.bin` is
one framed `HelloReply`. Ask for an unimplemented method and the HTTP status is still 200, with
`grpc-status: 12` in the trailers — the outcome is the same shape whether or not the call worked.

## Tests

```bash
php tests/run.php          # 410 assertions, no PHPUnit needed
```

- `tests/WireFormatTest.php` pins the header layout, CRC-32C and the **exact golden bytes** —
  the same literals that `crates/volucer-worker/tests/wire_format.rs` in the
  [`sailantis/volucer`](https://github.com/sailantis/volucer) repository asserts, so if
  either implementation drifts, one of the two suites fails.
- `tests/WorkerTest.php` drives a `Worker` over in-memory streams: output capture, chunking,
  request bodies, control frames, error recovery, and the framing failures.
- `tests/SupervisorTest.php` runs a **real supervisor** and speaks the protocol to it over a real
  `AF_UNIX` socket, because every failure mode `Supervisor` has is a process failure: a child that
  inherits the listener and never closes it, a child that never exits so the slot never comes back,
  a zombie per connection, a socket file left behind for the next start. It also covers the recycle
  race — a peer that sends `CONTROL drain` and closes without reading the ack, which is what
  `Slot::stop()` does on every attached recycle. The fork half is skipped on Windows, where `pcntl`
  does not exist; the pure half (`relayPath()`, the argument checks, the refusal) runs everywhere.
- `tests/RpcTest.php` drives `Rpc` over `stream_socket_pair()` for every answer-shaped case — a
  served call, a refusal, an undecided one, a frame a caller should never see, a payload that is not
  JSON, a declared length past what the client will allocate — and then starts a **real client
  process** against a loopback listener for the two cases a pair cannot show: that the client
  connects, and that a broken connection is not remembered. The socket pair is `STREAM_PF_INET`
  rather than `STREAM_PF_UNIX`, because the latter does not exist on Windows and this file has to
  run there too.

Running the suite prints a `WARNING-MARKER` line on stderr. That is the mechanism working, not a
failure: the warning went to stderr instead of into a frame.

## Requirements and versions

- PHP **8.2+** — the floor is `memory_reset_peak_usage()`, which the SDK calls to make each `END`
  report that request's peak rather than a figure that never falls (see above); `readonly`
  constructor promotion is the syntax floor and is older. Verified passing the full suite on
  **8.2.23, 8.3.31, 8.4.24 and 8.5.9**. PHP 8.0 and 8.1 are below the floor and untested; 8.0
  additionally fails to parse the SDK.
- `ext-hash` for `hash('crc32c', …)` — that is how the checksum is computed without
  reimplementing the polynomial, and it matches `crc32c` in Rust exactly. With the checksum
  option below turned on, the frame codec skips the hash entirely; nothing else in the SDK uses
  `ext-hash`, so a deployment that always turns it off could in principle drop the extension.
- `ext-json`.
- **ext-pcntl**, for `Volucer\Supervisor` only. `Worker` needs nothing beyond `ext-hash` and
  `ext-json`, and a `worker` backend needs no extension at all; the supervisor is the one part that
  cannot exist without `fork()`, and it says so rather than degrading to one process when the
  extension is missing.

The protocol version is `1`. A worker and a server that disagree are caught at the handshake
rather than on the first request.

**Server compatibility.** Protocol version `1` is unchanged since the first release and works with
released Volucer servers. Worker capabilities (`no_checksum`, `stream_request_body`, `answers_ping`,
`boot_id`) are optional `HELLO_ACK` fields: older servers use their default values and ignore unknown
fields. Server and SDK releases can advance independently; server `0.8.0` works with SDK `0.6.0`, as
server `0.5.0` did. The protocol version defines compatibility, not the build number.

Two limits are worth knowing. **`ext-pcntl` and `Volucer\Supervisor` are Unix-only**, so a supervisor
deployment needs a Unix host; a `worker` backend does not. And **gRPC needs the server to be told which
services it may route** (`grpc_services`, `grpc_proto` or `grpc_serve_any` in the backend table), or
calls are refused before reaching a worker — the SDK side is only the worker's half.

### Skipping the checksum

A server may offer, in its `HELLO`, to let the worker stop computing the per-frame CRC-32C. The
SDK accepts only when the field is the JSON literal `true` — a `1`, a `"yes"` or a missing key all
read as "no", because a field that switches off an integrity check should take exactly one
spelling — and it echoes the answer in its `HELLO_ACK`. Both ends verify the handshake itself, so
the exchange that carries the agreement is protected; only the frames after it are unchecked.

Nothing has to be configured here: an older server sends no such field and the worker keeps
checksumming. And a server that sends an unchecked frame to a worker that never agreed gets a
protocol error rather than a silent downgrade. See
[`docs/worker-protocol.md`](https://github.com/sailantis/volucer/blob/main/docs/worker-protocol.md)
for the wire details.

The build is separate from the protocol version and travels in the handshake's `runtime` field as
`volucer-worker-php/<build>`, so which build a worker is running is visible from the server rather than
only from the host. It is deliberately not a protocol change: `runtime` is a free-form string, so a server
that ignores it behaves exactly as before.

`Worker::build()` asks Composer about this package **by name** — the three cases that produces:

| Situation                | `build()`       | Why                                                 |
| ------------------------ | --------------- | --------------------------------------------------- |
| Installed as a release   | `0.1.1+7c6945f` | The version names it, the commit pins it exactly    |
| A `dev-main` requirement | `7c6945f`       | No meaningful version, so the commit _is_ the build |
| No Composer at all       | `unknown`       | A bare `php worker.php` never went through Composer |

It is asked by name rather than through `getRootPackage()`, which returns the **consuming application** —
that would report the host's build under the worker's own name, which is a plausible-looking answer and the
wrong one. The last row is not a failure: a worker that cannot name its build can still serve requests, and
should not refuse to start over a diagnostic.

There is deliberately no `Worker::VERSION` constant, and no tag-based check in the suite. While the API is
settling, `main` is the artifact, and a version literal would be one more thing to keep true by hand on
every change. The commit identifies the build, and it is the same reference a consuming application's
`composer.lock` pins — so what a worker reports is what the application can be reproduced from.

The protocol version and the build move independently: a fix that changes no wire behaviour is a new commit,
while a wire change is a protocol version _and_ a release.

The SDK relies on `stream_get_contents($stream, $n)` for exact reads, which blocks until it has
`$n` bytes or reaches EOF and handles partial reads internally. That is deliberate: hand-rolling
an `fread` loop is the bug-prone part of every pipe protocol, and this call is why the SDK does
not contain one.

## License

MIT — see [LICENSE](LICENSE).
