<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Bynder\Api;

/**
 * The longest single wait before a retry (UAMS-Web/aether-bynder#24).
 *
 * A web request waits at most 30 seconds at a time, so a Control Panel
 * request is not held open past a web server's timeout. A console or queued
 * run, such as a scheduled sync, waits as long as Bynder asks. The 30 seconds
 * are a chosen bound, not a measured Bynder limit.
 */
final readonly class WaitLimit
{
    /**
     * The longest single wait in a web request, in seconds.
     */
    public const int WEB_REQUEST_SECONDS = 30;

    /**
     * @param  ?int  $seconds  The longest single wait, or null for no limit.
     */
    private function __construct(public ?int $seconds) {}

    /**
     * The limit for the process the add-on runs in.
     *
     * @param  bool  $runningInConsole  Whether the process is a console command or a queue worker.
     * @return self No limit in the console, else the web request's.
     */
    public static function forProcess(bool $runningInConsole): self
    {
        return $runningInConsole ? self::none() : self::webRequest();
    }

    /**
     * The limit of a web request.
     *
     * @return self A limit of 30 seconds.
     */
    public static function webRequest(): self
    {
        return new self(self::WEB_REQUEST_SECONDS);
    }

    /**
     * No limit: wait as long as Bynder asks.
     *
     * @return self No limit.
     */
    public static function none(): self
    {
        return new self(null);
    }

    /**
     * Whether a wait is longer than the limit allows.
     *
     * @param  int  $milliseconds  The wait.
     * @return bool True when there is a limit and the wait is longer.
     */
    public function exceededBy(int $milliseconds): bool
    {
        return $this->seconds !== null && $milliseconds > $this->seconds * 1000;
    }

    /**
     * A wait cut down to the limit.
     *
     * @param  int  $milliseconds  The wait.
     * @return int The wait, or the limit when the wait is longer.
     */
    public function cap(int $milliseconds): int
    {
        return $this->seconds === null ? $milliseconds : min($milliseconds, $this->seconds * 1000);
    }
}
