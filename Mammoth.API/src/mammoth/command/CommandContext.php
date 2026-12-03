<?php

declare(strict_types=1);

namespace mammoth\command;

use mammoth\player\LocalPlayer;

final readonly class CommandContext {

    /**
     * @param non-empty-list<string> $path the labels typed up to the selected command
     * @param list<string> $arguments the remaining arguments
     */
    public function __construct(
        public Command $command,
        public array $path,
        public array $arguments,
        public ?SubCommand $subCommand,
    ) {
    }

    public function getLabel(): string {
        return $this->path[0];
    }

    public function getPlayer(): ?LocalPlayer {
        return $this->command->getOwner()?->getGame()->getLocalPlayer();
    }
}
