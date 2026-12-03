<?php

declare(strict_types=1);

namespace example\mapcapture;

use mammoth\command\Command;
use mammoth\event\block\BlockChangedEvent;
use mammoth\event\Listener;
use mammoth\event\server\ServerQuitEvent;
use mammoth\event\world\ChunkLoadEvent;
use mammoth\event\world\ChunkUnloadEvent;
use mammoth\plugin\PluginBase;
use mammoth\scheduler\ClosureTask;
use mammoth\scheduler\TaskHandler;
use mammoth\world\ChunkPosition;

class Main extends PluginBase implements Listener {

    private ?string $directory = null;
    private ?TaskHandler $task = null;
    private bool $finishing = false;

    /** @var array<string, ChunkPosition> */
    private array $pending = [];

    protected function onEnable(): void {
        $this->getGame()->getPluginManager()->registerEvents($this, $this);
    }

    protected function onDisable(): void {
        $this->stop();
    }

    public function onCommand(Command $command, string $label, array $arguments): bool {
        $player = $this->getGame()->getLocalPlayer();
        if ($player === null) {
            return false;
        }
        if ($this->directory !== null) {
            $this->finishing = true;
            $player->sendMessage(count($this->pending) . ' chunks still queued. Keep this world open until saving finishes.');
            return true;
        }

        $directory = $this->getDataFolder() . '/map-' . date('Ymd-His') . '-' . bin2hex(random_bytes(3));
        if (!mkdir($directory)) {
            throw new \RuntimeException('could not create the map recording folder');
        }
        $this->directory = $directory;
        $position = $player->getPosition();
        if ($player->getWorld()->getDimension() === 0) {
            $spawn = array_map(static fn(float $coordinate): int => (int) floor($coordinate),
                [$position->x, $position->y, $position->z]);
            $metadata = json_encode($spawn, JSON_THROW_ON_ERROR);
            if (file_put_contents($directory . '/spawn.json', $metadata) !== strlen($metadata)) {
                $this->getLogger()->warning('Could not save the capture spawn position');
            }
        }
        $x = (int) floor($position->x / 16);
        $z = (int) floor($position->z / 16);
        foreach ($player->getWorld()->getLoadedChunksAround($x, $z, 32) as $chunk) {
            $this->queue($chunk);
        }
        $this->task = $this->getScheduler()->scheduleRepeatingTask(new ClosureTask($this->capture(...)), 1);
        $player->sendMessage('Recording client chunks. Run /-mapcapture again to finish.');
        return true;
    }

    public function onChunkLoad(ChunkLoadEvent $event): void {
        if ($this->directory !== null && !$this->finishing) {
            $this->queue($event->getChunk());
        }
    }

    public function onChunkUnload(ChunkUnloadEvent $event): void {
        unset($this->pending[self::chunkName($event->getChunk())]);
    }

    public function onBlockChanged(BlockChangedEvent $event): void {
        if ($this->directory === null || $this->finishing) {
            return;
        }
        $dimension = $this->getGame()->getLocalPlayer()?->getWorld()->getDimension();
        if ($dimension !== null) {
            $block = $event->getBlock();
            $this->queue(new ChunkPosition($block->getX() >> 4, $block->getZ() >> 4, $dimension));
        }
    }

    public function onQuit(ServerQuitEvent $event): void {
        $this->stop();
    }

    private function queue(ChunkPosition $chunk): void {
        $this->pending[self::chunkName($chunk)] = $chunk;
    }

    private static function chunkName(ChunkPosition $chunk): string {
        return "$chunk->dimension-$chunk->x-$chunk->z";
    }

    private function capture(): void {
        $name = array_key_first($this->pending);
        if ($this->directory === null) {
            return;
        }
        if ($name === null) {
            if ($this->finishing) {
                $this->getGame()->getLocalPlayer()?->sendMessage('Map saved in ' . $this->directory);
                $this->stop();
            }
            return;
        }
        $chunk = $this->pending[$name];
        unset($this->pending[$name]);
        $snapshot = $this->getGame()->getLocalPlayer()?->getWorld()->captureChunk($chunk);
        if ($snapshot === null) {
            return;
        }
        $target = $this->directory . '/' . $name . '.mch';
        $temporary = $target . '.tmp';
        $data = $snapshot->encode();
        if (file_put_contents($temporary, $data) !== strlen($data) || !rename($temporary, $target)) {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            $this->stop();
            throw new \RuntimeException("could not save $target");
        }
    }

    private function stop(): void {
        $this->task?->cancel();
        $this->task = null;
        $this->pending = [];
        $this->finishing = false;
        $this->directory = null;
    }
}
