<?php

declare(strict_types=1);

namespace mammoth\tests\command;

use mammoth\command\Command;
use mammoth\command\CommandPackets;
use PHPUnit\Framework\TestCase;

final class CommandPacketsTest extends TestCase {

    public function testKeepsServerCommandsAndAppendsLocalLabels(): void {
        $prefix = "\xcc\x08\x01\x05alpha\x01\x03sub\x01\x01s\x01\x01E\x01\x00\x00\x00\x00\x01\x01C\x01\x00\x00";
        $server = "\x03say\x04Talk\x00\x00\x03any\xff\xff\xff\xff\x00\x01\x00\x01\x04text\x46\x00\x10\x00\x00\x00";
        $tail = "\x01\x04soft\x01\x05value\x01\x00\x00\x00\x00\x00\x00\x00\x00\x01\x00";
        $local = new Command('greet', null, static fn(): bool => true, 'Say hello', aliases: ['hi']);

        $merged = CommandPackets::advertise($prefix . "\x01" . $server . $tail, [$local]);

        self::assertNotNull($merged);
        self::assertStringStartsWith($prefix . "\x04" . $server, $merged);
        self::assertStringContainsString("\x06-greet\x09Say hello", $merged);
        self::assertStringContainsString("\x03-hi\x09Say hello", $merged);
        self::assertStringEndsWith($tail, $merged);
        self::assertNull(CommandPackets::advertise($merged, [$local]));
    }

    public function testUnrecognizedLayoutLeavesThePacketAlone(): void {
        self::assertNull(CommandPackets::advertise("\x4c\x00\x00\x00\x00\x00\x00\x00", []));
        self::assertNull(CommandPackets::advertise("\x4c\x00\x00\x00\x00\x00\x00\x00\x00\x7f", []));
    }
}
