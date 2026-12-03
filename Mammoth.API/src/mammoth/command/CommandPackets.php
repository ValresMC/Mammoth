<?php

declare(strict_types=1);

namespace mammoth\command;

use mammoth\utils\Binary;

/** @internal */
final class CommandPackets {

    private const AVAILABLE_COMMANDS = 0x4C;
    private const COMMAND_REQUEST = 0x4D;
    private const RAW_TEXT = 0x100000 | 70;

    private int $offset = 0;

    private function __construct(private readonly string $buffer) {
    }

    public static function localRequest(string $buffer): ?string {
        $packet = new self($buffer);
        try {
            if (($packet->varInt() & 0x3FF) !== self::COMMAND_REQUEST) {
                return null;
            }
            $command = $packet->string();
            return str_starts_with($command, CommandMap::PREFIX) ? $command : null;
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /** @param list<Command> $commands */
    public static function advertise(string $buffer, array $commands): ?string {
        try {
            return (new self($buffer))->merge($commands);
        } catch (\UnexpectedValueException) {
            return null;
        }
    }

    /** @param list<Command> $commands */
    private function merge(array $commands): ?string {
        if (($this->varInt() & 0x3FF) !== self::AVAILABLE_COMMANDS) {
            return null;
        }

        $this->skipStrings();
        $this->skipStrings();
        $this->skipStrings();
        for ($count = $this->count(); $count > 0; --$count) {
            $this->skipString();
            $this->skip(4 * $this->count());
        }
        for ($count = $this->count(); $count > 0; --$count) {
            $this->skipString();
            for ($pairs = $this->count(); $pairs > 0; --$pairs) {
                $this->varInt();
                $this->varInt();
            }
        }

        $countOffset = $this->offset;
        $commandCount = $this->count();
        $commandsOffset = $this->offset;
        $names = [];
        for ($index = 0; $index < $commandCount; ++$index) {
            $names[strtolower($this->string())] = true;
            $this->skipCommand();
        }
        $tailOffset = $this->offset;
        $this->validateTail();

        $prefix = substr(CommandMap::PREFIX, 1);
        $local = [$prefix => 'Lists the local commands'];
        foreach ($commands as $command) {
            foreach ([$command->getName(), ...$command->getAliases()] as $label) {
                if (preg_match('/\A[a-z0-9_][a-z0-9_-]*\z/i', $label) === 1) {
                    $local[$prefix . strtolower($label)] ??= $command->getDescription();
                }
            }
        }
        $local = array_diff_key($local, $names);
        if ($local === []) {
            return null;
        }

        $entries = '';
        foreach ($local as $name => $description) {
            $entries .= self::encodeCommand($name, $description);
        }
        // keep the server's command records and enum indices byte for byte
        return substr($this->buffer, 0, $countOffset) . Binary::writeUnsignedVarInt($commandCount + count($local))
            . substr($this->buffer, $commandsOffset, $tailOffset - $commandsOffset) . $entries
            . substr($this->buffer, $tailOffset);
    }

    private function skipCommand(): void {
        $this->skipString();
        $this->skip(2);
        $this->skipString();
        $this->skip(4);
        $this->skip(4 * $this->count());
        for ($overloads = $this->count(); $overloads > 0; --$overloads) {
            $this->skip(1);
            for ($parameters = $this->count(); $parameters > 0; --$parameters) {
                $this->skipString();
                $this->skip(6);
            }
        }
    }

    private function validateTail(): void {
        for ($count = $this->count(); $count > 0; --$count) {
            $this->skipString();
            $this->skipStrings();
        }
        for ($count = $this->count(); $count > 0; --$count) {
            $this->skip(8);
            $this->skip($this->count());
        }
        if ($this->offset !== strlen($this->buffer)) {
            throw new \UnexpectedValueException('unexpected available commands data');
        }
    }

    private static function encodeCommand(string $name, string $description): string {
        // plugin.yml doesn't declare argument types, so leave arguments to the local command
        $parameter = self::encodeString('arguments') . pack('V', self::RAW_TEXT) . "\x01\x00";
        $overload = "\x00\x01" . $parameter;
        return self::encodeString($name) . self::encodeString($description) . "\x00\x00"
            . self::encodeString('any') . "\xff\xff\xff\xff" . "\x00\x01" . $overload;
    }

    private static function encodeString(string $text): string {
        return Binary::writeUnsignedVarInt(strlen($text)) . $text;
    }

    private function varInt(): int {
        $value = Binary::readUnsignedVarInt($this->buffer, $this->offset);
        if ($value > 0xFFFFFFFF) {
            throw new \UnexpectedValueException('invalid command varint');
        }
        return $value;
    }

    private function count(): int {
        $count = $this->varInt();
        if ($count > strlen($this->buffer) - $this->offset) {
            throw new \UnexpectedValueException('invalid command list length');
        }
        return $count;
    }

    private function string(): string {
        $length = $this->varInt();
        $start = $this->offset;
        $this->skip($length);
        return substr($this->buffer, $start, $length);
    }

    private function skipString(): void {
        $this->skip($this->varInt());
    }

    private function skipStrings(): void {
        for ($count = $this->count(); $count > 0; --$count) {
            $this->skipString();
        }
    }

    private function skip(int $bytes): void {
        if ($bytes > strlen($this->buffer) - $this->offset) {
            throw new \UnexpectedValueException('truncated command packet');
        }
        $this->offset += $bytes;
    }
}
