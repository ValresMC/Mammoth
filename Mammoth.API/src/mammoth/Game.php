<?php

declare(strict_types=1);

namespace mammoth;

use mammoth\command\CommandMap;
use mammoth\command\CommandPackets;
use mammoth\event\Cancellable;
use mammoth\event\chat\ChatEvent;
use mammoth\event\server\DataPacketSendEvent;
use mammoth\log\Logger;
use mammoth\native\AppLink;
use mammoth\native\Watcher;
use mammoth\native\NativeEvent;
use mammoth\network\NetworkSession;
use mammoth\player\LocalPlayer;
use mammoth\plugin\Plugin;
use mammoth\plugin\PluginManager;
use mammoth\resourcepack\ResourcePackTracker;
use mammoth\scheduler\TaskScheduler;
use mammoth\unsafe\Hook;

final class Game {

    public const API_VERSION = '1.0.0';

    // ops of native\player, see LocalPlayer
    private const SET_GAMMA = 32;
    private const FIELD_OF_VIEW = 33;
    private const SET_FIELD_OF_VIEW = 34;
    private const PLAYER_LIST = 35;
    private const SET_TIMER = 37;
    private const SCREEN = 46;
    private const RELOAD = 47;
    private const SELF_CHECK = 48;
    private const FORGET_WEB_SCREEN = 49;
    private const LOCAL_COMMAND_TIMEOUT_TICKS = 60;
    public const UNNAMED_SCREEN = 'menu';

    private static ?Game $instance = null;

    private readonly Logger $logger;
    private readonly PluginManager $pluginManager;
    private readonly CommandMap $commandMap;
    private int $tick = 0;
    /** @var list<array{line: string, expiresAt: int}> */
    private array $pendingLocalCommands = [];
    /** @var array<string, TaskScheduler> by plugin name */
    private array $schedulers = [];
    private readonly LocalPlayer $localPlayer;
    private readonly NetworkSession $networkSession;
    private readonly AppLink $appLink;
    private readonly Watcher $watcher;
    private readonly ResourcePackTracker $resourcePacks;

    private function __construct(private readonly string $home) {
        $this->logger = new Logger('Mammoth');
        $this->commandMap = new CommandMap($this);
        $this->pluginManager = new PluginManager($this);
        $this->localPlayer = new LocalPlayer();
        $this->networkSession = new NetworkSession();
        $this->appLink = new AppLink($this);
        $this->watcher = new Watcher($this);
        $this->resourcePacks = new ResourcePackTracker($this->pluginManager);
    }

    /**
     * @internal called once by bootstrap.php
     */
    public static function start(string $home): void {
        if (self::$instance !== null) {
            return;
        }
        $game = new self($home);
        self::$instance = $game;
        native\set_dispatcher($game->dispatch(...));
        native\set_hook_dispatcher(Hook::dispatch(...));
        // the loader stops php on uninject: plugins are disabled before anything goes away
        register_shutdown_function($game->shutdown(...));

        $game->logger->info(sprintf('PHP %s with %s', PHP_VERSION, implode(', ', array_unique(array_merge(
            array_diff(get_loaded_extensions(), ['Core', 'date', 'hash', 'json', 'pcre', 'random', 'Reflection', 'SPL',
                'standard']), get_loaded_extensions(true))))));
        $plugins = $game->pluginManager->loadPlugins($home . '/plugins');
        // the app turns plugins off in mammoth.json: they load, so it can turn them back on without a restart
        $disabled = $game->disabledPlugins();
        $enabled = 0;
        foreach ($plugins as $plugin) {
            if (!in_array($plugin->getName(), $disabled, true)) {
                $game->pluginManager->enablePlugin($plugin);
                $enabled += $plugin->isEnabled() ? 1 : 0;
            }
        }
        $game->logger->info(sprintf('%d plugin(s) enabled', $enabled));
    }

    /**
     * @return list<string>
     */
    private function disabledPlugins(): array {
        $settings = json_decode((string) @file_get_contents($this->home . '/mammoth.json'), true);
        $disabled = is_array($settings) ? $settings['disabled'] ?? [] : [];
        return is_array($disabled) ? array_values(array_filter($disabled, 'is_string')) : [];
    }

    public static function getInstance(): Game {
        return self::$instance ?? throw new \LogicException('Mammoth has not started');
    }

    public function getHome(): string {
        return $this->home;
    }

    public function getLogger(): Logger {
        return $this->logger;
    }

    public function getPluginManager(): PluginManager {
        return $this->pluginManager;
    }

    public function getCommandMap(): CommandMap {
        return $this->commandMap;
    }

    /** @internal */
    public function wantsResourcePackEvents(): bool {
        return isset($this->resourcePacks) && $this->resourcePacks->interested();
    }

    /**
     * game ticks since Mammoth started, 20 a second
     */
    public function getTick(): int {
        return $this->tick;
    }

    /**
     * @internal each plugin gets its own through PluginBase::getScheduler()
     */
    public function createScheduler(Plugin $plugin): TaskScheduler {
        return $this->schedulers[$plugin->getName()] = new TaskScheduler($plugin->getLogger(), fn(): int => $this->tick,
            $this->updateTicking(...));
    }

    /**
     * @internal
     */
    public function removeScheduler(Plugin $plugin): void {
        unset($this->schedulers[$plugin->getName()]);
        $this->updateTicking();
    }

    /**
     * the loader only ticks php while some task waits
     */
    private function updateTicking(): void {
        $busy = $this->pendingLocalCommands !== [] || (isset($this->watcher) && $this->watcher->wanted());
        foreach ($this->schedulers as $scheduler) {
            $busy = $busy || !$scheduler->isEmpty();
        }
        native\listen(NativeEvent::TICK, $busy);
    }

    /**
     * @internal the plugin manager's handlers changed
     */
    public function refreshTicking(): void {
        $this->updateTicking();
    }

    /**
     * the player is only there while in a world
     */
    public function getLocalPlayer(): ?LocalPlayer {
        return native\in_world() ? $this->localPlayer : null;
    }

    public function getNetworkSession(): NetworkSession {
        return $this->networkSession;
    }

    public function isInWorld(): bool {
        return native\in_world();
    }

    /**
     * in a world with no menu, inventory, chat or other screen open over it
     */
    public function isPlaying(): bool {
        return native\playing();
    }

    /**
     * what you play on right now, one of the Session constants
     */
    public function getSession(): int {
        return native\session();
    }

    /**
     * the game build, like 1.26.63.1; offsets in mammoth\unsafe code only hold for one
     */
    public function getVersion(): string {
        return native\game_version();
    }

    /**
     * the brightness the game draws with, 1 being its brightest and higher brighter still; null gives back the
     * player's own. only in a world
     */
    public function setBrightness(?float $brightness): bool {
        return self::player(self::SET_GAMMA, [$brightness !== null, $brightness ?? 0.0]) !== null;
    }

    /**
     * degrees, as the video settings show it; null outside a world
     */
    public function getFieldOfView(): ?float {
        $degrees = self::player(self::FIELD_OF_VIEW)[0] ?? null;
        return is_float($degrees) ? $degrees : null;
    }

    /**
     * the video setting itself, saved with the game's options like the slider; only in a world
     */
    public function setFieldOfView(float $degrees): bool {
        return (bool) (self::player(self::SET_FIELD_OF_VIEW, [$degrees])[0] ?? false);
    }

    /**
     * how fast your client simulates: 2 runs everything twice as fast, 1 is the game's own speed. it goes through the
     * time scale a server can set, so a server that checks movement sees you move faster. only in a world
     */
    public function setTimer(float $speed): bool {
        return self::player(self::SET_TIMER, [$speed]) !== null;
    }

    /**
     * the game's name for the screen over the world, like inventory_screen or chat_screen; empty while you play, null
     * outside a world. of the screens drawn with the game's web ui, the pause menu is pause_screen; the others, like
     * the settings, have no name the client can read and are "menu"
     */
    public function getScreen(): ?string {
        $screens = self::player(self::SCREEN);
        $screen = $screens[0] ?? null;
        if (!is_string($screen)) {
            return null;
        }
        if ($screen !== '') {
            return $screen;
        }
        if ($this->isPlaying()) {
            // the game doesn't say when a web ui screen closes: back to playing, it has
            self::player(self::FORGET_WEB_SCREEN);
            return '';
        }
        $web = $screens[1] ?? '';
        return is_string($web) && $web !== '' ? $web : self::UNNAMED_SCREEN;
    }

    /**
     * the names of everyone in the world, you included, as the player list shows them
     *
     * @return list<string>
     */
    public function getPlayerList(): array {
        return array_values(array_map('strval', self::player(self::PLAYER_LIST) ?? []));
    }

    /**
     * @param list<int|float|string|bool> $arguments
     * @return list<int|float|string|bool|null>|null null outside a world
     */
    private static function player(int $op, array $arguments = []): ?array {
        try {
            return native\player($op, $arguments);
        } catch (\Error) {
            return null;
        }
    }

    /**
     * frees the mouse from the game, like opening a menu does, until grabCursor(); false before a world was joined
     */
    public function releaseCursor(): bool {
        return native\release_cursor();
    }

    /**
     * locks the mouse back into the game; false before a world was joined
     */
    public function grabCursor(): bool {
        return native\grab_cursor();
    }

    /**
     * what the self check on the first world found wrong on this game build, like "the camera (drawing in the
     * world)": the parts of the API that need their offsets looked at
     *
     * @return list<string>
     */
    public function getSelfCheckFailures(): array {
        return array_values(array_map('strval', self::player(self::SELF_CHECK) ?? []));
    }

    /**
     * Mammoth out of the game and back in, every plugin loaded fresh from its files: how a plugin's code change
     * shows up, since PHP can't unload a class. it happens a moment after, outside this call
     */
    public function reload(): bool {
        if (function_exists('opcache_reset')) {
            opcache_reset();
        }
        return (bool) (native\player(self::RELOAD, [])[0] ?? false);
    }

    /**
     * takes Mammoth out of the game once the current event is done: every plugin is disabled, then unloaded
     */
    public function uninject(): void {
        native\uninject();
    }

    private function shutdown(): void {
        foreach (array_reverse($this->pluginManager->getPlugins()) as $plugin) {
            $this->pluginManager->disablePlugin($plugin);
        }
        $this->logger->info('every plugin is disabled');
    }

    private function dispatchLocalCommand(string $line): bool {
        if ($this->pendingLocalCommands === [] && $this->isInWorld()) {
            return $this->commandMap->dispatch($line);
        }
        // the chat box can stop player updates before it submits the command
        $this->pendingLocalCommands[] = ['line' => $line, 'expiresAt' => $this->tick + self::LOCAL_COMMAND_TIMEOUT_TICKS];
        $this->updateTicking();
        return true;
    }

    private function flushLocalCommands(): void {
        if ($this->pendingLocalCommands === []) {
            return;
        }
        $pending = array_filter($this->pendingLocalCommands, fn(array $entry): bool => $this->tick < $entry['expiresAt']);
        if ($pending !== [] && !$this->isInWorld()) {
            $this->pendingLocalCommands = array_values($pending);
            return;
        }

        $this->pendingLocalCommands = [];
        $this->updateTicking();
        foreach ($pending as $entry) {
            $this->commandMap->dispatch($entry['line']);
        }
    }

    /**
     * @param list<int|float|string> $arguments
     */
    private function dispatch(int $id, array $arguments): bool {
        try {
            if ($id === NativeEvent::APP_COMMAND) {
                native\replace_buffer($this->appLink->answer($arguments[0]));
                return false;
            }
            if ($id === NativeEvent::RESOURCE_PACK_PACKET) {
                $this->resourcePacks->receive($arguments[0], $arguments[1]);
                return false;
            }
            if ($id === NativeEvent::COMMAND_REQUEST) {
                $line = CommandPackets::localRequest($arguments[0]);
                return $line !== null && $this->dispatchLocalCommand($line);
            }
            if ($id === NativeEvent::AVAILABLE_COMMANDS) {
                // the command records use the protocol shared by the verified 26.60 through 26.65 builds
                if (in_array($this->getVersion(), ['1.26.60.5', '1.26.63.1', '1.26.65.1'], true)) {
                    $buffer = CommandPackets::advertise($arguments[0], $this->commandMap->getCommands());
                    if ($buffer !== null) {
                        native\replace_buffer($buffer);
                    }
                }
                return false;
            }
            if ($id === NativeEvent::TICK) {
                $this->tick++;
                foreach ($this->schedulers as $scheduler) {
                    $scheduler->heartbeat($this->tick);
                }
                if ($this->watcher->wanted()) {
                    $this->watcher->tick();
                }
                $this->flushLocalCommands();
                return false;
            }
            $event = NativeEvent::create($id, $arguments);
            if ($event === null) {
                return false;
            }
            $this->pluginManager->callEvent($event);
            if ($event instanceof DataPacketSendEvent && $event->isBufferChanged()) {
                native\replace_buffer($event->getBuffer());
            } elseif ($event instanceof ChatEvent && $event->isMessageChanged()) {
                native\replace_buffer($event->getMessage());
            }
            return $event instanceof Cancellable && $event->isCancelled();
        } catch (\Throwable $error) {
            $this->logger->logException($error);
            return false;
        }
    }
}
