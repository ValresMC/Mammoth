<?php

declare(strict_types=1);

namespace mammoth\tests\command;

use mammoth\command\Command;
use mammoth\command\CommandMap;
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

        self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x0c/-hi  Steve "]));
        self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x02/-"]));
        self::assertTrue($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x09/-unknown"]));
        self::assertFalse($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x06/greet"]));
        self::assertFalse($dispatch(NativeEvent::COMMAND_REQUEST, ["\x4d\x06/-hi"]));
        self::assertSame([['hi', ['Steve']]], $this->runs);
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
}
