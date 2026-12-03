<?php

declare(strict_types=1);

namespace mammoth\native;

use mammoth\Game;
use mammoth\plugin\Plugin;
use mammoth\Session;

/**
 * @internal answers the Mammoth desktop app, one json line in and one out
 */
final class AppLink {

    public function __construct(private readonly Game $game) {
    }

    public function answer(string $line): string {
        $request = json_decode($line, true);
        $id = is_array($request) && is_int($request['id'] ?? null) ? $request['id'] : 0;
        try {
            if (!is_array($request) || !is_string($request['command'] ?? null)) {
                throw new \InvalidArgumentException('not a request');
            }
            $reply = match ($request['command']) {
                'status' => $this->status(),
                'plugin.enable' => $this->enable((string) ($request['name'] ?? '')),
                'plugin.disable' => $this->disable((string) ($request['name'] ?? '')),
                'uninject' => $this->uninject(),
                'reload' => $this->reload(),
                default => throw new \InvalidArgumentException('unknown command ' . $request['command']),
            };
        } catch (\Throwable $error) {
            return self::encode(['id' => $id, 'ok' => false, 'error' => $error->getMessage()]);
        }
        return self::encode(['id' => $id, 'ok' => true] + $reply);
    }

    /**
     * @return array<string, mixed>
     */
    private function status(): array {
        $sessionType = $this->game->getSession();
        $session = match ($sessionType) {
            Session::SINGLEPLAYER => 'singleplayer',
            Session::REALM => 'realm',
            Session::SERVER => 'server',
            default => 'menu',
        };
        $plugins = [];
        foreach ($this->game->getPluginManager()->getPlugins() as $plugin) {
            $plugins[] = [
                'name' => $plugin->getName(),
                'version' => $plugin->getDescription()->getVersion(),
                'enabled' => $plugin->isEnabled(),
            ];
        }
        return [
            'version' => $this->game->getVersion(),
            'session' => $session,
            'inWorld' => $sessionType !== Session::NONE || $this->game->isInWorld(),
            'playing' => $this->game->isPlaying(),
            'problems' => $this->game->getSelfCheckFailures(),
            'plugins' => $plugins,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function enable(string $name): array {
        $manager = $this->game->getPluginManager();
        // installed after injection: load what's new, then enable only this one
        if ($manager->getPlugin($name) === null) {
            $manager->loadPlugins($this->game->getHome() . '/plugins');
        }
        $plugin = $this->plugin($name);
        $manager->enablePlugin($plugin);
        if (!$plugin->isEnabled()) {
            throw new \RuntimeException("$name failed to enable, see the log");
        }
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function disable(string $name): array {
        $this->game->getPluginManager()->disablePlugin($this->plugin($name));
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function uninject(): array {
        $this->game->uninject();
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private function reload(): array {
        if (!$this->game->reload()) {
            throw new \RuntimeException("the PHP request could not be queued for reload");
        }
        return [];
    }

    private function plugin(string $name): Plugin {
        return $this->game->getPluginManager()->getPlugin($name)
            ?? throw new \InvalidArgumentException("$name isn't loaded");
    }

    /**
     * @param array<string, mixed> $value
     */
    private static function encode(array $value): string {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
