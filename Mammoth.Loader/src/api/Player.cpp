#include "api/Player.hpp"

#include "Reload.hpp"

#include "game/ChunkExport.hpp"
#include "game/Tick.hpp"
#include "game/GameMode.hpp"
#include "game/Client.hpp"
#include "game/Commands.hpp"
#include "game/Container.hpp"
#include "game/Entity.hpp"
#include "game/Hitbox.hpp"
#include "game/Inventory.hpp"
#include "game/Network.hpp"
#include "game/Options.hpp"
#include "game/Player.hpp"
#include "game/PlayerList.hpp"
#include "game/Reach.hpp"
#include "game/Screen.hpp"
#include "game/SelfCheck.hpp"
#include "game/Timer.hpp"
#include "render/Camera.hpp"
#include "render/ImGuiBridge.hpp"

#include <algorithm>
#include <array>
#include <cmath>
#include <limits>
#include <optional>
#include <stdexcept>
#include <string>
#include <vector>

namespace mammoth::api::player {
namespace {

using render::imgui_bridge::Reader;
using render::imgui_bridge::Writer;
namespace game = mammoth::game;

Writer writer;
std::string failure;

game::world::BlockPosition block(Reader& in) {
    const auto x = static_cast<int>(in.integer());
    const auto y = static_cast<int>(in.integer());
    const auto z = static_cast<int>(in.integer());
    return {x, y, z};
}

std::array<float, 3> vector(Reader& in) {
    const float x = in.number();
    const float y = in.number();
    const float z = in.number();
    return {x, y, z};
}

// null keeps the key to the keyboard, a bool holds it up or down
std::optional<bool> held(Reader& in) {
    bool storage = false;
    const bool* value = in.nullable_boolean(storage);
    return value != nullptr ? std::optional<bool>(*value) : std::nullopt;
}

void nullable(Writer& out, std::optional<float> value) {
    if (value) {
        out.number(*value);
    } else {
        out.nullable_boolean(nullptr);
    }
}

// name, count, aux, damage, max damage, block, how many enchantments then id and level each; null for none
void items(Writer& out, const std::optional<game::inventory::Item>& item) {
    if (!item) {
        out.nullable_boolean(nullptr);
        return;
    }
    out.string(item->name.c_str());
    out.integer(item->count);
    out.integer(item->aux);
    out.integer(item->damage);
    out.integer(item->max_damage);
    out.boolean(item->block);
    out.integer(static_cast<std::int64_t>(item->enchantments.size()));
    for (const auto& [id, level] : item->enchantments) {
        out.integer(id);
        out.integer(level);
    }
}

// whether, width, height
std::optional<game::hitbox::Size> hitbox_size(Reader& in) {
    const bool on = in.boolean();
    const float width = in.number();
    const float height = in.number();
    return on ? std::optional<game::hitbox::Size>(game::hitbox::Size{width, height}) : std::nullopt;
}

void floats(Writer& out, const auto& values) {
    for (const float value : values) {
        out.number(value);
    }
}

// false when the call can't run: outside a world, or the game's layout didn't hold
bool call(Op op, std::uintptr_t self, Reader& in, Writer& out) {
    switch (op) {
    case Op::Address:
        out.integer(static_cast<std::int64_t>(self));
        return true;
    case Op::Position: {
        const auto value = game::player::position(self);
        if (value) {
            floats(out, *value);
        }
        return value.has_value();
    }
    case Op::SetPosition:
        return game::player::set_position(self, vector(in));
    case Op::Motion: {
        const auto value = game::player::motion(self);
        if (value) {
            floats(out, *value);
        }
        return value.has_value();
    }
    case Op::SetMotion:
        return game::player::set_motion(self, vector(in));
    case Op::Rotation: {
        const auto value = game::player::rotation(self);
        if (value) {
            floats(out, *value);
        }
        return value.has_value();
    }
    case Op::SetRotation: {
        const float pitch = in.number();
        const float yaw = in.number();
        game::player::set_rotation({pitch, yaw});
        return true;
    }
    case Op::OnGround:
        out.boolean(game::player::on_ground(self));
        return true;
    case Op::Jump:
        out.boolean(game::player::jump(self));
        return true;
    case Op::Sneaking:
        out.boolean(game::player::sneaking(self));
        return true;
    case Op::Sprinting:
        out.boolean(game::player::sprinting(self));
        return true;
    case Op::HoldSneak:
        game::player::hold(game::player::Hold::Sneak, held(in));
        return true;
    case Op::HoldSprint:
        game::player::hold(game::player::Hold::Sprint, held(in));
        return true;
    case Op::Swing:
        game::player::swing();
        return true;
    case Op::Health:
    case Op::Hunger: {
        const auto value = op == Op::Health ? game::player::health(self) : game::player::hunger(self);
        if (value) {
            out.number(value->current);
            out.number(value->max);
        }
        return value.has_value();
    }
    case Op::GameType: {
        const auto value = game::player::game_type(self);
        if (value) {
            out.integer(*value);
        }
        return value.has_value();
    }
    case Op::Name: {
        const std::string value = game::player::name(self);
        out.string(value.c_str());
        return !value.empty();
    }
    case Op::Attack: {
        const auto target = static_cast<std::uintptr_t>(in.integer());
        const auto runtime_id = static_cast<std::uint64_t>(in.integer());
        out.boolean(game::player::attack(target, runtime_id));
        return true;
    }
    case Op::UseItemOn: {
        const auto position = block(in);
        const auto face = static_cast<int>(in.integer());
        out.boolean(game::player::use_item_on(position, face));
        return true;
    }
    case Op::UseItem:
        game::player::use_item();
        out.boolean(true);
        return true;
    case Op::PlaceBlock:
        game::player::place_block(block(in));
        out.boolean(true);
        return true;
    case Op::BreakBlock: {
        const auto position = block(in);
        const auto face = static_cast<int>(in.integer());
        out.boolean(game::player::break_block(position, face));
        return true;
    }
    case Op::DestroyBlock: {
        const auto position = block(in);
        const auto face = static_cast<int>(in.integer());
        out.boolean(game::player::destroy_block(position, face));
        return true;
    }
    case Op::StopBreaking:
        game::player::stop_breaking();
        return true;
    case Op::SelectedSlot:
        out.integer(game::player::selected_slot(self));
        return true;
    case Op::NearbyEntities: {
        const float radius = in.number();
        const auto feet = game::player::position(self);
        if (!feet) {
            return false;
        }
        struct Near {
            std::uintptr_t actor;
            float distance;
            std::array<float, 3> position;
        };
        std::vector<Near> near;
        for (const std::uintptr_t actor : game::entity::actors(self)) {
            const auto where = actor != self ? game::entity::position(actor) : std::nullopt;
            if (!where) {
                continue;
            }
            const float dx = (*where)[0] - (*feet)[0];
            const float dy = (*where)[1] - (*feet)[1];
            const float dz = (*where)[2] - (*feet)[2];
            const float distance = std::sqrt(dx * dx + dy * dy + dz * dz);
            if (distance <= radius) {
                near.push_back({actor, distance, *where});
            }
        }
        std::ranges::sort(near, {}, &Near::distance);
        for (const Near& entity : near) {
            const auto runtime_id = game::entity::runtime_id(entity.actor);
            out.string(game::entity::type(entity.actor).c_str());
            out.integer(runtime_id ? static_cast<std::int64_t>(*runtime_id) : -1);
            floats(out, entity.position);
            out.string(game::entity::name_tag(entity.actor).c_str());
            out.integer(static_cast<std::int64_t>(entity.actor));
            // the same components the local player has; what an actor lacks comes back null
            const auto health = game::player::health(entity.actor);
            nullable(out, health ? std::optional<float>(health->current) : std::nullopt);
            nullable(out, health ? std::optional<float>(health->max) : std::nullopt);
            const auto box = game::entity::bounds(entity.actor);
            for (std::size_t index = 0; index < 6; ++index) {
                nullable(out, box ? std::optional<float>((*box)[index]) : std::nullopt);
            }
            const auto speed = game::player::motion(entity.actor);
            for (std::size_t index = 0; index < 3; ++index) {
                nullable(out, speed ? std::optional<float>((*speed)[index]) : std::nullopt);
            }
            const auto turned = game::player::rotation(entity.actor);
            nullable(out, turned ? std::optional<float>((*turned)[0]) : std::nullopt);
            nullable(out, turned ? std::optional<float>((*turned)[1]) : std::nullopt);
            out.boolean(game::player::on_ground(entity.actor));
            out.boolean(game::player::sneaking(entity.actor));
            out.boolean(game::player::sprinting(entity.actor));
        }
        return true;
    }
    case Op::SetReach: {
        const bool on = in.boolean();
        const float blocks = in.number();
        out.boolean(game::reach::set(on ? std::optional<float>(blocks) : std::nullopt));
        return true;
    }
    case Op::Reach: {
        const auto blocks = game::reach::get();
        if (blocks) {
            out.number(*blocks);
        }
        return blocks.has_value();
    }
    case Op::SetHitbox: {
        const auto actor = static_cast<std::uintptr_t>(in.integer());
        const auto runtime_id = static_cast<std::uint64_t>(in.integer());
        const auto size = hitbox_size(in);
        out.boolean(game::hitbox::set(actor, runtime_id, size));
        return true;
    }
    case Op::SetHitboxes: {
        const std::string type = in.string();
        game::hitbox::set_all(type, hitbox_size(in));
        return true;
    }
    case Op::ResetHitboxes:
        game::hitbox::reset(self);
        return true;
    case Op::SetGamma: {
        const bool on = in.boolean();
        const float value = in.number();
        game::options::set_gamma(on ? std::optional<float>(value) : std::nullopt);
        return true;
    }
    case Op::FieldOfView: {
        const auto degrees = game::options::field_of_view();
        if (degrees) {
            out.number(*degrees);
        }
        return degrees.has_value();
    }
    case Op::SetFieldOfView:
        out.boolean(game::options::set_field_of_view(in.number()));
        return true;
    case Op::PlayerList:
        for (const std::string& name : game::player_list::names(self)) {
            out.string(name.c_str());
        }
        return true;
    case Op::Inventory:
        for (int slot = 0; slot < game::inventory::kSlots; ++slot) {
            items(out, game::inventory::item(self, slot));
        }
        return true;
    case Op::Armor:
        for (int slot = 0; slot < game::inventory::kArmorSlots; ++slot) {
            items(out, game::inventory::armor(self, slot));
        }
        return true;
    case Op::Container: {
        const bool open = game::container::open();
        out.boolean(open);
        const auto block = game::container::block();
        for (const int coordinate : {block ? block->x : 0, block ? block->y : 0, block ? block->z : 0}) {
            if (block) {
                out.integer(coordinate);
            } else {
                out.nullable_boolean(nullptr);
            }
        }
        for (const std::string& collection : game::container::collections()) {
            const auto slots = game::container::items(collection);
            out.string(collection.c_str());
            out.integer(static_cast<std::int64_t>(slots.size()));
            for (const auto& item : slots) {
                items(out, item);
            }
        }
        return true;
    }
    case Op::ContainerShiftClick: {
        std::string collection = in.string();
        const auto slot = static_cast<int>(in.integer());
        game::container::shift_click(std::move(collection), slot);
        return true;
    }
    case Op::ContainerSwap: {
        std::string from = in.string();
        const auto from_slot = static_cast<int>(in.integer());
        std::string to = in.string();
        const auto to_slot = static_cast<int>(in.integer());
        game::container::swap(std::move(from), from_slot, std::move(to), to_slot);
        return true;
    }
    case Op::ContainerDrop: {
        std::string collection = in.string();
        const auto slot = static_cast<int>(in.integer());
        const bool whole = in.boolean();
        game::container::drop(std::move(collection), slot, whole);
        return true;
    }
    case Op::ContainerClose:
        game::container::close();
        return true;
    case Op::MoveKeys:
        out.integer(game::player::move_keys(self));
        return true;
    case Op::HoldMove: {
        const auto key = in.integer();
        if (key < 0 || key > 3) {
            return false;
        }
        game::player::hold(static_cast<game::player::Hold>(static_cast<int>(game::player::Hold::Forward) + key),
                           held(in));
        return true;
    }
    case Op::Effects:
        for (const auto& effect : game::player::effects(self)) {
            out.integer(effect.id);
            out.integer(effect.amplifier);
            out.integer(effect.duration);
        }
        return true;
    case Op::SetLocalEffect: {
        const auto id = in.integer();
        const auto level = in.integer();
        const auto duration = in.integer();
        if (id < 1 || id > 30 || level < 0 || level > 30 || duration < 0 ||
            duration > std::numeric_limits<std::int32_t>::max() || (level > 0 && duration == 0)) {
            return false;
        }
        const auto runtime = game::entity::runtime_id(self);
        out.boolean(runtime && *runtime != 0 &&
                    game::network::deliver_local_effect(*runtime, static_cast<std::int32_t>(id),
                                                        static_cast<std::int32_t>(level),
                                                        static_cast<std::int32_t>(duration)));
        return true;
    }
    case Op::CameraPlay: {
        const auto count = in.integer();
        if (count < 2 || count > static_cast<std::int64_t>(render::camera::kMaxShots)) {
            return false;
        }
        std::vector<render::camera::Shot> shots;
        shots.reserve(static_cast<std::size_t>(count));
        for (std::int64_t index = 0; index < count; ++index) {
            shots.push_back({vector(in), in.number(), in.number(), in.number(), in.number(),
                             static_cast<render::camera::Ease>(in.integer())});
        }
        out.boolean(render::camera::play(self, std::move(shots)));
        return true;
    }
    case Op::CameraActive:
        out.boolean(render::camera::active());
        return true;
    case Op::CameraClear:
        return false;
    case Op::SetTimer:
        game::timer::set(in.number());
        return true;
    case Op::RunCommand:
        out.boolean(game::commands::run(self, in.string()));
        return true;
    case Op::Chat:
        out.boolean(game::network::chat(in.string()));
        return true;
    case Op::SelectSlot: {
        const auto slot = static_cast<int>(in.integer());
        game::player::queue([slot](std::uintptr_t player) {
            game::inventory::select(player, slot);
        });
        return true;
    }
    case Op::DropItem:
        game::player::queue(&game::inventory::drop);
        return true;
    case Op::Block: {
        const std::string name = game::player::block_name(block(in));
        out.string(name.c_str());
        return !name.empty();
    }
    case Op::Hit: {
        const auto hit = game::player::hit(self);
        if (hit) {
            out.integer(hit->type);
            out.integer(hit->face);
            out.integer(hit->block.x);
            out.integer(hit->block.y);
            out.integer(hit->block.z);
            floats(out, hit->point);
        }
        return hit.has_value();
    }
    case Op::Dimension: {
        const auto dimension = game::player::dimension(self);
        if (dimension) {
            out.integer(*dimension);
        }
        return dimension.has_value();
    }
    case Op::Time: {
        const auto time = game::network::time();
        if (time) {
            out.integer(*time);
        }
        return time.has_value();
    }
    case Op::Screen:
        out.string(game::screen::current().c_str());
        out.string(game::screen::web_screen().c_str());
        return true;
    case Op::ForgetWebScreen:
        game::screen::forget_web_screen();
        return true;
    case Op::Reload:
        return false;
    case Op::SelfCheck:
        for (const std::string& failure : game::self_check::failures()) {
            out.string(failure.c_str());
        }
        return true;
    case Op::ChunksPresent: {
        const auto count = in.integer();
        if (count < 1 || count > 256 || !game::tick::in_world()) {
            return false;
        }
        std::vector<game::world::ChunkPosition> positions;
        positions.reserve(static_cast<std::size_t>(count));
        for (std::int64_t index = 0; index < count; ++index) {
            positions.push_back({static_cast<int>(in.integer()), static_cast<int>(in.integer())});
        }
        if (const auto found = game::world::chunks_present(game::game_mode::region(), positions)) {
            for (const bool present : *found) {
                out.boolean(present);
            }
            return true;
        }
        return false;
    }
    case Op::CaptureChunk: {
        const game::world::ChunkPosition position{static_cast<int>(in.integer()), static_cast<int>(in.integer())};
        if (!game::tick::in_world()) {
            return false;
        }
        auto chunk = game::chunk_export::capture(game::game_mode::region(), position);
        if (!chunk) {
            return false;
        }
        out.boolean(true);
        out.boolean(chunk->volumetric_biomes);
        out.binary(std::move(chunk->biomes));
        out.integer(chunk->finalized);
        for (auto& section : chunk->sections) {
            out.integer(section.y);
            out.binary(std::move(section.bytes));
        }
        return true;
    }
    case Op::Component: {
        const std::string type = in.string();
        const auto size = static_cast<std::size_t>(in.integer());
        const auto found = game::entity::component(self, game::entity::type_hash(type), size);
        if (found) {
            out.integer(static_cast<std::int64_t>(*found));
        }
        return found.has_value();
    }
    }
    throw std::invalid_argument("unknown player call");
}

}

const char* run(int op, const MammothValue* arguments, std::size_t count, const MammothValue** results,
                std::size_t* result_count) {
    writer.clear();
    *results = nullptr;
    *result_count = 0;
    if (static_cast<Op>(op) == Op::Reload) {
        writer.boolean(reload::request());
        *results = writer.values().data();
        *result_count = writer.values().size();
        return nullptr;
    }
    if (static_cast<Op>(op) == Op::CameraClear) {
        render::camera::clear();
        return nullptr;
    }
    // the player pointer is only good while its world is
    const std::uintptr_t self = game::client::in_world() ? game::client::local_player() : 0;
    if (self == 0) {
        return "the player is only there in a world";
    }
    Reader reader(arguments, count);
    try {
        if (!call(static_cast<Op>(op), self, reader, writer)) {
            writer.clear();
            writer.nullable_boolean(nullptr);
        }
    } catch (const std::exception& error) {
        failure = error.what();
        return failure.c_str();
    }
    *results = writer.values().data();
    *result_count = writer.values().size();
    return nullptr;
}

}
