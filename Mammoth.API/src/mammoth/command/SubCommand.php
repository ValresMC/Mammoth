<?php

declare(strict_types=1);

namespace mammoth\command;

abstract class SubCommand extends CommandNode {

    /** @param list<string> $aliases */
    public function __construct(
        string $name,
        string $description = '',
        private readonly string $usage = '',
        array $aliases = [],
    ) {
        parent::__construct($name, $description, $aliases);
    }

    public function getUsage(string $path): string {
        return $path . ($this->usage === '' ? $this->subCommandUsage() : ' ' . $this->usage);
    }
}
