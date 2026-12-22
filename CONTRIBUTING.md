# Contributing

These rules cover every change to this repository. What the package must do is in the LexQ
SDK specification, copied into [spec/SPEC.md](spec/SPEC.md), and how it does that in PHP is
in [CONTRACT.md](CONTRACT.md). The repository holds the client, its contract tests, and
`src/Internal/Contract.php`, which `scripts/generate-contract.php` writes from
`spec/values.json`.

- No test calls LexQ, and a test that needs a server uses a fake one. A change to how a call
  is sent or read also gets one real call against a live tenant before it lands. Outputs
  pasted into the README or comments come from a real run, and the pull request says which
  run.
- Sanitize pasted output. API keys, tenant IDs, user IDs, and personal data become
  placeholders. Apart from those, decision payloads stay exactly as they came back.
- Apart from `$data`, the properties of `Decision` are only fields that LexQ sends, taken from
  the Execution API reference and a real response. What the client's own result adds is in
  [Returning a decision](spec/SPEC.md#returning-a-decision).
- `spec/` holds `SPEC.md` and `values.json`, unchanged copies of one version of the
  specification, and `spec.lock`, which records that version and the SHA-256 of each copy.
  Never edit these files by hand. To report a problem in the specification, open an issue in
  this repository. Maintainers replace the three files together when the package moves to
  another version of the specification, in one pull request that also names that version in
  `CONTRACT.md` and either changes the code and the tests to match or lists in `CONTRACT.md`
  what the code does not do yet. The tests fail when `spec/` does not hold exactly the three
  files, when one of them is not a regular file, when a copy's SHA-256 differs from the lock,
  or when `CONTRACT.md` names a version other than the lock's, names the lock's more than
  once, or leaves it out. Any string written like `v1.2.3` counts as a version, even one
  meant as a tag of this package.
- `spec/values.json` holds the LexQ enums and constants the specification uses, the error
  codes it names, and the defaults. From it, `scripts/generate-contract.php` writes every
  default and the LexQ constants the script lists into `src/Internal/Contract.php`, and the
  tests fail when that file is not what the script writes. Never edit that file by hand. When a
  new version of the specification adds a default, the script and the tests fail until the
  script lists it.
- The package requires no other package, only the curl extension of PHP. Add a requirement
  only with a reason in the pull request. Every package it requires ships into every
  customer's server, and Composer installs one version of each, so the version a customer's
  application already uses can replace the one this package was tested with.
- Errors and logging follow [Errors](spec/SPEC.md#errors) in the specification. A value that
  must stay out of stack traces, such as the API key, a fact, or a part of an answer, goes
  only into parameters marked `#[\SensitiveParameter]`.
- Release only from a tag. Raise `VERSION` in `src/Client.php` inside the pull request, where
  a reviewer sees it beside the change that justifies it. After the merge, once CI has passed
  on the commit that the merge adds to main, push the matching `v<version>` tag on that
  commit. The tag itself is the release: Packagist, where Composer finds packages, takes the
  version from it. The release workflow checks that CI passed on the tagged commit, that main
  holds it, and that the tag names the version in `src/Client.php`. Then it waits until
  Packagist lists the version, and checks that it lists the tagged commit. Never move or reuse
  a tag. Packagist keeps the commit that a version was first published with, so a mistake is
  fixed only by releasing another version.
- Pick the version number by what breaks. A change is breaking when a call that used to work
  now fails or does something else. That includes removing or renaming a class, a method, a
  property, or a parameter, since a caller can name an argument; changing a type; making an
  optional argument required; narrowing the values an argument accepts; and changing a
  safeguard in a way a caller notices. Adding a case to an enum is breaking too, because a
  `match` that lists every case and has no `default` throws on a new one, and so is raising
  the minimum PHP version. Nothing in the namespace `LexQ\Internal` is public. Before `1.0.0`,
  a breaking change raises the minor number. From `1.0.0` on, it raises the major.
- Link only to lexq.io, docs.lexq.io, and public repositories.
- Commit messages take the form `type: description`.

Run commands belong in the README, and the oldest supported PHP version in `composer.json`.
