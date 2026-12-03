<?php

declare(strict_types=1);

namespace mammoth\plugin;

use mammoth\command\Command;
use mammoth\event\Cancellable;
use mammoth\event\Event;
use mammoth\event\EventPriority;
use mammoth\event\Listener;
use mammoth\event\RegisteredListener;
use mammoth\Game;
use mammoth\native;
use mammoth\native\NativeEvent;
use mammoth\unsafe\Hook;
use mammoth\utils\Yaml;

final class PluginManager {

    /** @var array<string, Plugin> */
    private array $plugins = [];

    /**
     * handlers by the event class they were registered for, sorted by priority
     *
     * @var array<class-string<Event>, RegisteredListener[]>
     */
    private array $handlers = [];

    /**
     * every handler an event class runs, parents included and sorted, built on its first call
     *
     * @var array<class-string<Event>, RegisteredListener[]>
     */
    private array $resolved = [];

    public function __construct(private readonly Game $game) {
        $this->updateNativeEvents();
    }

    public function getPlugin(string $name): ?Plugin {
        return $this->plugins[$name] ?? null;
    }

    /**
     * @return array<string, Plugin>
     */
    public function getPlugins(): array {
        return $this->plugins;
    }

    /**
     * loads every plugin folder and .phar in the directory, dependencies first
     *
     * @return Plugin[] the plugins that loaded
     */
    public function loadPlugins(string $directory): array {
        $found = [];
        foreach (glob($directory . '/*') ?: [] as $path) {
            $root = str_ends_with($path, '.phar') ? 'phar://' . $path : $path;
            if (!is_file($root . '/plugin.yml')) {
                continue;
            }
            try {
                $description = new PluginDescription(Yaml::parse((string) file_get_contents($root . '/plugin.yml')));
            } catch (\Throwable $error) {
                $this->game->getLogger()->error(sprintf('%s: %s', basename($path), $error->getMessage()));
                continue;
            }
            if (isset($found[$description->getName()])) {
                $this->game->getLogger()->error(sprintf('two plugins are named %s', $description->getName()));
                continue;
            }
            $found[$description->getName()] = [$description, $root];
        }

        $loaded = [];
        $visiting = [];
        $load = function (string $name) use (&$load, &$found, &$loaded, &$visiting): bool {
            if (isset($this->plugins[$name])) {
                return true;
            }
            if (!isset($found[$name]) || isset($visiting[$name])) {
                return false;
            }
            [$description, $root] = $found[$name];
            $visiting[$name] = true;
            foreach ($description->getDepend() as $dependency) {
                if (!$load($dependency)) {
                    $this->game->getLogger()->error(sprintf('%s needs %s, which could not be loaded', $name, $dependency));
                    unset($found[$name]);
                    return false;
                }
            }
            foreach ($description->getSoftDepend() as $dependency) {
                $load($dependency);
            }
            unset($found[$name]);
            $plugin = $this->loadPlugin($description, $root);
            if ($plugin !== null) {
                $loaded[] = $plugin;
            }
            return $plugin !== null;
        };
        foreach (array_keys($found) as $name) {
            $load($name);
        }
        return $loaded;
    }

    public function enablePlugin(Plugin $plugin): void {
        if ($plugin->isEnabled()) {
            return;
        }
        $this->game->getLogger()->info('enabling ' . $plugin->getDescription()->getFullName());
        foreach ($plugin->getDescription()->getCommands() as $name => $details) {
            $this->game->getCommandMap()->register(new Command($name, $plugin, $plugin->onCommand(...),
                $details['description'], $details['usage'], $details['aliases']));
        }
        try {
            $plugin->setEnabled(true);
        } catch (\Throwable $error) {
            $plugin->getLogger()->logException($error);
            $this->disablePlugin($plugin);
        }
    }

    public function disablePlugin(Plugin $plugin): void {
        $this->unregisterPlugin($plugin);
        $this->game->getCommandMap()->unregisterPlugin($plugin);
        $plugin->getScheduler()->cancelAllTasks();
        Hook::removeAll($plugin);
        if (!$plugin->isEnabled()) {
            return;
        }
        $this->game->getLogger()->info('disabling ' . $plugin->getDescription()->getFullName());
        try {
            $plugin->setEnabled(false);
        } catch (\Throwable $error) {
            $plugin->getLogger()->logException($error);
        }
    }

    /**
     * disables the plugin and forgets it; its classes stay loaded, php can't unload them
     */
    public function unloadPlugin(Plugin $plugin): void {
        $this->disablePlugin($plugin);
        unset($this->plugins[$plugin->getName()]);
        $this->game->removeScheduler($plugin);
        $this->game->getLogger()->info('unloaded ' . $plugin->getDescription()->getFullName());
    }

    /**
     * every public method of the listener that takes one event becomes a handler
     */
    public function registerEvents(Listener $listener, Plugin $plugin): void {
        $class = new \ReflectionClass($listener);
        foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || $method->getDeclaringClass()->isInterface()) {
                continue;
            }
            $event = self::handledEvent($method);
            if ($event === null) {
                continue;
            }
            $tags = self::tags((string) $method->getDocComment());
            if (isset($tags['notHandler'])) {
                continue;
            }
            $priority = isset($tags['priority']) ? EventPriority::fromName($tags['priority']) : EventPriority::NORMAL;
            $this->addHandler($event, new RegisteredListener($method->getClosure($listener), $priority, $plugin,
                isset($tags['handleCancelled']), $listener));
        }
    }

    /**
     * removes every handler registerEvents() made from this listener
     */
    public function unregisterEvents(Listener $listener): void {
        $this->removeHandlers(static fn(RegisteredListener $handler): bool => $handler->listener === $listener);
    }

    /**
     * @param class-string<Event> $event
     * @param \Closure(Event): void $handler
     */
    public function registerEvent(string $event, \Closure $handler, int $priority, Plugin $plugin, bool $handleCancelled = false): void {
        if (!is_subclass_of($event, Event::class)) {
            throw new PluginException("$event is not an event");
        }
        $this->addHandler($event, new RegisteredListener($handler, $priority, $plugin, $handleCancelled));
    }

    /**
     * a handler would run for the event: one registered for its class or a parent
     *
     * @param class-string<Event> $event
     */
    public function hasHandlers(string $event): bool {
        return ($this->resolved[$event] ??= $this->resolve($event)) !== [];
    }

    /**
     * runs the handlers of the event's class and of every parent class, by priority
     */
    public function callEvent(Event $event): void {
        foreach ($this->resolved[$event::class] ??= $this->resolve($event::class) as $handler) {
            if (!$handler->plugin->isEnabled()) {
                continue;
            }
            if ($event instanceof Cancellable && $event->isCancelled() && !$handler->handleCancelled) {
                continue;
            }
            try {
                ($handler->handler)($event);
            } catch (\Throwable $error) {
                $handler->plugin->getLogger()->error(sprintf('could not handle %s', $event->getEventName()));
                $handler->plugin->getLogger()->logException($error);
            }
        }
    }

    private function loadPlugin(PluginDescription $description, string $root): ?Plugin {
        $logger = $this->game->getLogger();
        if (!self::isApiCompatible($description->getCompatibleApis())) {
            $logger->error(sprintf('%s needs API %s, Mammoth has %s', $description->getFullName(),
                implode(', ', $description->getCompatibleApis()), Game::API_VERSION));
            return null;
        }
        self::registerAutoloader($root . '/src', $description->getSrcNamespacePrefix());

        $main = $description->getMain();
        try {
            if (!class_exists($main)) {
                throw new PluginException("main class $main was not found");
            }
            if (!is_subclass_of($main, PluginBase::class)) {
                throw new PluginException("main class $main does not extend " . PluginBase::class);
            }
            $dataFolder = $this->game->getHome() . '/plugin_data/' . $description->getName();
            $plugin = new $main($this->game, $description, $dataFolder, $root);
        } catch (\Throwable $error) {
            $logger->error(sprintf('could not load %s', $description->getFullName()));
            $logger->logException($error);
            return null;
        }
        $this->plugins[$description->getName()] = $plugin;
        return $plugin;
    }

    private function unregisterPlugin(Plugin $plugin): void {
        $this->removeHandlers(static fn(RegisteredListener $handler): bool => $handler->plugin === $plugin);
    }

    /**
     * @param class-string<Event> $event
     */
    private function addHandler(string $event, RegisteredListener $handler): void {
        if (!$handler->plugin->isEnabled()) {
            throw new PluginException(sprintf('%s registered a handler while disabled', $handler->plugin->getName()));
        }
        $id = array_search($event, NativeEvent::CLASSES, true);
        if ($id !== false && !native\available($id)) {
            $this->game->getLogger()->warning(sprintf('%s listens to %s, which this game version doesn\'t support',
                $handler->plugin->getName(), (new \ReflectionClass($event))->getShortName()));
        }
        $this->handlers[$event][] = $handler;
        $this->resolved = [];
        $this->updateNativeEvents();
    }

    /**
     * @param \Closure(RegisteredListener): bool $matches
     */
    private function removeHandlers(\Closure $matches): void {
        foreach ($this->handlers as $event => $handlers) {
            $this->handlers[$event] = array_values(array_filter($handlers,
                static fn(RegisteredListener $handler): bool => !$matches($handler)));
        }
        $this->resolved = [];
        $this->updateNativeEvents();
    }

    /**
     * @param class-string<Event> $class
     * @return RegisteredListener[]
     */
    private function resolve(string $class): array {
        $handlers = [];
        for ($current = $class; $current !== false; $current = get_parent_class($current)) {
            array_push($handlers, ...($this->handlers[$current] ?? []));
        }
        // stable: same priority keeps registration order
        usort($handlers, static fn(RegisteredListener $a, RegisteredListener $b): int => $a->priority <=> $b->priority);
        return $handlers;
    }

    /**
     * the loader skips an event, and builds nothing, while no handler would run for it
     */
    private function updateNativeEvents(): void {
        foreach (NativeEvent::CLASSES as $id => $class) {
            $listening = false;
            for ($current = $class; $current !== false && !$listening; $current = get_parent_class($current)) {
                $listening = !empty($this->handlers[$current]);
            }
            native\listen($id, $listening);
        }
        // the watched events ride on the tick
        native\listen(NativeEvent::RESOURCE_PACK_PACKET, $this->game->wantsResourcePackEvents());
        $this->game->refreshTicking();
    }

    /**
     * the first parameter's class, when the method takes exactly one event
     *
     * @return class-string<Event>|null
     */
    private static function handledEvent(\ReflectionMethod $method): ?string {
        if ($method->getNumberOfParameters() !== 1) {
            return null;
        }
        $type = $method->getParameters()[0]->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return null;
        }
        $class = $type->getName();
        return is_subclass_of($class, Event::class) ? $class : null;
    }

    /**
     * @return array<string, string> docblock tags like @priority HIGH
     */
    private static function tags(string $docComment): array {
        preg_match_all('/@([A-Za-z]+)[ \t]*([^\s*]*)/', $docComment, $matches, PREG_SET_ORDER);
        $tags = [];
        foreach ($matches as $match) {
            $tags[$match[1]] = $match[2];
        }
        return $tags;
    }

    /**
     * same major version, and no newer minor than ours
     *
     * @param string[] $apis
     */
    private static function isApiCompatible(array $apis): bool {
        [$major, $minor] = array_map('intval', explode('.', Game::API_VERSION));
        foreach ($apis as $api) {
            $parts = array_map('intval', explode('.', $api));
            if ($parts[0] === $major && ($parts[1] ?? 0) <= $minor) {
                return true;
            }
        }
        return false;
    }

    private static function registerAutoloader(string $source, ?string $prefix): void {
        $prefix = $prefix === null || $prefix === '' ? '' : $prefix . '\\';
        spl_autoload_register(static function (string $class) use ($source, $prefix): void {
            if ($prefix !== '' && !str_starts_with($class, $prefix)) {
                return;
            }
            $file = $source . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        });
    }
}
