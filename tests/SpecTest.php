<?php

declare(strict_types=1);

namespace LexQ\Tests;

use LexQ\Internal\Breaker;
use LexQ\Internal\Contract;
use LexQ\Internal\Handles;
use LexQ\Internal\Retry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whether spec/ holds the specification that CONTRACT.md says the client follows. */
final class SpecTest extends TestCase
{
    private const array FILES = ['spec/SPEC.md', 'spec/spec.lock', 'spec/values.json', 'CONTRACT.md'];

    private string $folder = '';

    protected function tearDown(): void
    {
        if ($this->folder !== '') {
            array_map(unlink(...), [...glob("$this->folder/spec/*") ?: [], "$this->folder/CONTRACT.md"]);
            rmdir("$this->folder/spec");
            rmdir($this->folder);
        }
    }

    /** @return array{version: string, files: array<string, array{sha256: string}>} */
    private static function lock(string $root): array
    {
        /** @var array{version: string, files: array<string, array{sha256: string}>} $lock */
        $lock = json_decode((string) file_get_contents("$root/spec/spec.lock"), true, flags: JSON_THROW_ON_ERROR);
        return $lock;
    }

    /** Returns what is wrong with spec/ and with the version that CONTRACT.md names, or an empty string. */
    private static function problem(string $root): string
    {
        $names = array_values(array_diff(scandir("$root/spec") ?: [], ['.', '..']));
        foreach ($names as $name) {
            if (is_link("$root/spec/$name") || !is_file("$root/spec/$name")) {
                return "spec/$name is not a regular file";
            }
        }
        if ($names !== ['SPEC.md', 'spec.lock', 'values.json']) {
            return 'spec/ holds ' . implode(', ', $names);
        }
        $lock = self::lock($root);
        foreach (['SPEC.md', 'values.json'] as $name) {
            if (hash_file('sha256', "$root/spec/$name") !== $lock['files'][$name]['sha256']) {
                return "spec/$name is not the copy that spec/spec.lock records";
            }
        }
        // A version as CONTRACT.md writes it, such as v1.2.3.
        preg_match_all('/\bv[0-9]+\.[0-9]+\.[0-9]+\b/', (string) file_get_contents("$root/CONTRACT.md"), $found);
        return $found[0] === [$lock['version']] ? '' : 'CONTRACT.md names ' . implode(', ', $found[0]) . ", not $lock[version] once";
    }

    public function testTheSpecificationIsTheCopyThatCONTRACTNames(): void
    {
        self::assertSame('', self::problem(dirname(__DIR__)));
    }

    /** @param \Closure(string): mixed $change */
    #[DataProvider('changes')]
    public function testAChangedSpecificationFailsTheCheck(\Closure $change, string $problem): void
    {
        $this->folder = sys_get_temp_dir() . '/lexq-spec-' . bin2hex(random_bytes(8));
        mkdir("$this->folder/spec", recursive: true);
        foreach (self::FILES as $name) {
            copy(dirname(__DIR__) . "/$name", "$this->folder/$name");
        }
        self::assertSame('', self::problem($this->folder));
        $change($this->folder);
        self::assertSame($problem, self::problem($this->folder));
    }

    /** @return iterable<string, array{\Closure(string): mixed, string}> */
    public static function changes(): iterable
    {
        $append = static fn(string $name): \Closure => static fn(string $root) => file_put_contents("$root/$name", ' ', FILE_APPEND);
        $contract = static fn(string $text): \Closure => static fn(string $root) => file_put_contents("$root/CONTRACT.md", $text);
        yield 'another SPEC.md' => [$append('spec/SPEC.md'), 'spec/SPEC.md is not the copy that spec/spec.lock records'];
        yield 'another values.json' => [$append('spec/values.json'), 'spec/values.json is not the copy that spec/spec.lock records'];
        yield 'a link' => [static fn(string $root) => unlink("$root/spec/SPEC.md") && symlink(dirname(__DIR__) . '/spec/SPEC.md', "$root/spec/SPEC.md"), 'spec/SPEC.md is not a regular file'];
        yield 'one file more' => [static fn(string $root) => touch("$root/spec/notes.md"), 'spec/ holds SPEC.md, notes.md, spec.lock, values.json'];
        yield 'one file less' => [static fn(string $root) => unlink("$root/spec/values.json"), 'spec/ holds SPEC.md, spec.lock'];
        $version = self::lock(dirname(__DIR__))['version'];
        yield 'no version' => [$contract(''), "CONTRACT.md names , not $version once"];
        yield 'another version' => [$contract('follows v9.9.9.'), "CONTRACT.md names v9.9.9, not $version once"];
        yield 'the version twice' => [$contract("$version, $version"), "CONTRACT.md names $version, $version, not $version once"];
    }

    /** @return array{constants: array<string, int>, errorCodes: list<array{code: string, httpStatus: int}>} */
    private static function values(): array
    {
        /** @var array{constants: array<string, int>, errorCodes: list<array{code: string, httpStatus: int}>} $values */
        $values = json_decode((string) file_get_contents(dirname(__DIR__) . '/spec/values.json'), true, flags: JSON_THROW_ON_ERROR);
        return $values;
    }

    /** Returns the words of a file with one space between them, without the stars of its comments. */
    private static function words(string $name): string
    {
        $text = (string) file_get_contents(dirname(__DIR__) . "/$name");
        return (string) preg_replace(['/^\s*\*/m', '/\s+/'], ' ', $text);
    }

    public function testTheDocumentationStatesTheValuesOfTheClient(): void
    {
        $values = self::values();
        $keyLength = $values['constants']['IDEMPOTENCY_KEY_MAX_LENGTH'];
        $hours = $values['constants']['REPLAY_RETENTION_HOURS'];
        $deadline = intdiv(Contract::DEFAULT_DEADLINE_MS, 1000);
        $attempt = intdiv(Contract::DEFAULT_ATTEMPT_TIMEOUT_MS, 1000);
        $cooldown = intdiv(Contract::DEFAULT_BREAKER_COOLDOWN_MS, 1000);
        ['MOST' => $most, 'LONGEST_WAIT' => $longest] = (new \ReflectionClass(Handles::class))->getConstants();
        ['GRACE_SECONDS' => $grace] = (new \ReflectionClass(Breaker::class))->getConstants();
        self::assertIsInt($most);
        self::assertIsInt($longest);
        self::assertIsInt($grace);
        $unused = intdiv($longest, 1_000_000_000);
        foreach ([
            ['src/Client.php', "LexQ takes up to $keyLength of them"],
            ['src/LexqException.php', "this key within $hours hours"],
            ['README.md', 'the limit of ' . Contract::MAX_ATTEMPTS . ' attempts'],
            ['README.md', "a call has a $deadline-second deadline and $attempt seconds per attempt"],
            ['README.md', 'after ' . Contract::DEFAULT_BREAKER_THRESHOLD . " counted calls in a row, calls go straight to the fallback for $cooldown seconds"],
            ['README.md', "LexQ takes up to $keyLength of them"],
            ['README.md', "repeating the call within $hours hours"],
            ['README.md', "a call within the next $unused seconds can use it again"],
            ['CONTRACT.md', "keeps up to $most connections open between calls. It never uses one again that no call used for $unused seconds"],
            ['CONTRACT.md', "holds its place for its deadline and about $grace seconds more"],
        ] as [$file, $statement]) {
            self::assertStringContainsString($statement, self::words($file), $file);
        }

        // The README gives a code its status as in `400` (`P-015`) or a `500` with `C-004`.
        $statuses = array_column($values['errorCodes'], 'httpStatus', 'code');
        $stated = preg_match_all('/`([0-9]{3})` (?:\(|with )`([A-Z]+-[0-9]{3})`/', self::words('README.md'), $found, PREG_SET_ORDER);
        self::assertNotSame(0, $stated);
        foreach ($found as [, $status, $code]) {
            self::assertSame($statuses[$code] ?? null, (int) $status, $code);
        }
    }

    public function testTheDocumentationAndCINameTheOldestVersions(): void
    {
        /** @var array{require: array<string, string>, config: array{platform: array{php: string}}} $package */
        $package = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $php = substr($package['require']['php'], strlen('>='));
        $curl = substr($package['require']['lib-curl'], strlen('>='));
        self::assertMatchesRegularExpression('/^8\.[0-9]+$/D', $php);
        self::assertSame("$php.0", $package['config']['platform']['php']);
        self::assertStringContainsString("It needs 64-bit PHP $php or later with the curl extension and libcurl $curl or later", self::words('README.md'));
        self::assertStringContainsString("The tests need PHP $php or later", self::words('README.md'));
        self::assertStringContainsString("php: [\"$php\", ", self::words('.github/workflows/ci.yml'));
    }

    public function testTheCodesAreInTheSpecification(): void
    {
        $values = self::values();
        $codes = array_filter((new \ReflectionClass(Retry::class))->getConstants(), is_string(...));
        self::assertCount(4, $codes);
        self::assertSame([], array_diff($codes, array_column($values['errorCodes'], 'code')));
        // One wait between each two attempts.
        self::assertCount(Contract::MAX_ATTEMPTS - 1, Contract::BACKOFF_MS);
    }
}
