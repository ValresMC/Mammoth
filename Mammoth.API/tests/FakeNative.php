<?php

declare(strict_types=1);

namespace mammoth\tests;

final class FakeNative {

    /** @var list<array{int, string}> level and message of every log line */
    public static array $logs = [];
    /** @var list<string> messages queued for the local chat */
    public static array $messages = [];

    /** @var array<int, bool> what the loader was last told to raise, by event id */
    public static array $listening = [];

    public static bool $inWorld = false;
    public static ?int $session = null;
    public static int $dimension = 0;
    /** @var array<string, string> */
    public static array $blocks = [];
    public static ?\Closure $dispatch = null;
    /** @var array<string, bool> */
    public static array $chunks = [];

    private function __construct() {
    }

    public static function loggedContaining(string $text): bool {
        foreach (self::$logs as [, $message]) {
            if (str_contains($message, $text)) {
                return true;
            }
        }
        return false;
    }
}
