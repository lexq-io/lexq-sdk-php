# LexQ PHP SDK

The PHP client for the [LexQ](https://lexq.io) execution API. It needs 64-bit PHP 8.3 or
later with the curl extension and libcurl 7.61 or later, and it installs no other package.
Run it on a PHP version that still gets security fixes, in its newest patch release.

```sh
composer require lexq/lexq-php
```

The [Execution API reference](https://docs.lexq.io/api/execution) describes the API this
package calls, and
[When LexQ Is Slow or Unavailable](https://docs.lexq.io/api/execution#when-lexq-is-slow-or-unavailable)
covers what to do when a call fails.

Your backend sends facts, such as an order's amount, and LexQ evaluates your rules and
returns the decision. This package makes that call, with four safeguards:

- Every call has a deadline that covers its retries.
- An attempt that times out or hits a temporary error is sent again with the same
  `Idempotency-Key`. If LexQ has already finished an earlier attempt successfully, it
  returns that result instead of running the decision again, unless a fault on LexQ's side
  keeps it from finding that result. LexQ may have run an attempt that timed out, lost its
  connection, or got a `502` or `504`, so these failures share one retry per call. An
  attempt that could not connect, or got back something other than an HTTP answer the
  client can read, such as a `101`, counts as one of them. After a `503`, a `429`, or the
  error code `I-002`, the call tries again while its deadline and the limit of 4 attempts
  allow. In an organization that uses
  [Fail-open](https://docs.lexq.io/glossary#billing-and-infrastructure), LexQ keeps
  running calls through some outages in its own infrastructure. If the first attempt or a
  retry arrives during an outage that keeps LexQ from checking whether the key is already
  in use, a retry that arrives before LexQ has finished an earlier attempt may run the
  decision again and be billed as a new call.
- A circuit breaker stops calling LexQ for a while when calls keep failing. Where PHP starts
  every web request with new objects, as under PHP-FPM and in Apache's PHP module, the
  breaker needs the APCu extension: see [Circuit breaker](#circuit-breaker).
- Every call requires a fallback, which returns the value your service uses when the call
  fails.

[spec/SPEC.md](spec/SPEC.md) spells out each safeguard and how the package reads LexQ's
responses. It is an unchanged copy of one version of the LexQ SDK specification.
[CONTRACT.md](CONTRACT.md) says which version that is, where the package does not yet do
what that version says, and how the specification maps onto PHP.

## Usage

Run the client on a server. The constructor of `LexQ\Client` throws in a web page that runs
PHP compiled with Emscripten, and in an iOS or Android app built with NativePHP, where the API
key would reach every user of the page or the app. For the same reason, keep the client out of
every other page and app that runs on its users' own devices, such as a desktop app. The client
starts there, because it cannot always tell them from a server.

```php
<?php

declare(strict_types=1);

use LexQ\Client;
use LexQ\Decimal;
use LexQ\LexqException;

// Create one client and share it: its calls share its connections and its circuit breaker.
$client = new Client((string) getenv('LEXQ_API_KEY'));

/** Returns what to charge for an order, or null when a rule blocked it. */
function charge(Client $client, string $groupId, string $orderId, string $customerKey, Decimal $amount): ?Decimal
{
    $result = $client->execute(
        $groupId,
        ['paymentAmount' => $amount, 'customerTier' => 'VIP'],
        // What your service does when the call fails: here, charge the full amount.
        fallback: static fn(LexqException $error): Decimal => $amount,
        // A/B routing reads trafficKey from the contexts. In the facts it is ignored.
        // Make it a surrogate key or a keyed hash, never an email address or a phone number.
        // Send it as a string: as JSON numbers, 109 and 109.0 can get different versions.
        contexts: ['trafficKey' => $customerKey],
        idempotencyKey: "checkout-$orderId",
    );
    $decision = $result->decision;
    if ($decision === null) {
        // $result->error says why the call failed.
        return $result->value;
    }

    // Store $decision->traceId with the order.
    // A BLOCK action does not fail the call. It sets isBlocked: true in one of the layers.
    foreach ([$decision->generatedVariables, $decision->mutatedFacts, $decision->inputFacts] as $layer) {
        if (($layer['isBlocked'] ?? null) === true) {
            // $decision->decisionTraces says why each rule LexQ evaluated fired or did not.
            return null;
        }
    }
    // A rule that changed paymentAmount put the new value in mutatedFacts.
    $changed = $decision->mutatedFacts['paymentAmount'] ?? null;
    return $changed instanceof Decimal ? $changed : $amount;
}
```

`execute()` returns an `ExecuteResult`. Its `decision` holds LexQ's decision, and
`$decision->data` holds every field of LexQ's `data`, including any that LexQ adds later. Each
field that the [Execution API reference](https://docs.lexq.io/api/execution) shows in `data`
for single-group execution is also a property of `Decision`. The facts come in three layers:
`inputFacts` as LexQ received them, `mutatedFacts` with the new value of each fact the
request sent that a rule changed, and `generatedVariables` with the keys the request did not
send, such as a `SET_FACT` target. A `MUTATE_FACT` that changes `paymentAmount` also adds
`paymentAmount__delta` to `generatedVariables`: the net change from the value the request
sent, not the new value. The property for a layer, the contexts, or a trace list is an empty
array when LexQ leaves it out or sends `null`.

To send a decision's facts in a later call, take each value from `mutatedFacts` or
`generatedVariables` when it is there and from `inputFacts` otherwise, and leave out
`isBlocked` and the keys that end in `__delta`. LexQ answers `400` (`P-068`) when a key
that ends in `__delta` is directly under `facts`, and the fallback runs. Send an earlier
block under another key, such as `previouslyBlocked`: a request that sends
`isBlocked: true` looks blocked whether or not a rule blocked it. PHP has one array type for
JSON objects and lists, so an empty object, or one whose keys are 0, 1, 2, and so on, comes
back as an array that would go out again as a list.
[CONTRACT.md](CONTRACT.md#rules-only-php-has) says how to send it as an object.

Every number in a decision's facts, contexts, and traces is a `LexQ\Decimal` that holds the
text LexQ wrote, so `1.50` stays `1.50`. `totalProcessingTimeMs` is an `int`. Compare two
numbers with `equals()` or `compare()`: the operators `==`, `<`, and `>` can compare two
`Decimal` objects as floats, which hold about 15 digits. To calculate with one, pass
`(string) $amount` to a function of the bcmath extension, such as `bcadd()`, which throws a
`ValueError` for a number written with an exponent, such as `1.0e-7`. To send an exact
amount, pass a `Decimal`. A `float` goes out as `json_encode()` writes it by default, so
`0.1` goes out as `0.1` and `0.0000001` as `1.0e-7`.
[CONTRACT.md](CONTRACT.md#rules-only-php-has) lists the
types the client sends and those it refuses. A string such as `"150000"` stays a string, and
when an enabled rule reads a fact registered as NUMBER, LexQ can answer it with `400`
(`P-060`).

To send a fact you have no value for, put `null` in its place. LexQ keeps the key, but a
condition on a `null` value does not match, even in a rule that blocks. Make sure the group
still decides such a request, as
[When an input is null](https://docs.lexq.io/guides/policy-rules#when-an-input-is-null)
shows. If an enabled rule reads a key that the facts leave out, LexQ answers `400`
(`P-015`) and the call uses the fallback.
[Required vs Optional Facts](https://docs.lexq.io/guides/fact-definitions#required-vs-optional-facts)
says which keys a request must send, and what happens when a `MUTATE_FACT` target is
`null`.

LexQ stores the whole `contexts` object and the idempotency key with the execution, so keep
personal data out of both. An idempotency key is one or more printable ASCII characters
with no space at either end, and LexQ takes up to 255 of them, so hash an ID that is longer
or not ASCII.

By default a call has a 15-second deadline and 10 seconds per attempt. Pass `deadlineMs` to
`execute()` for a web request that cannot wait that long. Keep the deadline longer than it
takes to open a connection to LexQ and get an answer: a call that finds no open connection
free has to open one first, and under PHP-FPM and in Apache's PHP module that is the first
call of every web request.
The deadline covers every attempt and every wait between them, but not the fallback. When PHP
itself ends the script, as at `max_execution_time`, no fallback runs, so keep the deadline
shorter than the time that the script has left. When the deadline runs out after a request
was sent, LexQ may still finish and bill that decision. If it succeeded, repeating the call
within 24 hours with the error's `idempotencyKey` returns it instead of running it again,
unless a fault on LexQ's side keeps LexQ from finding it.
[Retrying a Failed Call](https://docs.lexq.io/api/execution#retrying-a-failed-call) says
what a repeat gets otherwise.

The fallback receives a `LexqException`. `reason` says why the call ended without LexQ's
decision, and `status` and `errorCode` hold the HTTP status and `errorCode` of the answer
that ended the call, if an answer did. When that answer reports a failed execution that
LexQ recorded, such as one that got `P-015`, `traceId` holds the trace ID of its record:
store it as you would a decision's `traceId`. A `500` with `C-004` carries no trace ID.
`attempts` lists every attempt, and `idempotencyKey` holds the key the call used, unless
the key itself was refused. The message is one line and can include LexQ's own message.
The client itself puts neither the API key nor a raw response body in it. When the client
refuses a value in the facts or the contexts, the message names it by its key path, such as
`facts.items[3]`, instead of quoting it. The package logs nothing itself.

`var_dump()` and `print_r()` show only the trace ID of a decision, and nothing of the
client. `json_encode()`, `var_export()`, and `serialize()` give everything a decision holds,
facts included. An exception keeps the arguments of the calls that led to it while the ini
setting `zend.exception_ignore_args` is off. The client hides the API key, the facts, and
the contexts there for its own functions, but not for yours, so turn that setting on in
production.

`execute()` waits for the answer, and runs the fallback before it returns. The client keeps
a connection open after an answer, and a call within the next 30 seconds can use it again.
PHP-FPM and Apache's PHP module destroy the client at the end of each web request, and its
connections close with it.
A process that forks can create the client first: the child never uses a connection that its
parent opened, unless `disable_functions` turns off `getmypid()`. The client uses the proxy
that the environment variable `https_proxy`, `HTTPS_PROXY`, `all_proxy`, or `ALL_PROXY`
names, as libcurl does. The comments in [src/Client.php](src/Client.php) describe every option.

PHP for Windows comes without root certificates, so there the client cannot check LexQ's
certificate, and every call ends with the fallback. In `php.ini`, set `curl.cainfo` to the
full path of a file that holds root certificates, such as the `cacert.pem` that the curl
project publishes.

### Circuit breaker

A call that makes an attempt counts toward the circuit breaker when its deadline runs out,
or its last attempt times out, cannot connect, loses its connection, gets back something
other than an HTTP answer the client can read, such as a `101` that switches protocols, or
gets a 5xx that does not carry `P-003`. `P-003` means an action of one of your rules
failed, not that LexQ is down. By default, after 5 counted calls in a row, calls go
straight to the fallback for 10 seconds, and then one trial call goes through while the
others still get the fallback. If the trial counts, the breaker opens again. If the trial
ends with an answer that does not count, the breaker closes. If the trial makes no attempt,
the next call is the trial.

PHP-FPM and Apache's PHP module start every web request with new objects, so a breaker
inside the client would count only the calls of one web request. Where the
[APCu](https://github.com/krakjoe/apcu) extension is on, the client keeps the breaker in
APCu instead, the memory that the processes of one PHP-FPM or Apache server share. Every
client with the same API key, base URL, and breaker settings then has the same breaker. Turn
APCu on wherever PHP-FPM or Apache's PHP module runs the client. A process that keeps one
client for many calls, such as a queue worker, needs no APCu.

All pools of one PHP-FPM server share that memory, and so do all sites of one Apache server
that runs PHP as a module. A program in another pool or site can therefore open the breaker,
and your calls then get the fallback. If you do not trust every program on the server, run
the client on a PHP-FPM or Apache server of its own, or pass `breaker: false` to turn the
breaker off.

## Development

The tests need PHP 8.3 or later on Linux or macOS, with the extensions that PHPUnit
requires, such as mbstring and dom, and [Composer](https://github.com/composer/composer).
Tests that use the extensions apcu, bcmath, openssl, pcntl, or posix are skipped where one is
missing. Some tests fail in Xdebug's default mode. Where Xdebug is installed, set the
environment variable `XDEBUG_MODE` to `off` before you run these commands:

```sh
composer install
php -d apc.enable_cli=1 vendor/bin/phpunit
vendor/bin/phpstan
```

The tests also check that the copies in `spec/` match the SHA-256 values in
`spec/spec.lock`, that `CONTRACT.md` names the version the lock records, and that
`src/Internal/Contract.php` is what `php scripts/generate-contract.php` writes from
`spec/values.json`.

## Maintenance

I'm Sanghyun Park, and I maintain this package. I write most of it with AI coding
tools, mainly Claude Code. I decide each change, read every commit and diff before I
push it, and merge every pull request myself. Dependabot pushes its own branches to
propose new versions of the CI actions and of the development packages in `composer.lock`,
and I read those changes before I merge them. The rules for changing the package are in
[CONTRIBUTING.md](CONTRIBUTING.md).

## Security

Report a vulnerability privately, as described in [SECURITY.md](SECURITY.md).

## License

[Apache-2.0](LICENSE)
