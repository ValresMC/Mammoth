<?php

declare(strict_types=1);

namespace mammoth\command;

/** @internal */
abstract class CommandNode {

    private ?self $parent = null;

    /** @var array<string, SubCommand> by lowercase name and alias */
    private array $subCommands = [];

    /** @param list<string> $aliases */
    protected function __construct(
        private readonly string $name,
        private readonly string $description,
        private readonly array $aliases,
    ) {
    }

    public function getName(): string {
        return $this->name;
    }

    public function getDescription(): string {
        return $this->description;
    }

    /** @return list<string> */
    public function getAliases(): array {
        return $this->aliases;
    }

    final public function addSubCommand(SubCommand $subCommand): static {
        if ($subCommand->parent !== null) {
            throw new \InvalidArgumentException('Sub-command already has a parent');
        }
        for ($parent = $this; $parent !== null; $parent = $parent->parent) {
            if ($parent === $subCommand) {
                throw new \InvalidArgumentException('A sub-command cannot contain itself');
            }
        }

        $entries = [];
        foreach ([$subCommand->getName(), ...$subCommand->getAliases()] as $label) {
            $label = strtolower($label);
            if (preg_match('/\A[a-z0-9_][a-z0-9_-]*\z/', $label) !== 1) {
                throw new \InvalidArgumentException("Invalid sub-command label '$label'");
            }
            if (isset($entries[$label]) || isset($this->subCommands[$label])) {
                throw new \InvalidArgumentException("Duplicate sub-command label '$label'");
            }
            $entries[$label] = $subCommand;
        }

        $this->subCommands += $entries;
        $subCommand->parent = $this;
        return $this;
    }

    final public function getSubCommand(string $label): ?SubCommand {
        return $this->subCommands[strtolower($label)] ?? null;
    }

    /** @return list<SubCommand> */
    final public function getSubCommands(): array {
        $commands = [];
        foreach ($this->subCommands as $subCommand) {
            $commands[spl_object_id($subCommand)] = $subCommand;
        }
        return array_values($commands);
    }

    final protected function subCommandUsage(): string {
        $subCommands = $this->getSubCommands();
        if ($subCommands === []) {
            return '';
        }
        $names = array_map(static fn(SubCommand $command): string => $command->getName(), $subCommands);
        return ' <' . implode('|', $names) . '>';
    }

    protected function run(CommandContext $context): bool {
        return false;
    }
}
