<?php

declare(strict_types=1);

namespace mammoth\tests\native;

use mammoth\event\EventPriority;
use mammoth\event\server\ServerQuitEvent;
use mammoth\Game;
use mammoth\native\AppLink;
use mammoth\native\NativeEvent;
use mammoth\Session;
use mammoth\tests\FakeNative;
use mammoth\tests\TestPlugin;
use PHPUnit\Framework\TestCase;

final class AppLinkTest extends TestCase {

    public function testServerSessionSurvivesATemporaryPauseInPlayerUpdates(): void {
        $game = Game::getInstance();
        $manager = $game->getPluginManager();
        $plugin = TestPlugin::create('SessionStatus');
        $link = new AppLink($game);
        $dispatch = FakeNative::$dispatch;
        $oldInWorld = FakeNative::$inWorld;
        $oldSession = FakeNative::$session;
        $quits = [];
        $manager->registerEvent(ServerQuitEvent::class, static function (ServerQuitEvent $event) use (&$quits): void {
            if ($event->getSession() === Session::SERVER) {
                $quits[] = $event->getSession();
            }
        }, EventPriority::NORMAL, $plugin);

        try {
            FakeNative::$session = Session::SERVER;
            FakeNative::$inWorld = true;
            $dispatch(NativeEvent::TICK, []);

            FakeNative::$inWorld = false;
            $dispatch(NativeEvent::TICK, []);
            $chat = json_decode($link->answer('{"command":"status"}'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('server', $chat['session']);
            self::assertTrue($chat['inWorld']);
            self::assertFalse($chat['playing']);
            self::assertNull($game->getLocalPlayer());
            self::assertSame([], $quits);

            FakeNative::$session = Session::NONE;
            $dispatch(NativeEvent::TICK, []);
            $menu = json_decode($link->answer('{"command":"status"}'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('menu', $menu['session']);
            self::assertFalse($menu['inWorld']);
            self::assertSame([Session::SERVER], $quits);
        } finally {
            FakeNative::$inWorld = $oldInWorld;
            FakeNative::$session = $oldSession;
            $manager->unloadPlugin($plugin);
        }
    }
}
