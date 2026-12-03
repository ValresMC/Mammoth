#pragma once

#include "game/World.hpp"

#include <array>
#include <functional>
#include <cstdint>
#include <optional>
#include <string>
#include <vector>

// the local player read and driven like the game itself does; window thread, in a world. the readers take any
// actor, they read components every actor may have.
// reads and writes of its components happen at once; what calls into the game waits for the player's next update,
// the only place the game expects it, and true there means it was queued
namespace mammoth::game::player {

struct Attribute {
    float current;
    float max;
};

// a key the player can hold
enum class Hold {
    Sneak,
    Sprint,
    Forward,
    Back,
    Left,
    Right,
};

// the movement keys down this update, as MoveKey bits
enum MoveKey : std::uint32_t {
    MoveForward = 1,
    MoveBack = 2,
    MoveLeft = 4,
    MoveRight = 8,
    MoveJump = 16,
    MoveSneak = 32,
    MoveSprint = 64,
};
std::uint32_t move_keys(std::uintptr_t player);

// feet position, the bottom of the bounding box
std::optional<std::array<float, 3>> position(std::uintptr_t player);
bool set_position(std::uintptr_t player, const std::array<float, 3>& feet);

// blocks per tick
std::optional<std::array<float, 3>> motion(std::uintptr_t player);
bool set_motion(std::uintptr_t player, const std::array<float, 3>& motion);

// {pitch, yaw} in degrees; turning goes through the update's own turn, the camera follows it
std::optional<std::array<float, 2>> rotation(std::uintptr_t player);
void set_rotation(const std::array<float, 2>& rotation);

bool on_ground(std::uintptr_t player);
// the game's own jump speed, only from the ground
bool jump(std::uintptr_t player);

// what the game shows: sneaking and sprinting flags
bool sneaking(std::uintptr_t player);
bool sprinting(std::uintptr_t player);
// held: the key stays down every update until released; nullopt gives it back to the keyboard
void hold(Hold key, std::optional<bool> held);

void swing();

std::optional<Attribute> health(std::uintptr_t player);
std::optional<Attribute> hunger(std::uintptr_t player);

// survival 0, creative 1, adventure 2, spectator 6
std::optional<int> game_type(std::uintptr_t player);
std::string name(std::uintptr_t player);

int selected_slot(std::uintptr_t player);

// left click on the actor, which must still be the entity with that runtime id
bool attack(std::uintptr_t target, std::uint64_t runtime_id);
// right click on a block's face: uses it, or places the held block against it
bool use_item_on(const world::BlockPosition& position, int face);
// right click in the air with the held item
void use_item();
// places the held block in the cell, against the first solid neighbour
void place_block(const world::BlockPosition& position);
// starts breaking the block; the updates that follow keep at it, like holding attack, until it breaks
bool break_block(const world::BlockPosition& position, int face);
// completes a break in the next player update, with the game's own server action
bool destroy_block(const world::BlockPosition& position, int face);
void stop_breaking();

// runs on the player's next update, where the game expects calls into it
void queue(std::function<void(std::uintptr_t player)> action);

struct Hit {
    // 0 a block, 1 an entity, 3 nothing
    int type;
    int face;
    world::BlockPosition block;
    std::array<float, 3> point;
};

// what the crosshair is on, as the game picked it this frame
std::optional<Hit> hit(std::uintptr_t player);

struct Effect {
    int id;
    int amplifier;
    // ticks left, -1 for an endless one
    int duration;
};

// the active effects, by id
std::vector<Effect> effects(std::uintptr_t actor);

// 0 the overworld, 1 the nether, 2 the end
std::optional<int> dimension(std::uintptr_t player);

// the block's name, through the region the last update saw; empty when the world isn't updating or the chunk isn't
// loaded
std::string block_name(const world::BlockPosition& position);

// the player's update, before it turns: queued actions, the turn asked for, held keys, the block being broken
void update(std::uintptr_t player, float* turn, std::uintptr_t block_region);

}
