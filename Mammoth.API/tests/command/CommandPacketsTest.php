<?php

declare(strict_types=1);

namespace mammoth\tests\command;

use mammoth\command\Command;
use mammoth\command\CommandPackets;
use mammoth\command\SubCommand;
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

    public function testUsesOneSubCommandEnumForTheRootAndItsAlias(): void {
        $serverEnum = "\x01E\x01\x00\x00\x00\x00";
        $server = "\x03say\x04Talk\x00\x00\x03any\xff\xff\xff\xff\x00\x01\x00\x01\x04text\x46\x00\x10\x00\x00\x00";
        $tail = "\x01\x04soft\x01\x05value\x01\x00\x00\x00\x00\x00\x00\x00\x00\x01\x00";
        $packet = "\xcc\x08\x01\x06uptime\x00\x00\x01" . $serverEnum . "\x00\x01" . $server . $tail;

        $command = new Command('bedrockp', null, aliases: ['bp']);
        $command->addSubCommand(new class('playerinfo', aliases: ['pinfo']) extends SubCommand {
        });
        $command->addSubCommand(new class('uptime') extends SubCommand {
        });

        $merged = CommandPackets::advertise($packet, [$command]);

        self::assertNotNull($merged);
        $enum = "\x14mammoth_subcommand_1\x03\x01\x00\x00\x00\x02\x00\x00\x00\x00\x00\x00\x00";
        $prefix = "\xcc\x08\x03\x06uptime\x0aplayerinfo\x05pinfo\x00\x00\x02"
            . $serverEnum . $enum . "\x00\x04" . $server;
        self::assertStringStartsWith($prefix, $merged);
        $overloads = "\x02\x00\x02\x0asubcommand\x01\x00\x30\x00\x00\x00"
            . "\x09arguments\x46\x00\x10\x00\x01\x00\x00\x00";
        $metadata = "\x00\x00\x00\x03any\xff\xff\xff\xff\x00";
        self::assertStringContainsString("\x09-bedrockp" . $metadata . $overloads, $merged);
        self::assertStringContainsString("\x03-bp" . $metadata . $overloads, $merged);
        self::assertStringEndsWith($tail, $merged);
        self::assertNull(CommandPackets::advertise($merged, [$command]));
    }

    public function testNestedSubCommandsAreTheFollowingParameters(): void {
        $command = new Command('tools', null);
        $group = new class('messages', aliases: ['msg']) extends SubCommand {
        };
        $group->addSubCommand(new class('echo') extends SubCommand {
        });
        $command->addSubCommand($group);

        $merged = CommandPackets::advertise("\x4c\x00\x00\x00\x00\x00\x00\x00\x00", [$command]);

        self::assertNotNull($merged);
        self::assertStringStartsWith("\x4c\x03\x08messages\x03msg\x04echo\x00\x00\x02", $merged);
        $parentParameter = "\x0asubcommand\x00\x00\x30\x00\x00\x00";
        $childParameter = "\x0asubcommand\x01\x00\x30\x00\x00\x00";
        $overloads = "\x03\x00\x03" . $parentParameter . $childParameter
            . "\x09arguments\x46\x00\x10\x00\x01\x00\x00\x01" . $parentParameter . "\x00\x00";
        self::assertStringContainsString("\x06-tools\x00\x00\x00\x03any\xff\xff\xff\xff\x00" . $overloads, $merged);
    }
}
