<?php

declare(strict_types=1);

namespace mammoth\tests\command;

use mammoth\command\Command;
use mammoth\command\CommandContext;
use mammoth\command\CommandMap;
use mammoth\command\SubCommand;
use mammoth\Game;
use mammoth\native\NativeEvent;
use mammoth\tests\FakeNative;
use mammoth\tests\TestPlugin;
use PHPUnit\Framework\TestCase;

final class CommandMapTest extends TestCase {

    private CommandMap $map;
    private TestPlugin $plugin;
    /** @var list<array{string, list<string>}> label and arguments of every run */
    private array $runs = [];

    protected function setUp(): void {
        $this->map = Game::getInstance()->getCommandMap();
        $this->plugin = TestPlugin::create('Commands' . bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void {
        Game::getInstance()->getPluginManager()->unloadPlugin($this->plugin);
    }

    private function register(string $name, array $aliases = []): Command {
        $command = new Command($name, $this->plugin, function (Command $command, string $label, array $arguments): bool {
            $this->runs[] = [$label, $arguments];
            return true;
        }, aliases: $aliases);
        $this->map->register($command);
        return $command;
    }

    public function testRunsALineWithThePrefix(): void {
        $this->register('greet', ['hi']);

        self::assertTrue($this->map->dispatch('/-greet  Steve   Alex '));
        self::assertTrue($this->map->dispatch('/-HI'));
        self::assertSame([['greet', ['Steve', 'Alex']], ['HI', []]], $this->runs);
    }

    public function testLeavesOtherLinesToTheChat(): void {
        $this->register('greet');

        self::assertFalse($this->map->dispatch('greet'));
        self::assertFalse($this->map->dispatch('.greet Steve'));
        self::assertFalse($this->map->dispatch('/greet'));
        self::assertSame([], $this->runs);
    }

    public function testHandlesOnlyLocalSlashRequests(): void {
        $this->register('greet', ['hi']);
        $dispatch = FakeNative::$dispatch;

        $inWorld = FakeNative::$inWorld;
        FakeNative::$inWorld = true;
        try {
            self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x0c/-hi  Steve "]));
            self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x02/-"]));
            self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x09/-unknown"]));
            self::assertFalse($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x06/greet"]));
            self::assertFalse($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x06/-hi"]));
        } finally {
            FakeNative::$inWorld = $inWorld;
        }
        self::assertSame([['hi', ['Steve']]], $this->runs);
    }

    public function testWaitsForPlayerUpdatesBeforeDispatchingLocalCommands(): void {
        $this->register('greet', ['hi']);
        $dispatch = FakeNative::$dispatch;

        $inWorld = FakeNative::$inWorld;
        FakeNative::$inWorld = false;
        try {
            self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x0a/-hi Steve"]));
            self::assertTrue(FakeNative::$listening[NativeEvent::TICK]);
            $dispatch(NativeEvent::TICK, []);
            self::assertSame([], $this->runs);

            FakeNative::$inWorld = true;
            $dispatch(NativeEvent::TICK, []);
            $dispatch(NativeEvent::TICK, []);
            self::assertSame([['hi', ['Steve']]], $this->runs);
        } finally {
            FakeNative::$inWorld = $inWorld;
        }
    }

    public function testATakenLabelStaysWithItsOwner(): void {
        $first = $this->register('mine');
        $this->register('mine');

        self::assertSame($first, $this->map->getCommand('mine'));
        self::assertTrue(FakeNative::loggedContaining('/-mine is taken'));
    }

    public function testAFailingCommandIsStillHandled(): void {
        $this->map->register(new Command('fails', $this->plugin, static function (): bool {
            throw new \RuntimeException('command broke');
        }));

        self::assertTrue($this->map->dispatch('/-fails'));
        self::assertTrue(FakeNative::loggedContaining('RuntimeException: command broke'));
    }

    public function testUnloadingThePluginRemovesItsCommands(): void {
        $this->register('temporary', ['temp']);
        Game::getInstance()->getPluginManager()->disablePlugin($this->plugin);

        self::assertNull($this->map->getCommand('temporary'));
        self::assertNull($this->map->getCommand('temp'));
        self::assertNotNull($this->map->getCommand('help'));
    }

    public function testListsEachCommandOnce(): void {
        $command = $this->register('listed', ['l1', 'l2']);

        self::assertCount(1, array_filter($this->map->getCommands(), static fn(Command $each): bool => $each === $command));
    }

    public function testDispatchesCommandClassesAndNestedAliases(): void {
        $command = new class('tools', $this->plugin, aliases: ['t']) extends Command {
            public ?CommandContext $context = null;

            protected function run(CommandContext $context): bool {
                $this->context = $context;
                return true;
            }
        };
        $group = new class('messages', aliases: ['msg']) extends SubCommand {
        };
        $echo = new class('echo', aliases: ['e']) extends SubCommand {
            public ?CommandContext $context = null;

            protected function run(CommandContext $context): bool {
                $this->context = $context;
                return true;
            }
        };
        $command->addSubCommand($group->addSubCommand($echo));
        $this->map->register($command);

        self::assertTrue($this->map->dispatch('/-tools'));
        self::assertSame(['tools'], $command->context?->path);
        self::assertSame([], $command->context?->arguments);
        self::assertTrue($this->map->dispatch('/-T MSG E Steve Alex'));
        self::assertSame($command, $echo->context?->command);
        self::assertSame($echo, $echo->context?->subCommand);
        self::assertSame(['T', 'MSG', 'E'], $echo->context?->path);
        self::assertSame(['Steve', 'Alex'], $echo->context?->arguments);
        self::assertSame(['tools'], $command->context?->path);
        self::assertNull($this->map->getCommand('echo'));
        self::assertSame([$group], $command->getSubCommands());

        Game::getInstance()->getPluginManager()->disablePlugin($this->plugin);
        self::assertNull($this->map->getCommand('tools'));
        self::assertNull($this->map->getCommand('t'));
    }

    public function testFailedSubCommandShowsTheResolvedUsage(): void {
        $command = new Command('tools', $this->plugin, aliases: ['t']);
        $group = new class('messages') extends SubCommand {
        };
        $echo = new class('echo', usage: '<message>', aliases: ['e']) extends SubCommand {
        };
        $command->addSubCommand($group->addSubCommand($echo));

        self::assertSame('/-tools <messages>', $command->executeWithUsage('t', []));
        self::assertSame('/-t messages <echo>', $command->executeWithUsage('t', ['messages', 'unknown']));
        self::assertSame('/-t messages E <message>', $command->executeWithUsage('t', ['messages', 'E']));
        self::assertFalse($command->execute('t', ['messages', 'E']));
    }

    public function testRejectsDuplicateSubCommandAliasesWithoutRegisteringTheNewCommand(): void {
        $command = new Command('tools', $this->plugin);
        $echo = new class('echo', aliases: ['e']) extends SubCommand {
        };
        $command->addSubCommand($echo);

        $duplicate = new class('say', aliases: ['s', 'E']) extends SubCommand {
        };
        try {
            $command->addSubCommand($duplicate);
            self::fail('Expected a duplicate alias to be rejected');
        } catch (\InvalidArgumentException $error) {
            self::assertSame("Duplicate sub-command label 'e'", $error->getMessage());
        }

        self::assertNull($command->getSubCommand('say'));
        self::assertNull($command->getSubCommand('s'));
        self::assertSame($echo, $command->getSubCommand('E'));
    }
}
