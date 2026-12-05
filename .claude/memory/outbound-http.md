# Outbound HTTP

**Always** get a Guzzle client from `$container->httpFactory->makeClient()`. Never write `new Client()`. The factory pushes the forbidden-IP-ranges middleware (GHSA-6234-p3mh-7j3x) onto the handler stack, so every call site inherits SSRF protection for free; a hand-built client has none.

- Need a custom handler stack? Pass it as the `$stack` **parameter**. Passing a `handler` key in `$clientOptions` replaces the whole stack, drops the guard, and now throws a `LogicException`.
- `tests/Unit/Architecture/NoDirectGuzzleClientTest.php` enforces this.
- Writing a non-HTTP outbound connection (raw socket, another protocol) that no factory can wrap? Call `ForbiddenIpRanges::fromConfig($container)->isForbiddenHost($host)` by hand before connecting, and say why in a comment. `Site::getCertificateInformation()` is the worked example.


## Guzzle 8 strictness

- Only `ResponseException` (and its subclasses) has `getResponse()`; `hasResponse()` is gone. Type rejection handlers as `Throwable`: network failures are not `RequestException`s.
- Header values and `auth` elements must be strings; `form_params` must not contain objects. Cast values coming from site configuration or from a site's JSON replies.

**Why:** Guzzle 7 cast or tolerated these; Guzzle 8 throws, and only when the odd value actually shows up at run time.

**How to apply:** when writing request options or exception handling, cast to the documented type at the call site and cover the odd input with a `MockHandler` test (see `tests/Integration/Library/Http/GuzzleEightCompatibilityTest.php`).
