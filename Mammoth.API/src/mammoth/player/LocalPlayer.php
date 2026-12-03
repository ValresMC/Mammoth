<?php

declare(strict_types=1);

namespace mammoth\player;

use mammoth\entity\Entity;
use mammoth\entity\Effect;
use mammoth\item\Container;
use mammoth\item\Item;
use mammoth\world\HitResult;
use mammoth\world\World;
use mammoth\math\AxisAlignedBB;
use mammoth\math\Vector3;
use mammoth\native;
use mammoth\world\Facing;

/**
 * you, the player this game client plays as; only there while in a world, see Game::getLocalPlayer()
 *
 * what it changes is what your client does: the server checks movement and actions like it does a player's own.
 * reading and moving happen at once; turning and acting wait for the player's next tick, where the game acts itself,
 * and true from them means they are on their way
 */
final class LocalPlayer {

    // same ops as mammoth::api::player::Op in Mammoth.Loader/src/api/Player.hpp
    private const POSITION = 1;
    private const SET_POSITION = 2;
    private const MOTION = 3;
    private const SET_MOTION = 4;
    private const ROTATION = 5;
    private const SET_ROTATION = 6;
    private const ON_GROUND = 7;
    private const JUMP = 8;
    private const SNEAKING = 9;
    private const SPRINTING = 10;
    private const HOLD_SNEAK = 11;
    private const HOLD_SPRINT = 12;
    private const SWING = 13;
    private const HEALTH = 14;
    private const HUNGER = 15;
    private const GAME_TYPE = 16;
    private const NAME = 17;
    private const ATTACK = 18;
    private const USE_ITEM_ON = 19;
    private const USE_ITEM = 20;
    private const PLACE_BLOCK = 21;
    private const BREAK_BLOCK = 22;
    private const STOP_BREAKING = 23;
    private const SELECTED_SLOT = 24;
    private const NEARBY_ENTITIES = 26;
    private const SET_REACH = 27;
    private const REACH = 28;
    private const INVENTORY = 36;
    private const HOTBAR_SIZE = 9;
    // what each item takes in INVENTORY's result before its enchantments; an empty slot takes one null
    private const ITEM_FIELDS = 7;
    private const RUN_COMMAND = 38;
    private const CHAT = 39;
    private const SELECT_SLOT = 40;
    private const DROP_ITEM = 41;
    private const HIT = 43;
    private const EFFECTS = 50;
    private const ARMOR = 51;
    private const CONTAINER_SCREEN = 52;
    private const MOVE_KEYS = 57;
    private const HOLD_MOVE = 58;
    private const SET_LOCAL_EFFECT = 65;
    private const DESTROY_BLOCK = 66;
    // what each entity takes in NEARBY_ENTITIES' result
    private const ENTITY_FIELDS = 23;

    // from the feet, standing
    private const EYE_HEIGHT = 1.62;

    private ?World $world = null;

    /**
     * shows up in your own chat only, the server never sees it
     */
    public function sendMessage(string $message): void {
        native\send_message($message);
    }

    /**
     * sends raw packet bytes to the server, header varint first; DataPacketSendEvent doesn't see them
     * false while the game has sent nothing to a server yet
     */
    public function sendDataPacket(string $buffer): bool {
        return native\send_packet($buffer);
    }

    /**
     * your gamertag, as the name above your head shows it
     */
    public function getName(): string {
        return (string) (self::call(self::NAME)[0] ?? '');
    }

    /**
     * feet position
     */
    public function getPosition(): Vector3 {
        return self::vector(self::call(self::POSITION));
    }

    /**
     * moves you there at once, like a teleport the client makes; a server may pull you back
     */
    public function teleport(Vector3 $feet): bool {
        return self::done(self::call(self::SET_POSITION, [$feet->x, $feet->y, $feet->z]));
    }

    /**
     * blocks per tick
     */
    public function getMotion(): Vector3 {
        return self::vector(self::call(self::MOTION));
    }

    public function setMotion(Vector3 $motion): bool {
        return self::done(self::call(self::SET_MOTION, [$motion->x, $motion->y, $motion->z]));
    }

    /**
     * degrees, -90 looking straight up to 90 straight down
     */
    public function getPitch(): float {
        return (float) (self::call(self::ROTATION)[0] ?? 0.0);
    }

    /**
     * degrees, 0 facing south, 90 west
     */
    public function getYaw(): float {
        return (float) (self::call(self::ROTATION)[1] ?? 0.0);
    }

    /**
     * turns your camera and head on the next tick
     */
    public function setRotation(float $yaw, float $pitch): bool {
        return self::done(self::call(self::SET_ROTATION, [$pitch, $yaw]));
    }

    /**
     * turns so your eyes look at the point
     */
    public function lookAt(Vector3 $target): bool {
        $feet = $this->getPosition();
        $x = $target->x - $feet->x;
        $y = $target->y - ($feet->y + self::EYE_HEIGHT);
        $z = $target->z - $feet->z;
        $yaw = rad2deg(atan2(-$x, $z));
        $pitch = rad2deg(-atan2($y, sqrt($x * $x + $z * $z)));
        return $this->setRotation($yaw, $pitch);
    }

    public function isOnGround(): bool {
        return (bool) (self::call(self::ON_GROUND)[0] ?? false);
    }

    /**
     * jumps like the jump key does; false in the air
     */
    public function jump(): bool {
        return (bool) (self::call(self::JUMP)[0] ?? false);
    }

    public function isSneaking(): bool {
        return (bool) (self::call(self::SNEAKING)[0] ?? false);
    }

    public function isSprinting(): bool {
        return (bool) (self::call(self::SPRINTING)[0] ?? false);
    }

    /**
     * holds the sneak key down, or up, until called again; null gives it back to the keyboard
     */
    public function setSneaking(?bool $sneaking): void {
        self::call(self::HOLD_SNEAK, [$sneaking]);
    }

    /**
     * holds the sprint key down, or up, until called again; null gives it back to the keyboard
     */
    public function setSprinting(?bool $sprinting): void {
        self::call(self::HOLD_SPRINT, [$sprinting]);
    }

    /**
     * the movement keys down this update, the keyboard's and the held ones alike
     *
     * @return list<MoveKey>
     */
    public function getMoveKeys(): array {
        $bits = self::call(self::MOVE_KEYS)[0] ?? 0;
        return array_values(array_filter(MoveKey::cases(), fn(MoveKey $key) => is_int($bits) && ($bits & $key->value) !== 0));
    }

    /**
     * holds a movement key down, or up, until called again; null gives it back to the keyboard.
     * jump is pressed with jump(), it is no key to hold
     */
    public function setMoveKey(MoveKey $key, ?bool $held): void {
        match ($key) {
            MoveKey::SNEAK => $this->setSneaking($held),
            MoveKey::SPRINT => $this->setSprinting($held),
            MoveKey::JUMP => throw new \InvalidArgumentException('jump() jumps, the jump key is not held'),
            default => self::call(self::HOLD_MOVE, [match ($key) {
                MoveKey::FORWARD => 0,
                MoveKey::BACK => 1,
                MoveKey::LEFT => 2,
                MoveKey::RIGHT => 3,
            }, $held]),
        };
    }

    /**
     * swings your arm, which the server sees too, like a click in the air
     */
    public function swingArm(): bool {
        return self::done(self::call(self::SWING));
    }

    public function getHealth(): float {
        return (float) (self::call(self::HEALTH)[0] ?? 0.0);
    }

    public function getMaxHealth(): float {
        return (float) (self::call(self::HEALTH)[1] ?? 0.0);
    }

    /**
     * the hunger bar, 0 to 20
     */
    public function getFood(): float {
        return (float) (self::call(self::HUNGER)[0] ?? 0.0);
    }

    public function getMaxFood(): float {
        return (float) (self::call(self::HUNGER)[1] ?? 0.0);
    }

    /**
     * null while the client couldn't read it
     */
    public function getGamemode(): ?GameMode {
        $type = self::call(self::GAME_TYPE)[0] ?? null;
        return is_int($type) ? GameMode::tryFrom($type) : null;
    }

    /**
     * every slot: 0 to 8 the hotbar, 9 to 35 the inventory above it; null for an empty slot
     *
     * @return array<int, Item|null>
     */
    public function getInventory(): array {
        $values = self::call(self::INVENTORY);
        $at = 0;
        return self::items($values, $at, count($values));
    }

    /**
     * what you wear: 0 the helmet, 1 the chestplate, 2 the leggings, 3 the boots; null for an empty slot
     *
     * @return array<int, Item|null>
     */
    public function getArmorInventory(): array {
        $values = self::call(self::ARMOR);
        $at = 0;
        return self::items($values, $at, count($values));
    }

    /**
     * the container screen open over the world, a chest's or your inventory's; null while none is
     */
    public function getOpenContainer(): ?Container {
        $values = self::call(self::CONTAINER_SCREEN);
        if (($values[0] ?? false) !== true) {
            return null;
        }
        $block = $values[1] === null ? null : new Vector3((int) $values[1], (int) $values[2], (int) $values[3]);
        $collections = [];
        for ($at = 4; $at < count($values);) {
            $name = (string) $values[$at];
            $size = (int) $values[$at + 1];
            $at += 2;
            $collections[$name] = self::items($values, $at, $size);
        }
        return new Container($collections, $block);
    }

    /**
     * the effects on you
     *
     * @return list<Effect>
     */
    public function getEffects(): array {
        $values = self::call(self::EFFECTS);
        $effects = [];
        for ($at = 0; $at + 3 <= count($values); $at += 3) {
            $effects[] = new Effect((int) $values[$at], (int) $values[$at + 1], (int) $values[$at + 2]);
        }
        return $effects;
    }

    public function getEffect(int $id): ?Effect {
        foreach ($this->getEffects() as $effect) {
            if ($effect->getId() === $id) {
                return $effect;
            }
        }
        return null;
    }

    /**
     * applies an effect in this client only, for the given number of ticks
     * level zero removes it
     */
    public function setLocalEffect(int $id, int $level, int $duration = 2147483647): bool {
        return self::done(self::call(self::SET_LOCAL_EFFECT, [$id, $level, $level === 0 ? 0 : $duration]));
    }

    /**
     * items written one after the other, each its fields then its enchantments, or a null for an empty slot;
     * $count slots, or up to the end when there are fewer
     *
     * @param list<int|float|string|bool|null> $values
     * @return array<int, Item|null>
     */
    private static function items(array $values, int &$at, int $count): array {
        $slots = [];
        while (count($slots) < $count && $at < count($values)) {
            if ($values[$at] === null) {
                $slots[] = null;
                $at++;
                continue;
            }
            [$name, $amount, $meta, $damage, $max, $block, $enchanted] = array_slice($values, $at, self::ITEM_FIELDS);
            $at += self::ITEM_FIELDS;
            $enchantments = [];
            for ($left = (int) $enchanted; $left > 0; $left--, $at += 2) {
                $enchantments[(int) $values[$at]] = (int) $values[$at + 1];
            }
            $slots[] = new Item((string) $name, (int) $amount, (int) $meta, (int) $damage, (int) $max, (bool) $block,
                $enchantments);
        }
        return $slots;
    }

    /**
     * the stack in your hand, null when it's empty
     */
    public function getHeldItem(): ?Item {
        $slot = $this->getHeldItemIndex();
        return $slot >= 0 && $slot < self::HOTBAR_SIZE ? $this->getInventory()[$slot] ?? null : null;
    }

    /**
     * holds another hotbar slot, 0 to 8, and tells the server like scrolling to it; on the next tick
     */
    public function setHeldItemIndex(int $slot): bool {
        if ($slot < 0 || $slot >= self::HOTBAR_SIZE) {
            return false;
        }
        self::call(self::SELECT_SLOT, [$slot]);
        return true;
    }

    /**
     * drops one of the held stack, like the drop key; on the next tick
     */
    public function dropItem(): void {
        self::call(self::DROP_ITEM);
    }

    /**
     * says it in the chat, to the server, as if you typed it; a line starting with / runs as a command.
     * false until you sent one line of your own on this server: the packet it went out as is the one reused, since
     * the chat packet changes with every version
     */
    public function chat(string $message): bool {
        if (str_starts_with($message, '/')) {
            return $this->runCommand($message);
        }
        return (bool) (self::call(self::CHAT, [$message])[0] ?? false);
    }

    /**
     * runs a command the way the chat box does, the / is optional: /gamemode 1, /tp ~ ~10 ~
     */
    public function runCommand(string $command): bool {
        $line = str_starts_with($command, '/') ? $command : '/' . $command;
        return (bool) (self::call(self::RUN_COMMAND, [$line])[0] ?? false);
    }

    public function getWorld(): World {
        return $this->world ??= new World();
    }

    /**
     * what your crosshair is on; null when the client couldn't read it
     */
    public function getTargetBlock(): ?HitResult {
        $values = self::call(self::HIT);
        if (count($values) < 8) {
            return null;
        }
        [$type, $face, $x, $y, $z, $px, $py, $pz] = $values;
        return new HitResult((int) $type, (int) $face, new Vector3($x, $y, $z), new Vector3($px, $py, $pz));
    }

    /**
     * the nearest entity your line of sight goes through, within the range; its hitbox is what counts
     */
    public function getTargetEntity(float $range = 6.0): ?Entity {
        $feet = $this->getPosition();
        $eye = new Vector3($feet->x, $feet->y + self::EYE_HEIGHT, $feet->z);
        $pitch = deg2rad($this->getPitch());
        $yaw = deg2rad($this->getYaw());
        $direction = new Vector3(-sin($yaw) * cos($pitch), -sin($pitch), cos($yaw) * cos($pitch));
        $best = null;
        $nearest = INF;
        foreach ($this->getNearbyEntities($range + 2.0) as $entity) {
            $box = $entity->getBoundingBox();
            $distance = $box === null ? null : self::rayHits($eye, $direction, $box);
            if ($distance !== null && $distance <= $range && $distance < $nearest) {
                $nearest = $distance;
                $best = $entity;
            }
        }
        return $best;
    }

    /**
     * how far along the ray it enters the box, the slab method; null when it misses
     */
    private static function rayHits(Vector3 $from, Vector3 $direction, AxisAlignedBB $box): ?float {
        $enter = 0.0;
        $leave = INF;
        foreach ([['x', 'minX', 'maxX'], ['y', 'minY', 'maxY'], ['z', 'minZ', 'maxZ']] as [$axis, $min, $max]) {
            $origin = $from->$axis;
            $step = $direction->$axis;
            if (abs($step) < 1e-9) {
                if ($origin < $box->$min || $origin > $box->$max) {
                    return null;
                }
                continue;
            }
            $a = ($box->$min - $origin) / $step;
            $b = ($box->$max - $origin) / $step;
            $enter = max($enter, min($a, $b));
            $leave = min($leave, max($a, $b));
        }
        return $enter <= $leave ? $enter : null;
    }

    /**
     * the hotbar slot in hand, 0 to 8
     */
    public function getHeldItemIndex(): int {
        return (int) (self::call(self::SELECTED_SLOT)[0] ?? -1);
    }

    /**
     * every entity your client knows within the radius, in blocks from your feet, nearest first; you aren't in it
     *
     * @return list<Entity>
     */
    public function getNearbyEntities(float $radius = 16.0): array {
        $values = self::call(self::NEARBY_ENTITIES, [$radius]);
        $entities = [];
        for ($at = 0; $at + self::ENTITY_FIELDS <= count($values); $at += self::ENTITY_FIELDS) {
            [$type, $runtimeId, $x, $y, $z, $nameTag, $address, $health, $maxHealth, $minX, $minY, $minZ, $maxX,
                $maxY, $maxZ, $motionX, $motionY, $motionZ, $pitch, $yaw, $onGround, $sneaking, $sprinting] =
                array_slice($values, $at, self::ENTITY_FIELDS);
            $entities[] = new Entity(
                (string) $type,
                $runtimeId === -1 ? null : (int) $runtimeId,
                new Vector3((float) $x, (float) $y, (float) $z),
                (int) $address,
                (string) $nameTag,
                $health,
                $maxHealth,
                $minX === null ? null : new AxisAlignedBB($minX, $minY, $minZ, $maxX, $maxY, $maxZ),
                $motionX === null ? null : new Vector3($motionX, $motionY, $motionZ),
                $pitch,
                $yaw,
                (bool) $onGround,
                (bool) $sneaking,
                (bool) $sprinting,
            );
        }
        return $entities;
    }

    /**
     * the nearest entity of that type within the radius, like minecraft:zombie; null when there's none
     */
    public function getNearestEntity(string $type, float $radius = 16.0): ?Entity {
        foreach ($this->getNearbyEntities($radius) as $entity) {
            if ($entity->getType() === $type) {
                return $entity;
            }
        }
        return null;
    }

    /**
     * how far you hit entities, in blocks; null gives back the game's, 3 in survival and 7 in creative.
     * a server checks it too, so past its own limit hits are thrown away. false when the game's code moved
     */
    public function setReach(?float $blocks): bool {
        return (bool) (self::call(self::SET_REACH, [$blocks !== null, $blocks ?? 0.0])[0] ?? false);
    }

    /**
     * the reach setReach() gave, null while it's the game's
     */
    public function getReach(): ?float {
        $reach = self::call(self::REACH)[0] ?? null;
        return is_float($reach) ? $reach : null;
    }

    /**
     * hits the entity like a left click, through the game's own reach and cooldown checks
     * false when the entity is gone or the hit didn't land
     */
    public function attack(Entity $entity): bool {
        $address = $entity->getAddress();
        $runtimeId = $entity->getRuntimeId();
        if ($address === null || $runtimeId === null) {
            return false;
        }
        return (bool) (self::call(self::ATTACK, [$address, $runtimeId])[0] ?? false);
    }

    /**
     * a right click on the block's face: opens a chest, flips a lever, places the held block against it
     *
     * @param int $face one of the Facing constants
     */
    public function useItemOn(Vector3 $block, int $face = Facing::UP): bool {
        return (bool) (self::call(self::USE_ITEM_ON, [...self::cell($block), $face])[0] ?? false);
    }

    /**
     * a right click in the air with the held item: eats, throws, draws a bow
     */
    public function useItem(): bool {
        return (bool) (self::call(self::USE_ITEM)[0] ?? false);
    }

    /**
     * puts the held block in that cell, against the first solid block next to it
     */
    public function placeBlock(Vector3 $position): bool {
        return (bool) (self::call(self::PLACE_BLOCK, self::cell($position))[0] ?? false);
    }

    /**
     * breaks the block like holding attack on it: at once in creative, over the next ticks otherwise
     *
     * @param int $face one of the Facing constants, the side you hit
     */
    public function breakBlock(Vector3 $block, int $face = Facing::UP): bool {
        return (bool) (self::call(self::BREAK_BLOCK, [...self::cell($block), $face])[0] ?? false);
    }

    /**
     * asks the game to finish a block break on its next player update; the server can reject it
     */
    public function destroyBlock(Vector3 $block, int $face = Facing::UP): bool {
        return (bool) (self::call(self::DESTROY_BLOCK, [...self::cell($block), $face])[0] ?? false);
    }

    /**
     * lets go of the block breakBlock() is still breaking
     */
    public function stopBreaking(): void {
        self::call(self::STOP_BREAKING);
    }

    /**
     * @param list<int|float|string|bool|null> $arguments
     * @return list<int|float|string|bool|null> empty or [null] when the game's state couldn't be read
     */
    private static function call(int $op, array $arguments = []): array {
        return native\player($op, $arguments);
    }

    /**
     * @param list<int|float|string|bool|null> $result
     */
    private static function done(array $result): bool {
        return $result === [] || $result[0] !== null;
    }

    /**
     * @param list<int|float|string|bool|null> $result
     */
    private static function vector(array $result): Vector3 {
        return new Vector3((float) ($result[0] ?? 0.0), (float) ($result[1] ?? 0.0), (float) ($result[2] ?? 0.0));
    }

    /**
     * @return array{int, int, int}
     */
    private static function cell(Vector3 $position): array {
        return [(int) floor($position->x), (int) floor($position->y), (int) floor($position->z)];
    }
}
