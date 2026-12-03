<?php

declare(strict_types=1);

namespace mammoth\native;

use mammoth\entity\Entity;
use mammoth\event\block\BlockBreakEvent;
use mammoth\event\block\BlockChangedEvent;
use mammoth\event\block\BlockPlaceEvent;
use mammoth\event\chat\ChatReceiveEvent;
use mammoth\event\chat\ChatSendEvent;
use mammoth\event\Event;
use mammoth\event\input\MouseButtonEvent;
use mammoth\event\input\MouseScrollEvent;
use mammoth\event\player\PlayerAttackEvent;
use mammoth\event\player\PlayerInteractEvent;
use mammoth\event\render\RenderEvent;
use mammoth\math\Vector3;
use mammoth\world\Block;
use mammoth\event\input\KeyHeldEvent;
use mammoth\event\input\KeyPressEvent;
use mammoth\event\input\KeyReleaseEvent;
use mammoth\event\player\PlayerTurnEvent;
use mammoth\event\server\DataPacketReceiveEvent;
use mammoth\event\server\DataPacketSendEvent;

/**
 * @internal the events the loader raises; same ids as php::Event in Mammoth.Loader/src/php/Runtime.hpp
 */
final class NativeEvent {

    public const KEY_PRESS = 0;
    public const KEY_HELD = 1;
    public const KEY_RELEASE = 2;
    public const PLAYER_TURN = 3;
    public const DATA_PACKET_RECEIVE = 4;
    public const DATA_PACKET_SEND = 5;
    public const MOUSE_BUTTON = 6;
    public const MOUSE_SCROLL = 7;
    public const CHAT_SEND = 8;
    public const CHAT_RECEIVE = 9;
    public const PLAYER_INTERACT = 10;
    public const BLOCK_BREAK = 11;
    public const PLAYER_ATTACK = 12;
    public const BLOCK_PLACE = 13;
    public const RESOURCE_PACK_PACKET = 18;
    public const COMMAND_REQUEST = 19;
    public const AVAILABLE_COMMANDS = 20;

    // the schedulers' heartbeat, 20 a second; not an event plugins see
    public const TICK = 14;
    public const RENDER = 15;
    // a request from the desktop app; not an event plugins see
    public const APP_COMMAND = 16;
    public const BLOCK_CHANGED = 17;

    public const CLASSES = [
        self::KEY_PRESS => KeyPressEvent::class,
        self::KEY_HELD => KeyHeldEvent::class,
        self::KEY_RELEASE => KeyReleaseEvent::class,
        self::PLAYER_TURN => PlayerTurnEvent::class,
        self::DATA_PACKET_RECEIVE => DataPacketReceiveEvent::class,
        self::DATA_PACKET_SEND => DataPacketSendEvent::class,
        self::MOUSE_BUTTON => MouseButtonEvent::class,
        self::MOUSE_SCROLL => MouseScrollEvent::class,
        self::CHAT_SEND => ChatSendEvent::class,
        self::CHAT_RECEIVE => ChatReceiveEvent::class,
        self::PLAYER_INTERACT => PlayerInteractEvent::class,
        self::BLOCK_BREAK => BlockBreakEvent::class,
        self::BLOCK_CHANGED => BlockChangedEvent::class,
        self::PLAYER_ATTACK => PlayerAttackEvent::class,
        self::BLOCK_PLACE => BlockPlaceEvent::class,
        self::RENDER => RenderEvent::class,
    ];

    private function __construct() {
    }

    /**
     * @param list<int|float|string> $arguments
     */
    public static function create(int $id, array $arguments): ?Event {
        return match ($id) {
            self::KEY_PRESS => new KeyPressEvent($arguments[0]),
            self::KEY_HELD => new KeyHeldEvent($arguments[0]),
            self::KEY_RELEASE => new KeyReleaseEvent($arguments[0]),
            self::PLAYER_TURN => new PlayerTurnEvent($arguments[0], $arguments[1]),
            self::DATA_PACKET_RECEIVE => new DataPacketReceiveEvent($arguments[0], $arguments[1]),
            self::DATA_PACKET_SEND => new DataPacketSendEvent($arguments[0], $arguments[1]),
            self::MOUSE_BUTTON => new MouseButtonEvent($arguments[0], $arguments[1] !== 0),
            self::MOUSE_SCROLL => new MouseScrollEvent($arguments[0], $arguments[1] !== 0),
            self::CHAT_SEND => new ChatSendEvent($arguments[0]),
            self::CHAT_RECEIVE => new ChatReceiveEvent($arguments[0]),
            // x, y, z, face, block name
            self::PLAYER_INTERACT => new PlayerInteractEvent(
                new Block($arguments[4], $arguments[0], $arguments[1], $arguments[2]), $arguments[3]),
            self::BLOCK_BREAK => new BlockBreakEvent(
                new Block($arguments[4], $arguments[0], $arguments[1], $arguments[2]), $arguments[3]),
            // type, runtime id or -1, x, y, z
            self::PLAYER_ATTACK => new PlayerAttackEvent(new Entity($arguments[0],
                $arguments[1] === -1 ? null : $arguments[1], new Vector3($arguments[2], $arguments[3], $arguments[4]),
                $arguments[5])),
            // placed x, y, z, name, against x, y, z, name, face
            self::BLOCK_CHANGED => new BlockChangedEvent(
                new Block($arguments[3], $arguments[0], $arguments[1], $arguments[2])),
            self::BLOCK_PLACE => new BlockPlaceEvent(
                new Block($arguments[3], $arguments[0], $arguments[1], $arguments[2]),
                new Block($arguments[7], $arguments[4], $arguments[5], $arguments[6]), $arguments[8]),
            self::RENDER => new RenderEvent(),
            default => null,
        };
    }
}
