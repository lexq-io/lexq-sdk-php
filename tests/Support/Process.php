<?php

declare(strict_types=1);

namespace LexQ\Tests\Support;

/** A PHP process that runs a static method of the tests. What the method reports arrives here. */
final class Process
{
    private const int LONGEST_WAIT_SECONDS = 60;

    /** @var resource|null */
    private $process;

    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    /**
     * @param string $method the static method to run, such as "LexQ\Tests\ForkTest::fork"
     * @param list<mixed> $arguments what JSON can carry
     * @param array<string, string|int> $settings ini settings of the process
     * @param array<string, string> $environment environment variables, beside those of this process
     * @param bool $quiet whether what the process writes to its standard error is left out
     */
    public function __construct(string $method, array $arguments = [], array $settings = [], array $environment = [], bool $quiet = false)
    {
        $command = [PHP_BINARY];
        // A warning of the process then comes where next() reads, and fails the test.
        foreach ($settings + ['display_errors' => 1, 'error_reporting' => E_ALL] as $name => $value) {
            array_push($command, '-d', "$name=$value");
        }
        array_push($command, __DIR__ . '/run.php', $method, json_encode($arguments, JSON_THROW_ON_ERROR));
        $process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], $quiet ? ['file', '/dev/null', 'w'] : STDERR], $pipes, env_vars: $environment + getenv());
        assert(is_resource($process) && is_resource($pipes[0]) && is_resource($pipes[1]));
        [$this->process, $this->input, $this->output] = [$process, $pipes[0], $pipes[1]];
    }

    public function __destruct()
    {
        $this->stop();
    }

    /** Reports a value to the process that started this one. */
    public static function report(mixed $value): void
    {
        fwrite(STDOUT, json_encode($value, JSON_THROW_ON_ERROR) . "\n");
    }

    /** Writes a line to the standard input of the process. */
    public function ask(): void
    {
        fwrite($this->input, "\n");
    }

    /** Returns the value that the process reports next. */
    public function next(): mixed
    {
        $read = [$this->output];
        $none = null;
        if (stream_select($read, $none, $none, self::LONGEST_WAIT_SECONDS) !== 1) {
            throw new \RuntimeException('the process reported nothing in time');
        }
        $line = (string) fgets($this->output);
        $value = json_decode($line, true);
        if ($value === null && $line !== "null\n") {
            stream_set_blocking($this->output, false);
            throw new \RuntimeException("the process wrote \"$line" . stream_get_contents($this->output) . '"');
        }
        return $value;
    }

    /** Ends the process at once, with those that it started. */
    public function stop(): void
    {
        if ($this->process !== null) {
            if (!function_exists('posix_kill') || !posix_kill(-proc_get_status($this->process)['pid'], 9)) {
                proc_terminate($this->process, 9);
            }
            proc_close($this->process);
            $this->process = null;
        }
    }
}
