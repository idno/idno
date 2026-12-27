<?php

declare(strict_types=1);

namespace Tests\Fixtures;

/**
 * Test-environment only: a session save handler that keeps each session in a file of its own directory and records every call made
 * to it in `calls.log` there (`<call>:<session id>` a line), for the tests of what a handler a plugin installs sees and does.
 */
final class RecordingSessionHandler implements \SessionHandlerInterface
{
    /** Makes the directory the sessions and the call log are kept in, if it does not exist. */
    public function __construct(private readonly string $directory)
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new \RuntimeException('The handler directory could not be made.');
        }
    }

    /** Records the call. */
    public function open(string $path, string $name): bool
    {
        $this->record('open', $name);

        return true;
    }

    /** Records the call. */
    public function close(): bool
    {
        $this->record('close', '');

        return true;
    }

    /** Records the call and returns the stored session data, or an empty string when there is none. */
    public function read(string $id): string|false
    {
        $this->record('read', $id);
        $file = $this->file($id);

        return is_file($file) ? (string) file_get_contents($file) : '';
    }

    /** Records the call and stores the session data in its file. */
    public function write(string $id, string $data): bool
    {
        $this->record('write', $id);

        return file_put_contents($this->file($id), $data) !== false;
    }

    /** Records the call and removes the session's file. */
    public function destroy(string $id): bool
    {
        $this->record('destroy', $id);
        if (is_file($this->file($id))) {
            unlink($this->file($id));
        }

        return true;
    }

    /** Collects nothing: no session is ever old enough to be removed. */
    public function gc(int $max_lifetime): int|false
    {
        return 0;
    }

    /** @return list<string> the calls made so far */
    public function calls(): array
    {
        $log = $this->directory . '/calls.log';

        return is_file($log) ? array_values(array_filter(explode("\n", (string) file_get_contents($log)))) : [];
    }

    /** The file the session with this id is kept in. */
    private function file(string $id): string
    {
        return $this->directory . '/sess_' . preg_replace('/[^A-Za-z0-9,-]/', '', $id);
    }

    /** Appends one line, `<call>:<subject>`, to the call log. */
    private function record(string $call, string $subject): void
    {
        file_put_contents($this->directory . '/calls.log', $call . ':' . $subject . "\n", FILE_APPEND | LOCK_EX);
    }
}
