<?php

declare(strict_types=1);

// what the loader registers in the game, faked so the API runs under phpunit; FakeNative records the calls

namespace mammoth\native;

use mammoth\tests\FakeNative;

function log(int $level, string $message): void {
    FakeNative::$logs[] = [$level, $message];
}

function send_message(string $message): void {
    FakeNative::$messages[] = $message;
}

function listen(int $event, bool $listening): void {
    FakeNative::$listening[$event] = $listening;
}

function available(int $event): bool {
    return true;
}

function in_world(): bool {
    return FakeNative::$inWorld;
}

function playing(): bool {
    return false;
}

function session(): int {
    return FakeNative::$session ?? (FakeNative::$inWorld ? \mammoth\Session::SINGLEPLAYER : \mammoth\Session::NONE);
}

function game_version(): string {
    return '1.26.65.1';
}

function player(int $op, array $arguments): array {
    return match ($op) {
        1 => [0.0, 64.0, 0.0],
        63 => array_map(static fn(array $position): bool => FakeNative::$chunks[implode(',', $position)] ?? false,
            array_chunk(array_slice($arguments, 1), 2)),
        42 => [FakeNative::$blocks[implode(',', $arguments)] ?? ''],
        44 => [FakeNative::$dimension],
        default => [],
    };
}

function set_dispatcher(callable $dispatcher): void {
    FakeNative::$dispatch = \Closure::fromCallable($dispatcher);
}

function set_hook_dispatcher(callable $dispatcher): void {
}

function hook_remove(int $id): void {
}
