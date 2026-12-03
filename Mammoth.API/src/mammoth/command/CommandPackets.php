<?php

declare(strict_types=1);

namespace mammoth\command;

use mammoth\utils\Binary;

/** @internal */
final class CommandPackets {

    private const AVAILABLE_COMMANDS = 0x4C;
    private const COMMAND_REQUEST = 0x4D;
    private const VALID_PARAMETER = 0x100000;
    private const ENUM_PARAMETER = self::VALID_PARAMETER | 0x200000;
    private const RAW_TEXT = self::VALID_PARAMETER | 70;

    private int $offset = 0;
    private int $nextEnumValueIndex = 0;
    private int $nextEnumIndex = 0;
    /** @var array<string, int> */
    private array $enumValueIndices = [];
    /** @var array<string, true> */
    private array $enumNames = [];
    private string $addedEnumValues = '';
    private string $addedEnums = '';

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

        $valueCountOffset = $this->offset;
        $this->nextEnumValueIndex = $this->count();
        $valuesOffset = $this->offset;
        for ($index = 0; $index < $this->nextEnumValueIndex; ++$index) {
            $this->enumValueIndices[$this->string()] ??= $index;
        }
        $valuesEnd = $this->offset;

        $this->skipStrings();
        $this->skipStrings();
        $enumCountOffset = $this->offset;
        $this->nextEnumIndex = $this->count();
        $enumsOffset = $this->offset;
        for ($count = $this->nextEnumIndex; $count > 0; --$count) {
            $this->enumNames[strtolower($this->string())] = true;
            $this->skip(4 * $this->count());
        }
        $enumsEnd = $this->offset;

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
        $local = [$prefix => null];
        foreach ($commands as $command) {
            foreach ([$command->getName(), ...$command->getAliases()] as $label) {
                if (preg_match('/\A[a-z0-9_][a-z0-9_-]*\z/i', $label) === 1) {
                    $local[$prefix . strtolower($label)] ??= $command;
                }
            }
        }
        $local = array_diff_key($local, $names);
        if ($local === []) {
            return null;
        }

        $entries = '';
        $overloadsByCommand = [];
        foreach ($local as $name => $command) {
            if ($command === null) {
                $entries .= self::encodeCommand($name, 'Lists the local commands', [self::encodeOverload([self::rawParameter()])]);
                continue;
            }
            $overloads = $overloadsByCommand[spl_object_id($command)] ??= $this->encodeOverloads($command);
            $entries .= self::encodeCommand($name, $command->getDescription(), $overloads);
        }
        // keep the server's command records and enum indices byte for byte
        return substr($this->buffer, 0, $valueCountOffset) . Binary::writeUnsignedVarInt($this->nextEnumValueIndex)
            . substr($this->buffer, $valuesOffset, $valuesEnd - $valuesOffset) . $this->addedEnumValues
            . substr($this->buffer, $valuesEnd, $enumCountOffset - $valuesEnd) . Binary::writeUnsignedVarInt($this->nextEnumIndex)
            . substr($this->buffer, $enumsOffset, $enumsEnd - $enumsOffset) . $this->addedEnums
            . substr($this->buffer, $enumsEnd, $countOffset - $enumsEnd) . Binary::writeUnsignedVarInt($commandCount + count($local))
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
            $this->enumNames[strtolower($this->string())] = true;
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

    /**
     * @param list<string> $path the encoded parameters of the parent path
     * @return list<string>
     */
    private function encodeOverloads(CommandNode $command, array $path = []): array {
        $children = $command->getSubCommands();
        if ($children === []) {
            return [self::encodeOverload([...$path, self::rawParameter()])];
        }

        $overloads = [];
        $leafLabels = [];
        foreach ($children as $child) {
            $labels = [$child->getName(), ...$child->getAliases()];
            if ($child->getSubCommands() === []) {
                array_push($leafLabels, ...$labels);
                continue;
            }
            $childPath = [...$path, $this->enumParameter($labels)];
            array_push($overloads, ...$this->encodeOverloads($child, $childPath));
        }
        if ($leafLabels !== []) {
            $overloads[] = self::encodeOverload([...$path, $this->enumParameter($leafLabels), self::rawParameter()]);
        }
        // the parent can also run on its own
        $overloads[] = self::encodeOverload($path);
        return $overloads;
    }

    /** @param non-empty-list<string> $labels */
    private function enumParameter(array $labels): string {
        $enumIndex = $this->nextEnumIndex++;
        if ($enumIndex >= self::VALID_PARAMETER) {
            throw new \UnexpectedValueException('invalid command enum index');
        }
        $name = 'mammoth_subcommand_' . $enumIndex;
        while (isset($this->enumNames[$name])) {
            $name .= '_';
        }

        $indices = '';
        foreach ($labels as $label) {
            $label = strtolower($label);
            if (!isset($this->enumValueIndices[$label])) {
                $this->enumValueIndices[$label] = $this->nextEnumValueIndex++;
                $this->addedEnumValues .= self::encodeString($label);
            }
            $indices .= pack('V', $this->enumValueIndices[$label]);
        }
        $this->addedEnums .= self::encodeString($name) . Binary::writeUnsignedVarInt(count($labels)) . $indices;
        return self::encodeString('subcommand') . pack('V', self::ENUM_PARAMETER | $enumIndex) . "\x00\x00";
    }

    private static function rawParameter(): string {
        return self::encodeString('arguments') . pack('V', self::RAW_TEXT) . "\x01\x00";
    }

    /** @param list<string> $parameters */
    private static function encodeOverload(array $parameters): string {
        return "\x00" . Binary::writeUnsignedVarInt(count($parameters)) . implode('', $parameters);
    }

    /** @param list<string> $overloads */
    private static function encodeCommand(string $name, string $description, array $overloads): string {
        return self::encodeString($name) . self::encodeString($description) . "\x00\x00"
            . self::encodeString('any') . "\xff\xff\xff\xff" . "\x00"
            . Binary::writeUnsignedVarInt(count($overloads)) . implode('', $overloads);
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
