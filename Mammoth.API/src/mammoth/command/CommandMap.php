<?php

declare(strict_types=1);

namespace mammoth\command;

use mammoth\Game;
use mammoth\plugin\Plugin;

/**
 * client side commands: typed in the chat with /- in front
 */
final class CommandMap {

    public const PREFIX = '/-';

    /** @var array<string, Command> by lowercase name and alias */
    private array $commands = [];

    public function __construct(private readonly Game $game) {
        $this->register(new Command('help', null, $this->help(...), 'Lists the commands'));
        $this->register(new Command('reload', null, $this->reload(...), 'Loads every plugin again from its files'));
    }

    public function register(Command $command): void {
        foreach ([$command->getName(), ...$command->getAliases()] as $label) {
            $label = strtolower($label);
            if (isset($this->commands[$label])) {
                $this->game->getLogger()->warning(sprintf('%s%s is taken, %s can\'t have it', self::PREFIX, $label,
                    $command->getOwner()?->getName() ?? 'Mammoth'));
                continue;
            }
            $this->commands[$label] = $command;
        }
    }

    public function unregisterPlugin(Plugin $plugin): void {
        $this->commands = array_filter($this->commands, static fn(Command $command): bool => $command->getOwner() !== $plugin);
    }

    public function getCommand(string $label): ?Command {
        return $this->commands[strtolower($label)] ?? null;
    }

    /**
     * @return list<Command> each command once
     */
    public function getCommands(): array {
        $unique = [];
        foreach ($this->commands as $command) {
            $unique[spl_object_id($command)] = $command;
        }
        return array_values($unique);
    }

    /**
     * consumes local commands and leaves other lines to the game
     */
    public function dispatch(string $line): bool {
        if (!str_starts_with($line, self::PREFIX)) {
            return false;
        }
        $arguments = preg_split('/\s+/', trim(substr($line, strlen(self::PREFIX)))) ?: [];
        $label = array_shift($arguments) ?? '';
        if ($label === '') {
            $label = 'help';
        }
        $command = $this->getCommand($label);
        if ($command === null) {
            $this->game->getLocalPlayer()?->sendMessage('§cUnknown local command. Type /-help for the list.');
            return true;
        }
        try {
            $usage = $command->executeWithUsage($label, $arguments);
            if ($usage !== null) {
                $this->game->getLocalPlayer()?->sendMessage('§cUsage: ' . $usage);
            }
        } catch (\Throwable $error) {
            ($command->getOwner()?->getLogger() ?? $this->game->getLogger())->logException($error);
            $this->game->getLocalPlayer()?->sendMessage('§cThe command failed, see logs/mammoth.log');
        }
        return true;
    }

    /**
     * @param list<string> $arguments
     */
    private function reload(Command $command, string $label, array $arguments): bool {
        $this->game->getLocalPlayer()?->sendMessage($this->game->reload() ? 'Reloading Mammoth' : "Couldn't reload, see the log");
        return true;
    }

    private function help(Command $command, string $label, array $arguments): bool {
        $player = $this->game->getLocalPlayer();
        foreach ($this->getCommands() as $each) {
            $player?->sendMessage(sprintf('§e%s%s§r %s', self::PREFIX, $each->getName(), $each->getDescription()));
        }
        return true;
    }
}
