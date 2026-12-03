<?php

declare(strict_types=1);

namespace mammoth\native;

use mammoth\entity\Entity;
use mammoth\event\entity\EntityDespawnEvent;
use mammoth\event\entity\EntitySpawnEvent;
use mammoth\event\Event;
use mammoth\event\game\ScreenChangeEvent;
use mammoth\event\player\PlayerDeathEvent;
use mammoth\event\player\PlayerHurtEvent;
use mammoth\event\server\ServerJoinEvent;
use mammoth\event\server\ServerQuitEvent;
use mammoth\Game;
use mammoth\Session;

/**
 * @internal the events nothing in the game raises: the state is compared tick to tick, and only for events a plugin
 * listens to
 */
final class Watcher {

    public const EVENTS = [
        PlayerHurtEvent::class,
        PlayerDeathEvent::class,
        EntitySpawnEvent::class,
        EntityDespawnEvent::class,
        ServerJoinEvent::class,
        ServerQuitEvent::class,
        ScreenChangeEvent::class,
    ];

    // the whole world the client knows, not a radius
    private const EVERYWHERE = 1.0e6;

    private ?float $health = null;
    /** @var array<int, Entity>|null by runtime id, null until the first look */
    private ?array $entities = null;
    private int $session = Session::NONE;
    private ?string $screen = null;
    private readonly ChunkWatcher $chunks;

    public function __construct(private readonly Game $game) {
        $this->chunks = new ChunkWatcher($game);
    }

    public function wanted(): bool {
        if ($this->chunks->wanted()) {
            return true;
        }
        foreach (self::EVENTS as $event) {
            if ($this->game->getPluginManager()->hasHandlers($event)) {
                return true;
            }
        }
        return false;
    }

    public function tick(): void {
        $manager = $this->game->getPluginManager();
        $player = $this->game->getLocalPlayer();
        $session = $this->game->getSession();
        if ($player === null && $session !== Session::NONE) {
            return;
        }
        if ($session !== $this->session) {
            if ($this->session !== Session::NONE) {
                $this->call(ServerQuitEvent::class, fn() => new ServerQuitEvent($this->session));
            }
            if ($session !== Session::NONE) {
                $this->call(ServerJoinEvent::class, fn() => new ServerJoinEvent($session));
            }
            $this->session = $session;
            $this->health = null;
            $this->entities = null;
            $this->screen = null;
        }
        $this->chunks->tick($player, $session);
        if ($player === null) {
            return;
        }

        if ($manager->hasHandlers(PlayerHurtEvent::class) || $manager->hasHandlers(PlayerDeathEvent::class)) {
            $health = $player->getHealth();
            if ($this->health !== null && $health < $this->health) {
                $before = $this->health;
                $this->call(PlayerHurtEvent::class, fn() => new PlayerHurtEvent($before, $health));
                if ($health <= 0.0) {
                    $this->call(PlayerDeathEvent::class, fn() => new PlayerDeathEvent($player->getPosition()));
                }
            }
            $this->health = $health;
        }

        if ($manager->hasHandlers(EntitySpawnEvent::class) || $manager->hasHandlers(EntityDespawnEvent::class)) {
            $now = [];
            foreach ($player->getNearbyEntities(self::EVERYWHERE) as $entity) {
                if ($entity->getRuntimeId() !== null) {
                    $now[$entity->getRuntimeId()] = $entity;
                }
            }
            // the first look only learns what's there: it was there before the plugin
            if ($this->entities !== null) {
                foreach (array_diff_key($now, $this->entities) as $entity) {
                    $this->call(EntitySpawnEvent::class, fn() => new EntitySpawnEvent($entity));
                }
                foreach (array_diff_key($this->entities, $now) as $entity) {
                    $this->call(EntityDespawnEvent::class, fn() => new EntityDespawnEvent($entity));
                }
            }
            $this->entities = $now;
        }

        if ($manager->hasHandlers(ScreenChangeEvent::class)) {
            $screen = $this->game->getScreen() ?? '';
            if ($this->screen !== null && $screen !== $this->screen) {
                $previous = $this->screen;
                $this->call(ScreenChangeEvent::class, fn() => new ScreenChangeEvent($previous, $screen));
            }
            $this->screen = $screen;
        }
    }

    /**
     * @param class-string<Event> $class
     * @param \Closure(): Event $create
     */
    private function call(string $class, \Closure $create): void {
        if ($this->game->getPluginManager()->hasHandlers($class)) {
            $this->game->getPluginManager()->callEvent($create());
        }
    }
}
