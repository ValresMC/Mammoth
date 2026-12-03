#pragma once

#include "php/Sapi.h"

#include <cstddef>

// php's calls on the local player; the ops are LocalPlayer's, Mammoth.API/src/mammoth/player/LocalPlayer.php
namespace mammoth::api::player {

enum class Op : int {
    Address = 0,
    Position = 1,
    SetPosition = 2,
    Motion = 3,
    SetMotion = 4,
    Rotation = 5,
    SetRotation = 6,
    OnGround = 7,
    Jump = 8,
    Sneaking = 9,
    Sprinting = 10,
    HoldSneak = 11,
    HoldSprint = 12,
    Swing = 13,
    Health = 14,
    Hunger = 15,
    GameType = 16,
    Name = 17,
    Attack = 18,
    UseItemOn = 19,
    UseItem = 20,
    PlaceBlock = 21,
    BreakBlock = 22,
    StopBreaking = 23,
    SelectedSlot = 24,
    // mammoth\unsafe: where one of the player's components lives, by type name and size
    Component = 25,
    // the entities within a radius, nearest first, 23 values each: type, runtime id, x, y, z, name tag, address,
    // health, max health, the hitbox's min and max xyz, motion xyz, pitch, yaw, on ground, sneaking, sprinting
    NearbyEntities = 26,
    // whether, then the reach in blocks; none gives the game's back
    SetReach = 27,
    Reach = 28,
    // actor, runtime id, whether, width, height
    SetHitbox = 29,
    // type, "" for every entity but players, whether, width, height
    SetHitboxes = 30,
    ResetHitboxes = 31,
    // whether, then the brightness; none gives the game's back
    SetGamma = 32,
    FieldOfView = 33,
    SetFieldOfView = 34,
    // the names in the player list
    PlayerList = 35,
    // per slot: name, count, aux, damage, max damage, block, how many enchantments then id and level each; null for an
    // empty slot
    Inventory = 36,
    // the simulation speed, 1 the game's own
    CameraPlay = 59,
    CameraActive = 60,
    CameraClear = 61,
    SetTimer = 37,
    RunCommand = 38,
    Chat = 39,
    SelectSlot = 40,
    DropItem = 41,
    // x, y, z -> the block's name
    Block = 42,
    // type, face, block x, y, z, point x, y, z
    Hit = 43,
    Dimension = 44,
    Time = 45,
    // the json ui screen over the world, empty while there is none, then the last web ui one pushed by name
    Screen = 46,
    // a fresh Mammoth through the launcher; works outside a world too
    Reload = 47,
    // what the self check found wrong, one name each
    SelfCheck = 48,
    ForgetWebScreen = 49,
    // id, amplifier, duration each
    Effects = 50,
    // per armor slot, like Inventory
    Armor = 51,
    // open, then the block's x, y, z or nulls, then each collection's name, slot count and slots like Inventory
    Container = 52,
    // collection, slot
    ContainerShiftClick = 53,
    // from collection, slot, to collection, slot
    ContainerSwap = 54,
    // collection, slot, whole stack
    ContainerDrop = 55,
    ContainerClose = 56,
    // the MoveKey bits down this update
    MoveKeys = 57,
    // key (0 forward, 1 back, 2 left, 3 right), then null or a bool like HoldSneak
    HoldMove = 58,
    ChunksPresent = 63,
    CaptureChunk = 64,
    SetLocalEffect = 65,
    DestroyBlock = 66,
};

// window thread; null on success, otherwise why the call failed
const char* run(int op, const MammothValue* arguments, std::size_t count, const MammothValue** results,
                std::size_t* result_count);

}
