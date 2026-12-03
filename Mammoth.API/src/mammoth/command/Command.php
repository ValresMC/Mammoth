<?php

declare(strict_types=1);

namespace mammoth\command;

use mammoth\plugin\Plugin;

class Command extends CommandNode {

    /**
     * @param ?Plugin $owner null for Mammoth's own commands
     * @param (\Closure(Command, string, list<string>): bool)|null $executor optional callback for legacy commands
     * @param list<string> $aliases
     */
    public function __construct(
        string $name,
        private readonly ?Plugin $owner,
        private readonly ?\Closure $executor = null,
        string $description = '',
        private readonly string $usage = '',
        array $aliases = [],
    ) {
        parent::__construct($name, $description, $aliases);
    }

    public function getOwner(): ?Plugin {
        return $this->owner;
    }

    public function getUsage(): string {
        return $this->usage !== '' ? $this->usage : CommandMap::PREFIX . $this->getName() . $this->subCommandUsage();
    }

    /** @param list<string> $arguments */
    final public function execute(string $label, array $arguments): bool {
        return $this->executeWithUsage($label, $arguments) === null;
    }

    /**
     * @internal
     * @param list<string> $arguments
     * @return ?string the usage to show when the handler returns false
     */
    final public function executeWithUsage(string $label, array $arguments): ?string {
        $target = $this;
        $path = [$label];
        foreach ($arguments as $argument) {
            if (!is_string($argument)) {
                break;
            }
            $subCommand = $target->getSubCommand($argument);
            if ($subCommand === null) {
                break;
            }
            $target = $subCommand;
            $path[] = $argument;
        }

        $remaining = $target === $this ? $arguments : array_slice($arguments, count($path) - 1);
        $context = new CommandContext($this, $path, $remaining, $target instanceof SubCommand ? $target : null);
        if ($target->run($context)) {
            return null;
        }
        return $target instanceof SubCommand
            ? $target->getUsage(CommandMap::PREFIX . implode(' ', $path))
            : $this->getUsage();
    }

    protected function run(CommandContext $context): bool {
        return $this->executor === null ? false : ($this->executor)($this, $context->getLabel(), $context->arguments);
    }
}
