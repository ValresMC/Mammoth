<?php

declare(strict_types=1);

namespace mammoth\tests\plugin;

use mammoth\event\chat\ChatSendEvent;
use mammoth\event\EventPriority;
use mammoth\event\Listener;
use mammoth\event\render\RenderEvent;
use mammoth\Game;
use mammoth\native\NativeEvent;
use mammoth\plugin\PluginException;
use mammoth\plugin\PluginManager;
use mammoth\tests\CancellableTestEvent;
use mammoth\tests\FakeNative;
use mammoth\tests\TestEvent;
use mammoth\tests\TestPlugin;
use PHPUnit\Framework\TestCase;

final class EventDispatchTest extends TestCase {

    private PluginManager $manager;
    private TestPlugin $plugin;

    protected function setUp(): void {
        $this->manager = Game::getInstance()->getPluginManager();
        $this->plugin = TestPlugin::create('Events' . bin2hex(random_bytes(4)));
    }

    protected function tearDown(): void {
        $this->manager->unloadPlugin($this->plugin);
    }

    private function on(string $event, string $name, int $priority = EventPriority::NORMAL, bool $handleCancelled = false): void {
        $this->manager->registerEvent($event, static function (TestEvent $event) use ($name): void {
            $event->calls[] = $name;
        }, $priority, $this->plugin, $handleCancelled);
    }

    public function testRunsHandlersByPriorityThenByRegistration(): void {
        $this->on(TestEvent::class, 'monitor', EventPriority::MONITOR);
        $this->on(TestEvent::class, 'normal 1');
        $this->on(TestEvent::class, 'lowest', EventPriority::LOWEST);
        $this->on(TestEvent::class, 'normal 2');

        $event = new TestEvent();
        $event->call();

        self::assertSame(['lowest', 'normal 1', 'normal 2', 'monitor'], $event->calls);
    }

    public function testParentHandlersRunForChildEvents(): void {
        $this->on(TestEvent::class, 'parent');
        $this->on(CancellableTestEvent::class, 'child', EventPriority::HIGH);

        $parent = new TestEvent();
        $parent->call();
        $child = new CancellableTestEvent();
        $child->call();

        self::assertSame(['parent'], $parent->calls);
        self::assertSame(['parent', 'child'], $child->calls);
    }

    public function testACancelledEventSkipsHandlersThatDontAskForIt(): void {
        $this->manager->registerEvent(CancellableTestEvent::class, static function (CancellableTestEvent $event): void {
            $event->cancel();
        }, EventPriority::LOW, $this->plugin);
        $this->on(CancellableTestEvent::class, 'skipped');
        $this->on(CancellableTestEvent::class, 'monitor', EventPriority::MONITOR, true);

        $event = new CancellableTestEvent();
        $event->call();

        self::assertTrue($event->isCancelled());
        self::assertSame(['monitor'], $event->calls);
    }

    public function testAFailingHandlerDoesNotStopTheOthers(): void {
        $this->manager->registerEvent(TestEvent::class, static function (TestEvent $event): void {
            throw new \RuntimeException('boom');
        }, EventPriority::LOW, $this->plugin);
        $this->on(TestEvent::class, 'after');

        $event = new TestEvent();
        $event->call();

        self::assertSame(['after'], $event->calls);
        self::assertTrue(FakeNative::loggedContaining('RuntimeException: boom'));
    }

    public function testRegistersAListenersPublicMethodsByTheirDocblock(): void {
        $listener = new class implements Listener {

            /**
             * @priority HIGHEST
             */
            public function late(TestEvent $event): void {
                $event->calls[] = 'late';
            }

            public function early(TestEvent $event): void {
                $event->calls[] = 'early';
            }

            /**
             * @notHandler
             */
            public function ignored(TestEvent $event): void {
                $event->calls[] = 'ignored';
            }

            public function notAnEvent(\stdClass $object): void {
            }

            private function hidden(TestEvent $event): void {
                $event->calls[] = 'hidden';
            }
        };
        $this->manager->registerEvents($listener, $this->plugin);

        $event = new TestEvent();
        $event->call();
        self::assertSame(['early', 'late'], $event->calls);

        $this->manager->unregisterEvents($listener);
        $event = new TestEvent();
        $event->call();
        self::assertSame([], $event->calls);
    }

    public function testADisabledPluginsHandlersAreDropped(): void {
        $this->on(TestEvent::class, 'handler');
        $this->manager->disablePlugin($this->plugin);

        $event = new TestEvent();
        $event->call();

        self::assertSame([], $event->calls);
        self::assertFalse($this->manager->hasHandlers(TestEvent::class));
    }

    public function testADisabledPluginCantRegister(): void {
        $this->manager->disablePlugin($this->plugin);

        $this->expectException(PluginException::class);
        $this->on(TestEvent::class, 'handler');
    }

    public function testRefusesAClassThatIsNotAnEvent(): void {
        $this->expectException(PluginException::class);
        $this->manager->registerEvent(\stdClass::class, static function (): void {
        }, EventPriority::NORMAL, $this->plugin);
    }

    public function testTellsTheLoaderWhichEventsAreListenedTo(): void {
        self::assertFalse(FakeNative::$listening[NativeEvent::RENDER]);
        self::assertFalse(FakeNative::$listening[NativeEvent::CHAT_SEND]);

        $this->manager->registerEvent(RenderEvent::class, static function (): void {
        }, EventPriority::NORMAL, $this->plugin);
        $this->manager->registerEvent(ChatSendEvent::class, static function (): void {
        }, EventPriority::NORMAL, $this->plugin);
        self::assertTrue(FakeNative::$listening[NativeEvent::RENDER]);
        self::assertTrue(FakeNative::$listening[NativeEvent::CHAT_SEND]);

        $this->manager->disablePlugin($this->plugin);
        self::assertFalse(FakeNative::$listening[NativeEvent::RENDER]);
        self::assertFalse(FakeNative::$listening[NativeEvent::CHAT_SEND]);
    }

    public function testUnknownPriorityName(): void {
        $this->expectException(\InvalidArgumentException::class);
        EventPriority::fromName('URGENT');
    }
}
