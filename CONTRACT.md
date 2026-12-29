# Client contract

The PHP client follows v0.3.0 of the LexQ SDK specification. The specification's version
numbers are separate from the client's. [spec/SPEC.md](spec/SPEC.md) is an unchanged copy of
that version and says what the client must do when it calls LexQ. This file lists where the
client does not yet do what that version says, and it maps the specification onto PHP.

## Not followed yet

Until an item is closed, the client does what the item says instead.

- **Cancellation** ([Cancellation](spec/SPEC.md#cancellation)): a call cannot be canceled.
  `execute()` blocks, and takes no argument that cancels it. An exception that the handler of
  a signal throws ends the call without the fallback. During an attempt, that can take until
  the next part of the answer arrives or the attempt ends, because PHP does not run the handler
  while libcurl waits. PHP does not stop a call when the browser that waits for the page
  disconnects: the call runs to its end, and PHP ends the script at its next output, unless
  `ignore_user_abort` is on.
- **Circuit breaker**
  ([Keep a circuit breaker on by default](spec/SPEC.md#3-keep-a-circuit-breaker-on-by-default)):
  PHP-FPM and Apache's PHP module start every web request with new objects. Where the APCu
  extension is off, the breaker there counts only the calls of one web request. Where it is on,
  the processes of one PHP-FPM or Apache server share the breaker, but when APCu runs out of
  memory, it can drop the breaker's state, and the breaker starts over, closed.
- **An answer to a request that is still going out**
  ([Connections](spec/SPEC.md#connections)): over TLS, libcurl gives up a
  connection once it cannot write to it. If a server answers before it has read the whole
  request, and closes the connection at once, the answer can be lost and the attempt ends as
  `connection`. In a test on PHP 8.3 with requests of 1 MiB, that happened to 67 of 200
  attempts with libcurl 8.14.1 and to 163 of 200 with libcurl 7.76.1.
- **An answer that nobody asked for** ([Connections](spec/SPEC.md#connections)): libcurl 8.22.0
  and 8.23.0 use a connection again without checking it when its last answer is less than a
  second old. If an answer that nobody asked for has arrived there by then, the next call takes
  it for its own.
- **Memory** ([Reading a response](spec/SPEC.md#reading-a-response)): PHP ends a script that
  passes its `memory_limit`, and no fallback runs. So the client stops reading a body when PHP
  may have no room for it, and the call ends as `response`, even when the answer carries a
  decision. Memory that PHP keeps from a worker's earlier requests counts as used. The check
  is an estimate: a script that holds very many values of its own can still end during the call,
  as one with an `SplQueue` of 2,000,000 strings did on PHP 8.3 with 32 to 48 MiB free. On PHP
  8.3, a script that only makes the call needed a `memory_limit` of 97M to 149M to read 16 MiB of
  traces like those in the Execution API reference, and of about 1G for 16 MiB of one-digit
  numbers. PHP's default is 128M.
- **Name lookups** ([Give every call a deadline](spec/SPEC.md#1-give-every-call-a-deadline)):
  where PHP was built with a libcurl older than 7.87.0, a call can outlast its deadline while
  a name server does not answer. With libcurl 7.76.1, a call with a deadline of 500 ms took
  10 seconds.
- **Where the client starts** ([Sending a request](spec/SPEC.md#sending-a-request)): the
  client recognizes a web page by `php_uname('s')`, which is `Emscripten` in PHP compiled to
  WebAssembly with Emscripten, so it also refuses to start on a server that runs such a build.
  It recognizes a mobile app only by the environment variable `NATIVEPHP_PLATFORM`, which the
  apps of NativePHP set. In any other mobile app, and in a web page with another build of PHP,
  the client starts.

## Language mapping

| What the specification leaves to each SDK | The PHP client |
|---|---|
| The shape of a call | `execute()` is a blocking call. It returns an `ExecuteResult`: `decision` holds LexQ's decision, or `value` holds the fallback's value and `error` the error. The fallback runs before `execute()` returns. If it throws, `execute()` throws that exception. `$fallback` is a required parameter: a call without one throws an `\ArgumentCountError` before anything is sent, and PHPStan reports the call. A test checks the first, and the run of PHPStan in CI the second. |
| The error type, and how a programming error is reported | The fallback receives a `LexqException`, a subclass of `\RuntimeException`. A programming error makes the constructor or `execute()` throw before anything is sent: a `\TypeError` for an argument of the wrong type, and an `\InvalidArgumentException` for one out of range, such as a deadline of 0 or less, or of more than a day, or a group ID that the specification rules out. In a file without `declare(strict_types=1)`, PHP first converts a scalar of another type, such as `"500"` to `500`. Where the client refuses to start, the constructor throws a `\RuntimeException`. |
| How it writes the reasons and the two values of `source` | As cases of string-backed enums. `Reason::BreakerOpen` is `'breaker_open'`, and the others are `InvalidInput`, `Deadline`, `Timeout`, `Connection`, and `Response`. `Source::LexQ` is `'lexq'`, and `Source::Fallback` is `'fallback'`. When a version of the specification adds a reason, the client adds a case, and [CONTRIBUTING.md](CONTRIBUTING.md) counts that as a breaking change. |
| The exact decimal type, and how to compare two numbers by value | `LexQ\Decimal`, which holds the text LexQ wrote, so `1.50` stays `1.50`. Compare two with `equals()` or `compare()`, whatever their length or exponents. The operators `==`, `<`, and `>` can make floats of the two texts, so `==` is true between `0.1000000000000000000001` and `0.1000000000000000000002`. To calculate with one, pass `(string) $decimal` to a function of the bcmath extension, such as `bcadd()`, which refuses a number written with an exponent. `totalProcessingTimeMs` is an `int`. |
| The text it writes for a number that carries no text of its own | A `float` goes out as `json_encode()` writes it by default, whatever the locale and the ini settings: `0.1` goes out as `0.1`, `150000.0` as `150000`, `0.0001` as `0.0001`, `0.00001` as `1.0e-5`, `1e16` as `10000000000000000`, `1e17` as `1.0e+17`, and `-0.0` as `-0`. An `int` goes out as its decimal digits, and a `BcMath\Number`, a class that PHP has from 8.4 on, with its digits and scale. |
| The cancellation mechanism | None yet. See [Not followed yet](#not-followed-yet). |
| Where it refuses to start | The constructor throws where `php_uname('s')` is `Emscripten`, as in a web page that runs PHP compiled with Emscripten, and where the environment variable `NATIVEPHP_PLATFORM` is `ios` or `android`. A desktop app looks like a server to the client, so the client starts there, and the documentation says to keep the client out of desktop apps. |
| How a field LexQ adds later reaches the caller | `Decision::$data` keeps every field of LexQ's `data` in an array, nested objects and lists included, so a field LexQ adds, even one inside a trace, reaches the caller before the client names it. When a later release gives such a field a property of `Decision`, the property is `null` where LexQ leaves the field out or sends `null`. A trace is an array, so any value of a LexQ enum, `null` included, arrives in it. |
| Which collections it refuses because it cannot rely on their order | None. PHP has no set type, and an array keeps its entries in order. An array that goes out as a JSON object does so in that order, which LexQ ignores. The client refuses every other collection, such as an `ArrayObject` or a generator, because it is an object of a class that the client does not send. |
| Which key names could change how its own objects behave or which types its parser creates, and how it keeps them ordinary keys | None. The client reads each JSON object into an array and never into an object, so a key only ever names an entry of an array. |
| How one client is shared across concurrent calls | A service creates one client and shares it. A call that begins while another runs, as in a signal handler, takes a connection of its own. All calls of a client share its breaker and the connections it keeps. Where APCu is on, other clients and other processes share the breaker too, as [Rules only PHP has](#rules-only-php-has) says. A process that forks can create the client first. |
| The version of HTTP it uses with LexQ, and how it follows [Connections](spec/SPEC.md#connections) | HTTP/1.1 only. See **HTTP** under [Rules only PHP has](#rules-only-php-has). |
| Any rule that only its language has | See [Rules only PHP has](#rules-only-php-has). |

## Rules only PHP has

**Values.** The facts and contexts can hold strings, ints, floats, bools, `null`, arrays, and
objects of three classes: `LexQ\Decimal`, `BcMath\Number`, and `stdClass`. Any other value
fails the call as `invalid_input`, such as an object of another class, an enum case, a
closure, a resource, or a float that is NaN or infinite. The client never runs a method of
such an object, so a class that implements `JsonSerializable` or `Stringable` is refused too.

**Arrays.** PHP has one type for JSON objects and lists, and it turns a key such as `"5"` into
the integer 5.

- An array whose keys are 0, 1, 2, and so on goes out as a list, and so does an empty array.
  Any other array that the client takes goes out as an object, with its keys as strings. The
  facts and the contexts themselves always go out as objects, so an empty array is `{}` there,
  and a list that is not empty is a programming error.
- To send an empty object, or an object whose keys are 0, 1, 2, and so on, cast the array to an
  object: `(object) []`.
- An array whose keys are all integers, 0 among them, fails the call as `invalid_input` when
  it is not a list, because the client cannot tell what it was. `array_filter()` can leave such
  an array, and `array_values()` makes a list of it.
- In a decision, a JSON object is an array too, so one whose keys are 0, 1, 2, and so on comes
  back as a list: `{"0": "a"}` as `['a']`, and `{}` as `[]`. A caller who sends such a value
  again sends a list, so LexQ gets `["a"]` in place of `{"0": "a"}`, unless the caller casts
  the value to an object first. An object with these keys in another order, such as
  `{"1": "b", "0": "a"}`, comes back as an array that the client refuses until it is cast.

**Strings.** PHP strings are bytes. The client reads the escape `\ud800`, an unpaired
surrogate, as the three bytes `"\xed\xa0\x80"`, and writes those bytes as the same escape. In
the facts and contexts, other bytes that are not UTF-8 fail the call as `invalid_input`, and
so does a high surrogate followed by a low one, each as three bytes, because LexQ reads their
two escapes as one character. A group ID that is not UTF-8 is a programming error.
`json_decode()` refuses an unpaired surrogate and makes a float of `1.50`, so the client reads
JSON with its own code.

**Circuit breaker.** Where the client keeps the breaker's state decides which calls share the
breaker.

- Where APCu is on, the state is in APCu. All processes that share its memory, such as the
  workers in all pools of one PHP-FPM server, then share one breaker for each API key, base
  URL, breaker threshold, and cool-down. The names of its entries in APCu hold a SHA-256 hash
  of these four, not the API key itself. Any program that shares this memory can change the
  entries.
- Where APCu is off, the state is in the client object. Each client then has a breaker of its
  own, which no other process shares and which ends with the object. On the command line, APCu
  is off unless the ini setting `apc.enable_cli` is on.
- In APCu, a trial call holds its place for its deadline and about 5 seconds more. When the
  process that makes it dies, a later call can then be the trial. With the ini setting
  `apc.use_request_time` on, APCu takes the start of the request for the current time. A
  process that runs one long request then never sees that time pass, and when it begins a trial
  late, a newer request can begin another one beside it.

**HTTP.** The client sends with the curl extension, over HTTP/1.1 only, and follows no
redirect. It needs TLS 1.2 or later.

- libcurl sends a request again by itself when a kept connection fails before an answer
  arrives, if it can read the body a second time. The client gives it no way to, so every
  attempt is one that the client counts.
- After an attempt times out or ends as `connection`, the client closes every unused
  connection it keeps, so that the next attempt opens a new one.
- Once any part of an answer arrives on a connection that no attempt is using, libcurl does not
  use that connection again, except as [Not followed yet](#not-followed-yet) says. Over
  HTTP/1.1, an answer does not say which request it is for, so libcurl cannot recognize an
  answer that nobody asked for once the next request is on its way.
- The client keeps up to 64 connections open between calls. It never uses one again that no
  call used for 30 seconds, and closes it at the next call.
- Newer versions of libcurl limit the headers of an answer and count those of the interim
  answers before it, and PHP has no option to change that. With libcurl 8.14.1, an attempt
  fails as `connection` when the status lines and headers together pass 300 KiB, when they
  hold more than 5,000 headers, or when one line passes 100 KiB.
- A child process never uses a connection that its parent opened, unless `disable_functions`
  turns off `getmypid()`, by which the client tells the two apart. PHP closes the child's copy
  of each connection when the child ends. Over TLS, that tells LexQ that the connection ends, so
  an attempt that the parent is making then can fail, and its next call opens a new connection.
- The client connects through the proxy that the environment variable `https_proxy`,
  `HTTPS_PROXY`, `all_proxy`, or `ALL_PROXY` names, unless `no_proxy` or `NO_PROXY` lists the
  host. Of the request's headers, the proxy gets only `Host` and `User-Agent`. When it refuses
  the connection, the error message gives the status that it answered, and nothing else it said.
  A base URL that starts with `http://` names this machine, and the client uses no proxy for it.
- The client trusts the root certificates in the file that the ini setting `openssl.cafile` or
  `curl.cainfo` names, and without either, those that PHP's libcurl trusts. The libcurl of PHP
  for Windows trusts none. Until one of the settings names a file there, every call to an
  `https` URL ends as `connection`, or as `breaker_open` while the circuit breaker is open.
- What an error message says about a connection comes from `curl_strerror()` or from the
  client, never from `curl_error()`, whose text can quote the answer.

**Time limits of PHP.** When PHP itself ends a script, as at `max_execution_time`, no fallback
runs. Whether the time that a call waits counts toward that limit depends on the build: PHP
8.6 with thread safety ended a script during a call, and PHP 8.3 without it did not.

**What PHP prints.** `var_dump()` and `print_r()` show nothing of a client, and of a decision
or a result only the trace ID, the source, and the reason. `json_encode()`, `var_export()`,
`serialize()`, and a cast to an array give everything that a decision or a result holds, facts
included, except that `json_encode()` leaves out the message of an error. A client refuses to be
serialized. An exception keeps the arguments of the calls that led to it while
`zend.exception_ignore_args` is off, and the client marks those that hold the API key, a fact, a
context, or the body of an answer, so that PHP hides them there. PHP refuses to serialize an
`ExecuteResult` whose error keeps such arguments.

**Text.** In a key path in an error message, the client also escapes each code point that the
Unicode tables of PHP's PCRE library leave unassigned (`Cn`), because a later version of
Unicode can make it a format character. In LexQ's message, a run of them becomes one space.
