#include "game/Player.hpp"

#include "game/Entity.hpp"
#include "game/Image.hpp"
#include "game/Memory.hpp"
#include "game/Offsets.hpp"
#include "game/Tick.hpp"
#include "game/abi/String.hpp"

#include <algorithm>
#include <cmath>
#include <functional>
#include <cstddef>
#include <string_view>
#include <utility>
#include <vector>

namespace mammoth::game::player {
namespace {

constexpr std::uint32_t kStateVector = entity::type_hash("StateVectorComponent");
constexpr std::uint32_t kShape = entity::type_hash("AABBShapeComponent");
constexpr std::uint32_t kRotation = entity::type_hash("ActorRotationComponent");
constexpr std::uint32_t kHeadRotation = entity::type_hash("ActorHeadRotationComponent");
constexpr std::uint32_t kOnGround = entity::type_hash("OnGroundFlagComponent");
constexpr std::uint32_t kFlags = entity::type_hash("ActorDataFlagComponent");
constexpr std::uint32_t kMoveInput = entity::type_hash("MoveInputComponent");
constexpr std::uint32_t kGameType = entity::type_hash("ActorGameTypeComponent");
constexpr std::uint32_t kAttributes = entity::type_hash("AttributesComponent");
constexpr std::uint32_t kDimensionType = entity::type_hash("DimensionTypeComponent");
constexpr std::uint32_t kMobEffects = entity::type_hash("MobEffectsComponent");

// StateVectorComponent: {position, previous position, delta}, three floats each
constexpr std::uintptr_t kPrevious = 12;
constexpr std::uintptr_t kDelta = 24;
// AABBShapeComponent: {min xyz, max xyz, width, height}
constexpr std::uintptr_t kShapeMax = 12;
// ActorRotationComponent: {pitch, yaw, previous pitch, previous yaw}
constexpr std::uintptr_t kRotationPrevious = 8;
// how long the jump key stays down; one update can fall between two input reads
constexpr int kJumpUpdates = 2;
// a block that resists longer than this many updates isn't being broken by hand
constexpr int kMaxBreakingUpdates = 20 * 60;
constexpr std::size_t kMaxNameLength = 64;
// a player has about twenty
constexpr std::size_t kMaxAttributes = 64;

// faces in the game's order: down, up, north, south, west, east
constexpr int kDirections[6][3] = {{0, -1, 0}, {0, 1, 0}, {0, 0, -1}, {0, 0, 1}, {-1, 0, 0}, {1, 0, 0}};

struct Breaking {
    bool active = false;
    world::BlockPosition position{};
    int face = 0;
    int updates = 0;
};

Breaking breaking;
// the player's region as its last update had it
std::uintptr_t region = 0;
// what waits for the player's update
std::vector<std::function<void(std::uintptr_t player)>> actions;
std::optional<std::array<float, 2>> wanted_rotation;
int jump_updates = 0;
std::optional<bool> held_sneak;
std::optional<bool> held_sprint;
// a key handed back while held down is let go once, then the keyboard owns it again
bool release_sneak = false;
bool release_sprint = false;
// forward, back, left, right: held like sprint, pressed on every update while held
std::array<std::optional<bool>, 4> held_moves;
std::array<bool, 4> release_moves{};

std::optional<std::uintptr_t> find(std::uintptr_t player, std::uint32_t hash, int size) {
    return size > 0 ? entity::component(player, hash, static_cast<std::size_t>(size)) : std::nullopt;
}

template <std::size_t N>
std::optional<std::array<float, N>> floats(std::optional<std::uintptr_t> address) {
    return address ? memory::read<std::array<float, N>>(*address) : std::nullopt;
}

// the function in a vtable slot, only when it points into the game's code
std::optional<std::uintptr_t> virtual_function(std::uintptr_t object, std::uintptr_t slot) {
    if (object == 0 || slot == 0) {
        return std::nullopt;
    }
    const auto vtable = memory::read<std::uintptr_t>(object);
    const auto function = vtable ? memory::read<std::uintptr_t>(*vtable + slot) : std::nullopt;
    if (!function || !Image::current().contains_code(*function)) {
        return std::nullopt;
    }
    return function;
}

// the player's GameMode, checked to belong to it
std::uintptr_t game_mode(std::uintptr_t player) {
    const auto field = offsets::get().Player.GameMode;
    const auto mode = field != 0 ? memory::read<std::uintptr_t>(player + field) : std::nullopt;
    if (!mode || *mode == 0 || memory::read<std::uintptr_t>(*mode + offsets::get().GameMode.Owner) != player) {
        return 0;
    }
    return *mode;
}

bool flag(std::uintptr_t player, int bit) {
    const auto flags = find(player, kFlags, offsets::get().Components.FlagsSize);
    const auto bits = flags && bit >= 0 ? memory::read<std::uint8_t>(*flags + static_cast<std::uintptr_t>(bit / 8))
                                        : std::nullopt;
    return bits && (*bits & (1U << (bit % 8))) != 0;
}

void press(std::uintptr_t player, std::uint32_t bits, bool down) {
    const auto input = find(player, kMoveInput, offsets::get().Components.MoveInputSize);
    const std::uintptr_t state = input ? *input + offsets::get().MoveInput.RawState : 0;
    const auto raw = memory::read<std::uint32_t>(state);
    if (bits == 0 || !raw) {
        return;
    }
    const std::uint32_t wanted = down ? *raw | bits : *raw & ~bits;
    if (wanted != *raw) {
        memory::write(state, wanted);
    }
}

// by name: the ids are handed out at startup, the names stay
std::optional<Attribute> attribute(std::uintptr_t player, std::string_view name) {
    const auto& layout = offsets::get().Attributes;
    const auto map = find(player, kAttributes, offsets::get().Components.AttributesSize);
    if (!map || layout.Stride == 0) {
        return std::nullopt;
    }
    // a sorted vector of ids, then the instances in the same order
    const auto ids = memory::read<std::uintptr_t>(*map);
    const auto ids_end = memory::read<std::uintptr_t>(*map + sizeof(std::uintptr_t));
    const auto instances = memory::read<std::uintptr_t>(*map + layout.Instances);
    if (!ids || !ids_end || !instances || *ids_end < *ids) {
        return std::nullopt;
    }
    const std::size_t count = std::min<std::size_t>((*ids_end - *ids) / sizeof(std::uint32_t), kMaxAttributes);
    for (std::size_t index = 0; index < count; ++index) {
        const std::uintptr_t instance = *instances + index * static_cast<std::uintptr_t>(layout.Stride);
        const auto definition = memory::read<std::uintptr_t>(instance + layout.Definition);
        if (!definition || abi::read_string(*definition + layout.Name, kMaxNameLength) != name) {
            continue;
        }
        const auto current = memory::read<float>(instance + layout.Current);
        const auto max = memory::read<float>(instance + layout.Max);
        if (!current || !max) {
            return std::nullopt;
        }
        return Attribute{*current, *max};
    }
    return std::nullopt;
}

// the selected hotbar stack, through the inventory container's getItem
std::uintptr_t selected_stack(std::uintptr_t player) {
    const auto& layout = offsets::get().Inventory;
    const auto inventory = layout.PlayerInventory != 0 ? memory::read<std::uintptr_t>(player + layout.PlayerInventory)
                                                       : std::nullopt;
    const auto slot = inventory ? memory::read<std::int32_t>(*inventory + layout.SelectedSlot) : std::nullopt;
    const auto container = inventory ? memory::read<std::uintptr_t>(*inventory + layout.Container) : std::nullopt;
    const auto get_item = container ? virtual_function(*container, layout.GetItem) : std::nullopt;
    if (!slot || !get_item) {
        return 0;
    }
    using GetItem = std::uintptr_t (*)(std::uintptr_t container, int slot);
    return reinterpret_cast<GetItem>(*get_item)(*container, *slot);
}

bool solid(std::uintptr_t player, const world::BlockPosition& position) {
    const std::string block = world::block_name(player, position);
    return !block.empty() && block != "minecraft:air" && block.find("water") == std::string::npos &&
           block.find("lava") == std::string::npos;
}

// update only: the arm swing a click makes, animation and packet
void swing_now(std::uintptr_t player) {
    // the source and flag go into the packet the server reads: an unknown source gets the player kicked
    if (const auto function = virtual_function(player, offsets::get().Player.Swing)) {
        using Swing = bool (*)(std::uintptr_t player, std::uint8_t source, std::uint8_t flag);
        reinterpret_cast<Swing>(*function)(player, static_cast<std::uint8_t>(offsets::get().Player.SwingSource), 0);
    }
}

// update only: a right click on the face
void build(std::uintptr_t player, const world::BlockPosition& position, int face) {
    const std::uintptr_t mode = game_mode(player);
    const auto function = virtual_function(mode, offsets::get().GameMode.BuildBlockSlot);
    if (!function) {
        return;
    }
    using BuildBlock = bool (*)(std::uintptr_t mode, const world::BlockPosition* position, std::uint8_t face,
                                bool, bool);
    reinterpret_cast<BuildBlock>(*function)(mode, &position, static_cast<std::uint8_t>(face), false, true);
}

// update only: lets go of the block being broken
void stop(std::uintptr_t player) {
    if (!breaking.active) {
        return;
    }
    breaking.active = false;
    const std::uintptr_t mode = game_mode(player);
    if (const auto function = virtual_function(mode, offsets::get().GameMode.StopDestroySlot)) {
        reinterpret_cast<void (*)(std::uintptr_t)>(*function)(mode);
    }
}

}

std::optional<std::array<float, 3>> position(std::uintptr_t player) {
    const auto state = floats<3>(find(player, kStateVector, offsets::get().Components.StateVectorSize));
    const auto shape = floats<8>(find(player, kShape, offsets::get().Components.ShapeSize));
    if (!state || !shape) {
        return std::nullopt;
    }
    return std::array<float, 3>{(*state)[0], (*shape)[1], (*state)[2]};
}

bool set_position(std::uintptr_t player, const std::array<float, 3>& feet) {
    const auto state = find(player, kStateVector, offsets::get().Components.StateVectorSize);
    const auto shape = find(player, kShape, offsets::get().Components.ShapeSize);
    const auto current = position(player);
    const auto vectors = floats<9>(state);
    const auto box = floats<8>(shape);
    if (!current || !vectors || !box) {
        return false;
    }
    // the box and the position move together; the previous position too, so the frame doesn't smear between them
    std::array<float, 9> moved = *vectors;
    std::array<float, 8> boxed = *box;
    for (std::size_t axis = 0; axis < 3; ++axis) {
        const float delta = feet[axis] - (*current)[axis];
        moved[axis] += delta;
        moved[3 + axis] += delta;
        boxed[axis] += delta;
        boxed[3 + axis] += delta;
    }
    return memory::write(*state, moved) && memory::write(*shape, boxed);
}

std::optional<std::array<float, 3>> motion(std::uintptr_t player) {
    const auto state = find(player, kStateVector, offsets::get().Components.StateVectorSize);
    return state ? memory::read<std::array<float, 3>>(*state + kDelta) : std::nullopt;
}

bool set_motion(std::uintptr_t player, const std::array<float, 3>& value) {
    const auto state = find(player, kStateVector, offsets::get().Components.StateVectorSize);
    return state && memory::write(*state + kDelta, value);
}

std::optional<std::array<float, 2>> rotation(std::uintptr_t player) {
    return floats<2>(find(player, kRotation, offsets::get().Components.RotationSize));
}

void set_rotation(const std::array<float, 2>& value) {
    wanted_rotation = std::array<float, 2>{std::clamp(value[0], -90.0F, 90.0F), value[1]};
}

bool on_ground(std::uintptr_t player) {
    return entity::has_component(player, kOnGround);
}

bool jump(std::uintptr_t player) {
    if (!on_ground(player)) {
        return false;
    }
    // the jump key, pressed for a couple of updates: the game's own jump, boosts and all
    jump_updates = kJumpUpdates;
    return true;
}

std::uint32_t move_keys(std::uintptr_t player) {
    const auto& input = offsets::get().MoveInput;
    const auto component = find(player, kMoveInput, offsets::get().Components.MoveInputSize);
    const auto raw = component ? memory::read<std::uint32_t>(*component + input.RawState) : std::nullopt;
    if (!raw) {
        return 0;
    }
    const auto down = [&](std::int64_t bits) { return bits != 0 && (*raw & static_cast<std::uint32_t>(bits)) != 0; };
    std::uint32_t keys = 0;
    keys |= down(input.ForwardBits) ? std::uint32_t{MoveForward} : 0U;
    keys |= down(input.BackBits) ? std::uint32_t{MoveBack} : 0U;
    keys |= down(input.LeftBits) ? std::uint32_t{MoveLeft} : 0U;
    keys |= down(input.RightBits) ? std::uint32_t{MoveRight} : 0U;
    keys |= down(input.JumpBits) ? std::uint32_t{MoveJump} : 0U;
    keys |= down(input.SneakBits) ? std::uint32_t{MoveSneak} : 0U;
    keys |= down(input.SprintBits) ? std::uint32_t{MoveSprint} : 0U;
    return keys;
}

bool sneaking(std::uintptr_t player) {
    return flag(player, offsets::get().ActorFlags.Sneaking);
}

bool sprinting(std::uintptr_t player) {
    return flag(player, offsets::get().ActorFlags.Sprinting);
}

void hold(Hold key, std::optional<bool> held) {
    if (key != Hold::Sneak && key != Hold::Sprint) {
        const auto index = static_cast<std::size_t>(key) - static_cast<std::size_t>(Hold::Forward);
        if (!held && held_moves[index].value_or(false)) {
            release_moves[index] = true;
        }
        held_moves[index] = held;
        return;
    }
    std::optional<bool>& current = key == Hold::Sneak ? held_sneak : held_sprint;
    if (!held && current.value_or(false)) {
        (key == Hold::Sneak ? release_sneak : release_sprint) = true;
    }
    current = held;
}

void swing() {
    actions.emplace_back(&swing_now);
}

std::optional<Attribute> health(std::uintptr_t player) {
    return attribute(player, "minecraft:health");
}

std::optional<Attribute> hunger(std::uintptr_t player) {
    return attribute(player, "minecraft:player.hunger");
}

std::optional<int> game_type(std::uintptr_t player) {
    const auto found = find(player, kGameType, offsets::get().Components.GameTypeSize);
    const auto type = found ? memory::read<std::int32_t>(*found) : std::nullopt;
    return type ? std::optional<int>(*type) : std::nullopt;
}

std::string name(std::uintptr_t player) {
    return entity::name_tag(player);
}

int selected_slot(std::uintptr_t player) {
    const auto& layout = offsets::get().Inventory;
    const auto inventory = layout.PlayerInventory != 0 ? memory::read<std::uintptr_t>(player + layout.PlayerInventory)
                                                       : std::nullopt;
    const auto slot = inventory ? memory::read<std::int32_t>(*inventory + layout.SelectedSlot) : std::nullopt;
    return slot.value_or(-1);
}

bool attack(std::uintptr_t target, std::uint64_t runtime_id) {
    // the actor behind an old event may be gone, or reused by another entity
    if (entity::runtime_id(target) != runtime_id) {
        return false;
    }
    actions.emplace_back([target, runtime_id](std::uintptr_t player) {
        const std::uintptr_t mode = game_mode(player);
        const auto function = virtual_function(mode, offsets::get().GameMode.AttackSlot);
        auto where = entity::position(target);
        if (!function || !where || entity::runtime_id(target) != runtime_id) {
            return;
        }
        // a click swings the arm on its own, the game mode's attack is only the hit
        swing_now(player);
        using Attack = bool (*)(std::uintptr_t mode, std::uintptr_t target, const float* hit);
        reinterpret_cast<Attack>(*function)(mode, target, where->data());
    });
    return true;
}

bool use_item_on(const world::BlockPosition& position, int face) {
    if (face < 0 || face > 5) {
        return false;
    }
    actions.emplace_back([position, face](std::uintptr_t player) {
        build(player, position, face);
    });
    return true;
}

void use_item() {
    actions.emplace_back([](std::uintptr_t player) {
        const std::uintptr_t mode = game_mode(player);
        const auto function = virtual_function(mode, offsets::get().GameMode.UseItemSlot);
        const std::uintptr_t stack = selected_stack(player);
        if (function && stack != 0) {
            using UseItem = bool (*)(std::uintptr_t mode, std::uintptr_t stack, std::uint8_t flag);
            reinterpret_cast<UseItem>(*function)(mode, stack, 0);
        }
    });
}

void place_block(const world::BlockPosition& position) {
    actions.emplace_back([position](std::uintptr_t player) {
        if (solid(player, position)) {
            return;
        }
        // clicking a neighbour's face puts the block in the cell that face looks at
        for (int face = 0; face < 6; ++face) {
            const world::BlockPosition against{position.x - kDirections[face][0], position.y - kDirections[face][1],
                                               position.z - kDirections[face][2]};
            if (solid(player, against)) {
                build(player, against, face);
                return;
            }
        }
    });
}

bool break_block(const world::BlockPosition& position, int face) {
    if (face < 0 || face > 5) {
        return false;
    }
    actions.emplace_back([position, face](std::uintptr_t player) {
        stop(player);
        const std::uintptr_t mode = game_mode(player);
        const auto function = virtual_function(mode, offsets::get().GameMode.StartDestroySlot);
        if (!function) {
            return;
        }
        bool destroyed = false;
        using StartDestroy = bool (*)(std::uintptr_t mode, const world::BlockPosition* position, std::uint8_t face,
                                      bool* destroyed);
        const bool started =
            reinterpret_cast<StartDestroy>(*function)(mode, &position, static_cast<std::uint8_t>(face), &destroyed);
        // creative breaks at once, survival keeps going on the next updates
        breaking = {.active = started && !destroyed, .position = position, .face = face, .updates = 0};
    });
    return true;
}

bool destroy_block(const world::BlockPosition& position, int face) {
    if (face < 0 || face > 5) {
        return false;
    }
    actions.emplace_back([position, face](std::uintptr_t player) {
        stop(player);
        const std::uintptr_t mode = game_mode(player);
        if (!Image::current().matches(offsets::get().GameMode.DestroyBlock)) {
            return;
        }
        const auto start = virtual_function(mode, offsets::get().GameMode.StartDestroySlot);
        const auto destroy = virtual_function(mode, offsets::get().GameMode.DestroyBlockSlot);
        if (!start || !destroy) {
            return;
        }
        bool already_destroyed = false;
        using StartDestroy = bool (*)(std::uintptr_t mode, const world::BlockPosition* position, std::uint8_t face,
                                      bool* destroyed);
        const bool started = reinterpret_cast<StartDestroy>(*start)(mode, &position, static_cast<std::uint8_t>(face),
                                                                    &already_destroyed);
        if (!started || already_destroyed) {
            return;
        }
        using DestroyBlock = bool (*)(std::uintptr_t mode, const world::BlockPosition* position, std::uint8_t face);
        reinterpret_cast<DestroyBlock>(*destroy)(mode, &position, static_cast<std::uint8_t>(face));
    });
    return true;
}

void stop_breaking() {
    actions.emplace_back(&stop);
}

void queue(std::function<void(std::uintptr_t player)> action) {
    actions.push_back(std::move(action));
}

std::optional<Hit> hit(std::uintptr_t player) {
    const auto& layout = offsets::get().HitResult;
    const auto level = memory::read<std::uintptr_t>(player + offsets::get().PlayerList.Level);
    const auto getter = level && *level != 0 ? virtual_function(*level, offsets::get().Level.GetHitResult) : std::nullopt;
    if (!getter) {
        return std::nullopt;
    }
    // the getter only returns a member, safe from anywhere
    const std::uintptr_t result = reinterpret_cast<std::uintptr_t (*)(std::uintptr_t)>(*getter)(*level);
    const auto type = result != 0 ? memory::read<std::int32_t>(result + layout.Type) : std::nullopt;
    const auto face = result != 0 ? memory::read<std::int32_t>(result + layout.Face) : std::nullopt;
    const auto block = result != 0 ? memory::read<world::BlockPosition>(result + layout.Block) : std::nullopt;
    const auto point = result != 0 ? memory::read<std::array<float, 3>>(result + layout.Point) : std::nullopt;
    if (!type || !face || !block || !point) {
        return std::nullopt;
    }
    return Hit{*type, *face, *block, *point};
}

std::vector<Effect> effects(std::uintptr_t actor) {
    // MobEffectsComponent: a vector with a slot per effect id, a slot holding its own id while the effect is on
    constexpr int kMaxEffects = 64;
    constexpr std::int32_t kEndless = -1;
    const auto& layout = offsets::get().Effects;
    std::vector<Effect> found;
    const auto component = find(actor, kMobEffects, layout.Size);
    const auto bounds = component ? memory::read<std::array<std::uintptr_t, 2>>(*component) : std::nullopt;
    if (!bounds || (*bounds)[1] <= (*bounds)[0] || layout.Stride == 0) {
        return found;
    }
    const auto count = std::min<std::uintptr_t>(((*bounds)[1] - (*bounds)[0]) / layout.Stride, kMaxEffects);
    for (std::uintptr_t id = 1; id < count; ++id) {
        const std::uintptr_t slot = (*bounds)[0] + id * static_cast<std::uintptr_t>(layout.Stride);
        const auto stored = memory::read<std::uint32_t>(slot + layout.Id);
        const auto duration = memory::read<std::int32_t>(slot + layout.Duration);
        const auto amplifier = memory::read<std::int32_t>(slot + layout.Amplifier);
        if (stored == id && duration && amplifier && (*duration > 0 || *duration == kEndless)) {
            found.push_back({static_cast<int>(id), *amplifier, *duration});
        }
    }
    return found;
}

std::optional<int> dimension(std::uintptr_t player) {
    const auto found = find(player, kDimensionType, offsets::get().Components.DimensionTypeSize);
    const auto type = found ? memory::read<std::int32_t>(*found) : std::nullopt;
    return type ? std::optional<int>(*type) : std::nullopt;
}

std::string block_name(const world::BlockPosition& position) {
    // the region is only asked for inside an update, asking it elsewhere can hang the game; a world that stopped
    // updating, paused or left, has no region to read
    if (region == 0 || !tick::in_world()) {
        return {};
    }
    return world::block_name_in(region, position);
}

void update(std::uintptr_t player, float* turn, std::uintptr_t block_region) {
    region = block_region;
    for (const auto& action : std::exchange(actions, {})) {
        action(player);
    }
    if (wanted_rotation && turn != nullptr) {
        if (const auto current = rotation(player)) {
            // the turn the game is about to apply, from where the player looks to where it should
            // the game takes the pitch turn the other way round
            turn[0] = (*current)[0] - (*wanted_rotation)[0];
            turn[1] = std::remainder((*wanted_rotation)[1] - (*current)[1], 360.0F);
        }
        wanted_rotation.reset();
    }
    const auto& input = offsets::get().MoveInput;
    if (jump_updates > 0) {
        --jump_updates;
        press(player, static_cast<std::uint32_t>(input.JumpBits | input.JumpPressedBits), jump_updates > 0);
    }
    if (held_sneak || std::exchange(release_sneak, false)) {
        const bool down = held_sneak.value_or(false);
        // the game starts sneaking on the press edge, not on the key being down
        if (down && !sneaking(player)) {
            press(player, static_cast<std::uint32_t>(input.SneakPressedBits), true);
        }
        press(player, static_cast<std::uint32_t>(input.SneakBits), down);
    }
    if (held_sprint || std::exchange(release_sprint, false)) {
        press(player, static_cast<std::uint32_t>(input.SprintBits), held_sprint.value_or(false));
    }
    const std::array<std::uint32_t, 4> move_bits{static_cast<std::uint32_t>(input.ForwardBits),
                                                  static_cast<std::uint32_t>(input.BackBits),
                                                  static_cast<std::uint32_t>(input.LeftBits),
                                                  static_cast<std::uint32_t>(input.RightBits)};
    for (std::size_t index = 0; index < move_bits.size(); ++index) {
        if (held_moves[index] || std::exchange(release_moves[index], false)) {
            press(player, move_bits[index], held_moves[index].value_or(false));
        }
    }
    if (!breaking.active) {
        return;
    }
    const std::uintptr_t mode = game_mode(player);
    const auto function = virtual_function(mode, offsets::get().GameMode.ContinueDestroySlot);
    const auto feet = position(player);
    if (!function || !feet || ++breaking.updates > kMaxBreakingUpdates) {
        stop(player);
        return;
    }
    bool destroyed = false;
    using ContinueDestroy = bool (*)(std::uintptr_t mode, const world::BlockPosition* position, std::uint8_t face,
                                     const float* from, bool* destroyed);
    reinterpret_cast<ContinueDestroy>(*function)(mode, &breaking.position, static_cast<std::uint8_t>(breaking.face),
                                                 feet->data(), &destroyed);
    if (destroyed || !solid(player, breaking.position)) {
        breaking.active = false;
    }
}

}
