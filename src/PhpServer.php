<?php

declare(strict_types=1);

namespace Koriym\PhpServer;

use RuntimeException;

use function array_map;
use function array_slice;
use function dirname;
use function exec;
use function explode;
use function fclose;
use function file_get_contents;
use function filesize;
use function fopen;
use function fsockopen;
use function function_exists;
use function implode;
use function in_array;
use function is_dir;
use function is_file;
use function is_resource;
use function is_writable;
use function max;
use function microtime;
use function proc_close;
use function proc_get_status;
use function proc_open;
use function proc_terminate;
use function register_shutdown_function;
use function sprintf;
use function strrpos;
use function substr;
use function sys_get_temp_dir;
use function tempnam;
use function trim;
use function unlink;
use function usleep;

use const PHP_BINARY;
use const PHP_EOL;
use const PHP_OS_FAMILY;

final class PhpServer
{
    private const START_TIMEOUT_SECONDS = 5.0;
    private const LOG_TAIL_LINES = 20;
    private const LOG_TAIL_BYTES = 64 * 1024;
    private const STOP_TIMEOUT_SECONDS = 5.0;
    private const SIGKILL = 9;

    /** errno of a refused connection: Linux, then macOS and the BSDs */
    private const ECONNREFUSED = [111, 61];

    /** @var list<string> */
    private array $command;

    /** @var resource|null */
    private $process = null;
    private int|null $exitCode = null;
    private string $logFile;
    private bool $ownsLogFile;

    /**
     * Server output goes to $logFile rather than to a pipe. A pipe that nobody reads fills up
     * after about 64 KB, after which the server blocks on its next write and stops answering.
     *
     * @param array<string, string> $ini INI settings for the server, each passed as `-d name=value`.
     *                                   PHP reads the value as INI syntax: quote one that contains `;`, `(`,
     *                                   `=` or a quote, or it is cut short.
     */
    public function __construct(
        private string $host,
        string $docroot,
        string|null $phpBinary = null,
        string|null $logFile = null,
        array $ini = [],
    ) {
        $this->ownsLogFile = $logFile === null;
        $this->logFile = $logFile ?? $this->tempLogFile();
        $this->assertLogFileIsWritable();
        // An argument list bypasses the shell, so nothing needs shell quoting and stop() signals PHP itself.
        $this->command = [$phpBinary ?? PHP_BINARY];
        foreach ($ini as $name => $value) {
            $this->command = [...$this->command, '-d', $name . '=' . $value];
        }

        $this->command = [...$this->command, '-S', $host];
        $this->command = is_dir($docroot) ? [...$this->command, '-t', $docroot] : [...$this->command, $docroot];
        register_shutdown_function(function (): void {
            // @codeCoverageIgnoreStart
            if ($this->process !== null) {
                $this->terminate($this->process);
            }

            // @codeCoverageIgnoreEnd
        });
    }

    public function __destruct()
    {
        // @codeCoverageIgnoreStart
        // The destructor runs after coverage collection has stopped, once the shutdown
        // function has stopped the server.
        if ($this->ownsLogFile && is_file($this->logFile)) {
            @unlink($this->logFile);
        }
        // @codeCoverageIgnoreEnd
    }

    public function start(): void
    {
        $previous = $this->process;
        if ($previous !== null) {
            if ($this->isRunning($previous)) {
                throw new RuntimeException(sprintf('Server on %s is already running', $this->host));
            }

            // The previous server died without being stopped; release its handle.
            $this->terminate($previous);
        }

        if ($this->isListening()) {
            throw new RuntimeException(sprintf('%s is already in use', $this->host));
        }

        $log = fopen($this->logFile, 'a');
        if ($log === false) {
            throw new RuntimeException(sprintf('Could not open the log file: %s', $this->logFile)); // @codeCoverageIgnore
        }

        $process = proc_open($this->command, [0 => ['pipe', 'r'], 1 => $log, 2 => $log], $pipes);
        fclose($log);
        if ($process === false) {
            throw new RuntimeException(sprintf('Could not start the server on %s', $this->host)); // @codeCoverageIgnore
        }

        fclose($pipes[0]);
        $this->process = $process;
        $this->exitCode = null;
        $this->waitUntilListening($process);
    }

    /**
     * Stopping twice is harmless, and a server that was never started is left alone.
     *
     * @throws RuntimeException When the server died on its own before being stopped.
     */
    public function stop(): void
    {
        $process = $this->process;
        if ($process === null) {
            return;
        }

        if (! $this->isRunning($process)) {
            $this->terminate($process);

            throw new RuntimeException(sprintf(
                'Server exited with code %s: %s',
                (string) $this->exitCode,
                $this->logTail(),
            ));
        }

        $this->terminate($process);
    }

    public function getLogFile(): string
    {
        return $this->logFile;
    }

    /** @param resource $process */
    private function waitUntilListening($process): void
    {
        $deadline = microtime(true) + self::START_TIMEOUT_SECONDS;
        while (microtime(true) < $deadline) {
            if (! $this->isRunning($process)) {
                // The failure is reported here, so a later stop() from cleanup has nothing to add.
                $this->terminate($process);

                throw new RuntimeException(sprintf('Server exited during start-up: %s', $this->logTail()));
            }

            if ($this->isListening()) {
                return;
            }

            usleep(20_000);
        }

        // @codeCoverageIgnoreStart
        $this->terminate($process);

        throw new RuntimeException(sprintf('Server did not start listening on %s: %s', $this->host, $this->logTail()));
        // @codeCoverageIgnoreEnd
    }

    /**
     * Before PHP 8.3 proc_get_status() reports the exit code only on the first call after the exit,
     * so it is kept.
     * A signal is reported as 128 + its number, as shells do, instead of -1.
     *
     * @param resource $process
     *
     * @phpstan-impure
     */
    private function isRunning($process): bool
    {
        $status = proc_get_status($process);
        if (! $status['running'] && $this->exitCode === null) {
            $this->exitCode = $status['signaled'] ? 128 + $status['termsig'] : $status['exitcode'];
        }

        return $status['running'];
    }

    /**
     * SIGTERM first, SIGKILL if the server does not exit in time. Windows terminates at once.
     * The worker processes that PHP_CLI_SERVER_WORKERS makes the server fork are terminated with it.
     *
     * @param resource $process
     */
    private function terminate($process): void
    {
        if ($this->isRunning($process)) {
            $pid = proc_get_status($process)['pid'];
            $workers = $this->workerPids($pid);
            proc_terminate($process);
            $this->shell('kill -CONT ' . $pid);
            $deadline = microtime(true) + self::STOP_TIMEOUT_SECONDS;
            while ($this->isRunning($process)) {
                if (microtime(true) >= $deadline) {
                    // @codeCoverageIgnoreStart
                    proc_terminate($process, self::SIGKILL);
                    break;
                    // @codeCoverageIgnoreEnd
                }

                usleep(20_000);
            }

            $this->killWorkers($workers);
        }

        proc_close($process);
        $this->process = null;
    }

    /**
     * The server forks its workers after it starts listening, so it is suspended (SIGSTOP) before they are
     * listed, or a worker forked after the listing would outlive stop(). kill returns before the signal
     * takes effect, so the listing waits for ps to report the server stopped. terminate() resumes it.
     *
     * @return list<int>
     */
    private function workerPids(int $pid): array
    {
        $this->shell('kill -STOP ' . $pid);
        $deadline = microtime(true) + self::STOP_TIMEOUT_SECONDS;
        while (! $this->isStopped($pid) && microtime(true) < $deadline) {
            usleep(5_000); // @codeCoverageIgnore
        }

        return array_map('intval', $this->shell('pgrep -P ' . $pid));
    }

    /** ps prints nothing for a process that is gone, or where ps cannot run. */
    private function isStopped(int $pid): bool
    {
        $state = trim($this->shell('ps -o stat= -p ' . $pid)[0] ?? '');

        return $state === '' || $state[0] === 'T' || $state[0] === 'Z';
    }

    /**
     * SIGTERM first, SIGKILL if the port is still open when the timeout passes.
     *
     * @param list<int> $pids
     */
    private function killWorkers(array $pids): void
    {
        if ($pids === []) {
            return;
        }

        $list = implode(' ', $pids);
        $this->shell('kill ' . $list);
        if (! $this->waitUntilClosed()) {
            // @codeCoverageIgnoreStart
            $this->shell('kill -KILL ' . $list);
            $this->waitUntilClosed();
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * The port, not the worker processes, is watched: a worker reparented to a PID 1 that never reaps it
     * stays a zombie, but no longer holds the port that the next start() needs.
     * A connect that times out, as one does while the backlog is full, does not count as closed.
     */
    private function waitUntilClosed(): bool
    {
        $deadline = microtime(true) + self::STOP_TIMEOUT_SECONDS;
        while (! $this->isClosed()) {
            if (microtime(true) >= $deadline) {
                return false; // @codeCoverageIgnore
            }

            usleep(20_000);
        }

        return true;
    }

    /**
     * Without exec (and on Windows, which has no workers) nothing runs and no line is returned.
     *
     * @return list<string>
     */
    private function shell(string $command): array
    {
        if (PHP_OS_FAMILY === 'Windows' || ! function_exists('exec')) {
            return []; // @codeCoverageIgnore
        }

        exec('(' . $command . ') 2>/dev/null', $lines);

        return $lines;
    }

    private function isListening(): bool
    {
        return $this->connectError() === null;
    }

    private function isClosed(): bool
    {
        return in_array($this->connectError(), self::ECONNREFUSED, true);
    }

    /** null when the connection is made, else the errno of the failed attempt */
    private function connectError(): int|null
    {
        $colon = strrpos($this->host, ':');
        $address = $colon === false ? $this->host : substr($this->host, 0, $colon);
        $port = $colon === false ? 80 : (int) substr($this->host, $colon + 1);
        // A wildcard bind address is not a connectable target on every platform, so probe loopback.
        $address = match ($address) {
            '0.0.0.0' => '127.0.0.1',
            '[::]' => '[::1]',
            default => $address,
        };

        $socket = @fsockopen($address, $port, $errno, $errstr, 0.1);
        if (! is_resource($socket)) {
            return $errno;
        }

        fclose($socket);

        return null;
    }

    /** Appending to an existing file needs write access to the file only, not to its directory. */
    private function assertLogFileIsWritable(): void
    {
        $writable = is_file($this->logFile)
            ? is_writable($this->logFile)
            : ! is_dir($this->logFile) && is_dir(dirname($this->logFile)) && is_writable(dirname($this->logFile));
        if (! $writable) {
            throw new RuntimeException(sprintf('Log file is not writable: %s', $this->logFile));
        }
    }

    private function tempLogFile(): string
    {
        $file = tempnam(sys_get_temp_dir(), 'php-server-');
        if ($file === false) {
            throw new RuntimeException('Could not create a log file for the server'); // @codeCoverageIgnore
        }

        return $file;
    }

    private function logTail(): string
    {
        if (! is_file($this->logFile)) {
            return '';
        }

        $size = filesize($this->logFile);
        if ($size === false || $size === 0) {
            return ''; // @codeCoverageIgnore
        }

        $log = file_get_contents($this->logFile, false, null, max(0, $size - self::LOG_TAIL_BYTES));
        if ($log === false) {
            return ''; // @codeCoverageIgnore
        }

        $lines = explode(PHP_EOL, trim($log));

        return implode(PHP_EOL, array_slice($lines, -self::LOG_TAIL_LINES));
    }
}
