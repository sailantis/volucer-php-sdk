# Changelog

All notable changes to `sailantis/volucer-worker` are recorded here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[semantic versioning](https://semver.org/spec/v2.0.0.html).

Versions are also tagged in git, and `composer require` resolves to the highest tag — so a fix
listed here as unreleased is not installed by anyone until the tag exists.

## [Unreleased]

## [0.9.0] - 2027-01-01

A **minor** release: a `Transport` interface and `EmbeddedTransport` let one HTTP loop serve
both the pipe/socket worker protocol and a volucer `embedded_language` worker lane. `Worker`
now implements `Transport`.

### Added

- **`Volucer\Transport`** — the interface a request-serving channel implements: `run(callable
  $handler)` and `emitLog(string $message, string $level = 'info')`. `Volucer\Worker`
  implements it alongside `CallPlane`, so an adapter such as azera-volucer can depend on the
  interface and serve both transports from one loop.
- **`Volucer\EmbeddedTransport`** — the `Transport` for an `embedded_language` worker lane,
  taking requests from the embedded module and sending buffered or streamed responses.
  Construction fails when the embedded module functions are absent; only ordinary HTTP
  requests are served (gRPC, WebSocket events and `call()` stay on the pipe `Worker`).

## [0.8.0] - 2026-12-30

A **minor** release: requests and WebSocket events now expose the authenticated user
(`REMOTE_USER`) and the verified client certificate from mutual TLS. A server without either
sends nothing and nothing changes.

### Added

- `Request::$remoteUser`, and `REMOTE_USER` and `AUTH_TYPE` in `serverVars()`, for a request that
  volucer's `basic_auth` authenticated. A server without it sends nothing and nothing changes.
- `WebSocket::$remoteUser`, the same name on every event of an authenticated connection.
- `Request::$clientCertSubject` and `Request::$clientCertCn`, read from the request head's
  `client_cert` object, and `SSL_CLIENT_VERIFY`, `SSL_CLIENT_S_DN` and `SSL_CLIENT_S_DN_CN` in
  `serverVars()` for a connection volucer verified with mutual TLS. A server without it sends
  nothing and nothing changes.
- `WebSocket::$clientCertSubject` and `WebSocket::$clientCertCn`, the same on every event of a
  connection that presented a verified client certificate.

## [0.7.0] - 2026-12-09

### Added

- **`Volucer\Grpc\ServiceRegistry`** loads an application's gRPC registrations from
  `grpc-services.php` in the project root: `load(ServiceDispatcher, string $projectRoot)` applies
  the file's callable to the supplied dispatcher and returns it. If the file is absent, the
  dispatcher remains empty and calls return `UNIMPLEMENTED`. The file must return a callable;
  otherwise, loading fails during boot before the first call.

  The registry is framework-agnostic: the dispatcher already provides the resolver that builds
  handlers, so loading the file does not require a container. The `azera-volucer`, `laravel-volucer`,
  `symfony-volucer`, and `spiral-volucer` adapters now use this registry for registration loading
  and retain their dispatcher-specific setup.

## [0.6.0] - 2026-12-09

### Added

- **`Volucer\Grpc\ServiceDispatcher`** handles service registration, handler-method
  discovery, message framing, and exception-to-status mapping.
  `handle(Request): GrpcResponse` handles one call without throwing. A resolver
  callable supplied by the application resolves handlers once during registration.
- **gRPC support types:** `ServiceMethod`, `MessageFramer`, `Context`, and
  `GrpcStatusException` are public for use outside the dispatcher. `Context` exposes
  call metadata (request headers without the HTTP envelope), peer address, cookies,
  scheme, and values added by wrappers.

  The SDK does not include or require a protobuf codec. Messages must provide
  `mergeFromString(string): void` and `serializeToString(): string`, as
  `protoc`-generated classes do. Applications can use `google/protobuf` or
  `ext-protobuf`; HTTP-only applications do not need a codec.
- **Handler discovery uses method signatures, not interfaces.** Public methods with
  the signature `(Context $ctx, Req $in): Reply` are RPC methods when `Req` and
  `Reply` are message classes. Generated service interfaces are not required and
  cannot be implemented because they use a different context type.
- **A runnable gRPC example.** `example/serve-grpc.php` is a complete service —
  proto, generated classes, handler and backend TOML — and
  `example/grpc-client.php` drives it through real worker processes with no server
  and no `grpc` extension, asserting the reply, a handler-chosen status, an
  unimplemented method and an HTTP request reaching a gRPC-only worker. It also
  documents calling the worker through a real server with `curl`: Volucer serves
  gRPC over HTTP/1.1 as well as HTTP/2.

  The generated classes are committed and `google/protobuf` is a dev dependency,
  so the example needs neither `protoc` nor an editor plugin — but it does need
  `composer install`, because a generated class cannot be constructed without the
  runtime it extends.

### Notes

- **Protocol compatibility.** The SDK uses protocol version `1`, unchanged since
  the first release, and works with released Volucer servers. Worker capabilities
  (`no_checksum`, `stream_request_body`, `answers_ping`, `boot_id`) are optional
  `HELLO_ACK` fields; older servers treat them as absent, and unknown fields are
  ignored. Server and SDK versions can therefore advance independently: Volucer
  `0.8.0` works with SDK `0.6.0`, as `0.5.0` did. Protocol version defines
  compatibility.

## [0.5.0] - 2026-12-02

### Added

- **Server-owned WebSockets.** `Worker::serveWebSocket($handler)` serves sockets on `worker` and
  `attach` backends; `Worker::onWebSocket($handler)` registers the handler so a worker can serve pages
  and sockets. Events provide a `WebSocket` object with the connection ID, event type, message, and
  handshake URI and headers on `open`, allowing authentication at connection time. The return value
  sends the reply frame; handler errors are reported without closing the connection.

  Volucer owns the socket and parses RFC 6455 frames, so idle connections use no worker slot. Each
  message is handled as an ordinary request, and the handshake advertises the `websocket` capability so
  only compatible workers receive events.

  `WebSocket::send()`, `sendTo()`, and `publish()` send to connections or channels;
  `join()`, `leave()`, and `channels()` manage membership. `close()` closes with a code, and
  `connectionCount()` reports the count. `publish()` reaches all channel members in one round trip;
  its `closed` result identifies slow clients disconnected with `1011`.

- **`Rpc::websocket()` and `WebsocketClient`** let cron jobs, queue consumers, and CLI tools use the
  same `websocket.*` namespace over `[rpc]`, targeting connections or channels without a worker slot.

- **Supervisor boot IDs.** `Supervisor::bootId()` and each child's `HELLO_ACK.boot_id` expose the
  shared Unix-millisecond timestamp set before the first fork. `Worker::setBootId()` sets the value
  for supervised workers; standalone workers retain `0`.

### Fixed

- **Relay handover is inode-aware.** Supervisors publish the socket path atomically, remove it on
  exit only while they own it, and drain when a successor replaces it.
- **Supervisor signal handling is explicit.** `SIGHUP` and `SIGUSR1` direct operators to `SIGUSR2`,
  which gracefully stops the master after workers drain. Children restore the master's signals.
  Windows deployments use `volucer workers restart` or restart the process.
- **Windows support is documented.** The README describes `Supervisor`'s `ext-pcntl` requirement,
  relay limitations, and the lack of shared OPcache between a Windows master and its children.
- **`RpcTest` runs on Linux and Windows**, preferring `AF_UNIX` socket pairs with the existing
  Windows fallback.

## [0.4.2] - 2026-11-16

Installed by `composer require` from this tag. A patch release: the wire protocol, the
configuration and the frames on the socket are untouched.

### Changed

- **The relay argument in `Supervisor::serve()` is now optional.** If omitted, the relay address is
  read from `VOLUCER_RELAY_SOCKET`, so supervisors can pass the handler as the only argument:

  ```php
  Volucer\Supervisor::serve($handler);
  Volucer\Supervisor::serve($handler, children: 4);
  ```

  Existing calls remain supported: `serve($relay, $handler)`, `serve($relay, $handler, $children)`,
  and `serve(null, $handler)` retain their behavior. The method distinguishes the forms by whether a
  second argument is present, not by the first argument's type, because function names can be valid
  handlers. A lone address is rejected because the handler is missing. In the short form, use the
  named argument `children:` to set the child count; a positional second argument is rejected because
  that position is reserved for the handler.

  The signature widened to allow it: `$relay` is now `callable|string|null` rather than `?string`, and
  `$handler` defaults to `null`. The two refusals above throw `InvalidArgumentException` naming the
  right call, where the old signature stopped with a `TypeError` or `ArgumentCountError`.

## [0.4.1] - 2026-11-08

Installed by `composer require` from this tag. A patch release: same frames, same protocol, fewer syscalls. No configuration changes and no API changes.

### Performance

- **A response leaves in one write instead of three.** `respond()` wrote the head, every body frame
  and the terminal frame as separate `fwrite` + `fflush` pairs, so a small response cost three
  `write()` syscalls and three wakeups of the server's relay reader. Nothing in the protocol needs
  them separated: the channel is half-duplex and the server reads frames until `END`, so it never
  waits on the worker in the middle of a response.

  Measured at 32 workers on the warm socket transport, five interleaved rounds each:
  **`/echo` 51,492 → 56,037 rps (+8.8%, 5 of 5 rounds); `/items` 23,695 → 24,756 rps (+4.5%)**.

  Bodies above `COALESCE_MAX_BODY` (1 MiB) still go out frame by frame. Coalescing them would mean
  building the body a second time in memory — a 200 MB download would cost 200 MB of extra peak RSS
  in every worker — which is a worse trade than the syscalls. Both paths are asserted to emit the
  same frames.

- **`Frame::crc32c` reverses its digest with `unpack('N')` instead of `strrev` + `unpack('V')`.**
  Same value, one fewer string copy per frame — 0.18–0.37 µs per call, three or four calls per
  request. Measured alone: **+0.9%**, which is the same order as the run-to-run noise on `/echo`,
  so treat it as a free tidy rather than a result.

## [0.4.0] - 2026-11-07

Installed by `composer require` from this tag. Adds the CGI-globals opt-out and fixes two
request-handling bugs — read _Fixed_ below before upgrading a worker that reads `$_SERVER`.

### Added

- **`Worker::withoutCgiGlobals()`** opts out of installing CGI superglobals. They remain enabled
  by default; the `Request` API works either way.
- **`Request::input()`** provides the `$_REQUEST` merge, with form fields taking precedence over
  query parameters.
- **CGI-compatible request globals.** Populate `$_REQUEST`, and provide `SCRIPT_NAME`, `PHP_SELF`
  and `DOCUMENT_ROOT` in `$_SERVER`.

### Fixed

- **CGI globals and form parsing.** Populate `$_SERVER` on every HTTP request and parse
  `application/x-www-form-urlencoded` bodies into `$_POST` for `POST` requests, including when a
  charset parameter is present. gRPC calls do not receive CGI globals.
- **Handlers that call `exit`.** Send the captured response before the worker is replaced.
  Because PHP's shutdown handler cannot recover the exit code or headers, the response uses status
  `200` and `app_status` `0`; output from later shutdown handlers is discarded.

### Changed

- **Request handling avoids duplicate work.** Build each request once, cache derived request data,
  streamline header mapping, and register the shutdown handler only once per process.

## [0.3.0] - 2026-11-04

Installed by `composer require` from this tag. A deployment still on `0.2.0` has the two
read-deadline bugs described under _Fixed_.

### Added

- **`Multipart`** — parses `multipart/form-data`, so a worker can accept a file upload. The body
  is handed to the parser as it arrives rather than being buffered whole.
- **`Uploads`** — `is_uploaded_file()` and `move_uploaded_file()` semantics for a worker that
  never went through PHP's own upload handling, plus the reason FFI cannot be used to fake it.
- **`StreamedResponse`** — a generated body is emitted as it is produced instead of being held in
  memory until it is complete.
- **Streamed request bodies** — a request whose length the server did not declare is read until
  the `BODY` frame marked `LAST`, rather than rejected.
- **`answers_ping` is advertised in the `HELLO_ACK`.** The SDK has always answered a `PING` with a
  `PONG`, but the server had no way to know that, so it never sent one — and it cannot find out by
  trying, because a worker that does _not_ understand a `PING` treats it as an unknown message type
  and exits, since skipping one would misalign its reader. Announcing the capability is what lets a
  deployment turn on the server's `idle_ping_ms`, which pings an idle connection so that a read
  deadline cannot land on it. A worker on an older SDK simply never advertises it and is never
  pinged, which is what it did before.

  This pairs with the read-deadline fix below and does not replace it: that one makes the worker
  tolerate a deadline, this one lets the server keep the deadline from arriving at all.

### Fixed

- **A read deadline is not a closed connection.** PHP applies `default_socket_timeout` (60 s by
  default) to reads on a socket stream, and `stream_get_contents()` returns `''` both for a read
  that hit that deadline and for a read that hit end-of-file. `readHeader()` read the first as the
  second, so a worker whose server had been quiet for a minute treated it as "the server is
  finished with me", returned from `run()`, and exited — silently, because a clean EOF is the
  documented way to stop a worker. With a pool of N attached workers this happened to **all N at
  once**, and the server answered the next request with a 502 while it rebuilt them. It made any
  low-traffic deployment lose its pool every quiet minute.

  `feof()` separates the two, and it is free. `readHeader()` now waits out a quiet connection and
  returns `null` only for a real close. `readPayload()` had the same bug in a louder form — a
  payload that timed out half-read was reported as a truncated frame, throwing
  `ProtocolException` and killing the worker — and now waits through a deadline via the new
  `readExactly()`.

- **A frame header that arrives in pieces was rejected.** `stream_get_contents($h, 16)` does not
  block until it has 16 bytes; it returns as soon as anything is available, and it returns a
  partial buffer when the deadline lands mid-header. `readHeader()` passed that straight to
  `Header::decode()`, which throws on anything that is not exactly 16 bytes — so a merely _slow_
  server killed the worker with:

      ProtocolException: a frame header is exactly 16 bytes, got 8

  This is the same defect as the one above, reached through the loud door instead of the quiet
  one: a deadline is not a close, whether it lands between frames or in the middle of one.
  `readHeader()` now reassembles, and distinguishes three endings by whether its buffer is empty —
  clean end with an empty buffer is a shutdown (`null`), a clean end with a partial buffer is a
  real truncation (`ProtocolException`, named as one), and a partial buffer that timed out is a
  slow peer and keeps reading.

Setting `default_socket_timeout = -1` also avoids both bugs, and remains supported. It cannot be
relied on as _the_ fix, though: a `-d` flag on the supervisor is invisible to a worker that
inherits the connection, and a framework bootstrap or an application's own `ini_set` can put a
deadline back. The deadline is a policy for how long a _request_ may take, and the protocol
already carries one (`request_timeout`, enforced by the server); a deadline on the idle read is a
different thing and must not be able to end a worker.

### Notes

- Both read-deadline fixes have regression tests that fail against the code they fix.
  `tests/ReadDeadlineTest.php` runs a real worker in a subprocess over a real socket, because a
  `php://memory` stream never times out and a test over one passes against the broken code.

## [0.2.0] — 2026-10-23

### Added

- **`Rpc`** and **`CallPlane`** — the call plane, so a worker can issue calls back to the server.

### Notes

- `Rpc` had existed since `f3d07ad` and was never tagged, while `sailantis/volucer` already
  documented `Volucer\Rpc::connect()` as the FastCGI half of `[rpc]`. A deployment following that
  page installed `0.1.0`, which has no such class, and got `Class "Volucer\Rpc" not found`.

## [0.1.0] — 2026-10-23

First release: the worker protocol, the request/response exchange, and the supervisor.

[Unreleased]: https://github.com/sailantis/volucer-php-sdk/compare/v0.9.0...main
[0.9.0]: https://github.com/sailantis/volucer-php-sdk/compare/v0.8.0...v0.9.0
[0.8.0]: https://github.com/sailantis/volucer-php-sdk/compare/v0.7.0...v0.8.0
[0.4.2]: https://github.com/sailantis/volucer-php-sdk/compare/v0.4.1...v0.4.2
[0.4.1]: https://github.com/sailantis/volucer-php-sdk/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/sailantis/volucer-php-sdk/releases/tag/v0.4.0
[0.3.0]: https://github.com/sailantis/volucer-php-sdk/releases/tag/v0.3.0
[0.2.0]: https://github.com/sailantis/volucer-php-sdk/compare/v0.1.0...v0.2.0
[0.1.0]: https://github.com/sailantis/volucer-php-sdk/releases/tag/v0.1.0
