#include "Loader.hpp"

#include "Log.hpp"
#include "Paths.hpp"
#include "Reload.hpp"
#include "api/Player.hpp"
#include "game/Chat.hpp"
#include "game/Client.hpp"
#include "game/Container.hpp"
#include "game/Entity.hpp"
#include "game/GameMode.hpp"
#include "game/Hitbox.hpp"
#include "game/Image.hpp"
#include "game/Network.hpp"
#include "game/Offsets.hpp"
#include "game/Options.hpp"
#include "game/Player.hpp"
#include "game/Reach.hpp"
#include "game/Screen.hpp"
#include "game/SelfCheck.hpp"
#include "game/Tick.hpp"
#include "game/Timer.hpp"
#include "game/Window.hpp"
#include "link/Link.hpp"
#include "php/Runtime.hpp"
#include "render/Camera.hpp"
#include "render/ImGuiBridge.hpp"
#include "render/Overlay.hpp"
#include "unsafe/Hooks.hpp"
#include "unsafe/Memory.hpp"

#include <windows.h>

#include <array>
#include <format>
#include <mutex>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace mammoth::loader {
namespace {

// long enough for a thread inside a disabled hook to leave it before the code goes away
constexpr DWORD kUnloadDelay = 500;
constexpr int kAvailableCommandsPacket = 0x4C;
constexpr int kCommandRequestPacket = 0x4D;

HMODULE self = nullptr;

// what a feature needs from the game; it stays off when any of that code changed in this build
struct Needs {
    std::string_view name;
    std::vector<const offsets::Function*> code;
};

struct EventNeeds {
    php::Event event;
    Needs needs;
};

// built on first use, once offsets::select() picked the table
const std::vector<EventNeeds>& event_needs() {
    const offsets::Table& table = offsets::get();
    static const std::vector<EventNeeds> all{
        {php::Event::PlayerTurn, {"PlayerTurnEvent", {&table.LocalPlayer.ApplyTurnDelta}}},
        {php::Event::DataPacketReceive,
         {"DataPacketReceiveEvent", {&table.NetworkSystem.ReceiveBuffer, &table.NetworkSystem.DispatchCheck}}},
        {php::Event::DataPacketSend, {"DataPacketSendEvent", {&table.NetworkSystem.SendInternal}}},
        {php::Event::ChatSend, {"ChatSendEvent", {&table.ChatScreen.SendChatMessage}}},
        {php::Event::ChatReceive, {"ChatReceiveEvent", {&table.GuiData.DisplayClientMessage}}},
        {php::Event::PlayerInteract, {"PlayerInteractEvent", {&table.GameMode.BuildBlock}}},
        {php::Event::BlockBreak,
         {"BlockBreakEvent", {&table.GameMode.StartDestroyBlock, &table.GameMode.ContinueDestroyBlock}}},
        {php::Event::PlayerAttack, {"PlayerAttackEvent", {&table.GameMode.Attack}}},
        {php::Event::BlockPlace, {"BlockPlaceEvent", {&table.GameMode.BuildBlock}}},
        {php::Event::ResourcePackPacket,
         {"resource pack events", {&table.NetworkSystem.ReceiveBuffer, &table.NetworkSystem.DispatchCheck}}},
    };
    return all;
}

const std::vector<Needs>& feature_needs() {
    const offsets::Table& table = offsets::get();
    static const std::vector<Needs> all{
        {"sendMessage() and the commands' replies",
         {&table.LocalPlayer.ApplyTurnDelta, &table.GuiData.DisplayClientMessage}},
        {"the /- commands", {&table.NetworkSystem.SendInternal}},
        {"sendDataPacket()", {&table.NetworkSystem.SendInternal, &table.MinecraftPackets.CreatePacket}},
        {"getSession(), isPlaying(), the cursor and block names", {&table.LocalPlayer.ApplyTurnDelta}},
    };
    return all;
}

bool works(const game::Image& image, const Needs& needs) {
    for (const offsets::Function* function : needs.code) {
        if (!image.matches(*function)) {
            return false;
        }
    }
    return true;
}

bool in_world() {
    return game::client::in_world();
}

int session() {
    if (!in_world() && !game::screen::world_visible()) {
        return static_cast<int>(game::client::Session::None);
    }
    return static_cast<int>(game::client::session());
}

// asks the game, which hangs when asked from a paused world: a paused player isn't playing anyway
bool playing() {
    return game::tick::in_world() && game::client::playing();
}

const char* game_version() {
    return game::Image::current().build().c_str();
}

// a plugin's own hook; hits off the php thread go by untouched
void on_custom_hook(int id, unsafe::hooks::Registers& registers) {
    if (php::on_php_thread()) {
        php::run_hook(id, registers);
    }
}

// installed once the window thread runs, below
void install_hooks();

bool bootstrap_plugins() {
    const auto bootstrap = paths::api() / "bootstrap.php";
    if (!php::execute(bootstrap)) {
        log::error(std::format("{} failed", bootstrap.string()));
        return false;
    }
    return true;
}

// window thread: php starts here and never runs anywhere else
void boot() {
    install_hooks();
    const php::Bindings bindings{
        .send_message = &game::chat::queue,
        .in_world = &in_world,
        .grab_cursor = &game::client::grab_cursor,
        .release_cursor = &game::client::release_cursor,
        .uninject = &game::window::request_uninject,
        .send_packet = &game::network::send,
        .session = &session,
        .playing = &playing,
        .game_version = &game_version,
        .game_base = &unsafe::memory::game_base,
        .memory_read = &unsafe::memory::read,
        .memory_write = &unsafe::memory::write,
        .call = &unsafe::memory::call,
        .hook_add = &unsafe::hooks::add,
        .hook_remove = &unsafe::hooks::remove,
        .imgui = &render::imgui_bridge::run,
        .player = &api::player::run,
    };
    if (!php::start(paths::php(), bindings)) {
        log::error("PHP failed to start");
        return;
    }
    log::info("PHP started");
    (void)bootstrap_plugins();
}

bool on_key(const game::window::Key& key) {
    using game::window::KeyAction;
    const php::Event event = key.action == KeyAction::Press ? php::Event::KeyPress
        : key.action == KeyAction::Held                     ? php::Event::KeyHeld
                                                            : php::Event::KeyRelease;
    if (!php::listening(event)) {
        return false;
    }
    return php::dispatch(event, {static_cast<std::int64_t>(key.code)});
}

// the game sends and receives on its main thread, the window's; singleplayer's server does it on its own thread
bool on_send(const game::network::Packet& packet, std::optional<std::string>& replacement) {
    // a cancelled placement never reached the client's world, so the server must not hear of it either
    if (packet.id == offsets::get().InventoryTransactionPacket.Id && game::game_mode::placement_cancelled()) {
        return true;
    }
    if (!php::on_php_thread()) {
        return false;
    }
    if (packet.id == kCommandRequestPacket && php::dispatch(php::Event::CommandRequest, {packet.buffer})) {
        return true;
    }
    if (!php::listening(php::Event::DataPacketSend)) {
        return false;
    }
    const bool cancelled =
        php::dispatch(php::Event::DataPacketSend, {static_cast<std::int64_t>(packet.id), packet.buffer});
    replacement = php::take_replacement();
    return cancelled;
}

bool on_receive(const game::network::Packet& packet, std::optional<std::string>& replacement) {
    if (!php::on_php_thread()) {
        return false;
    }
    const auto id = static_cast<std::int64_t>(packet.id);
    if (php::listening(php::Event::DataPacketReceive) &&
        php::dispatch(php::Event::DataPacketReceive, {id, packet.buffer})) {
        return true;
    }
    if (php::listening(php::Event::ResourcePackPacket) && (id == 5 || id == 6 || id == 7 || id == 82 || id == 83)) {
        php::dispatch(php::Event::ResourcePackPacket, {id, packet.buffer});
    }
    if (id == kAvailableCommandsPacket) {
        php::dispatch(php::Event::AvailableCommands, {packet.buffer});
        replacement = php::take_replacement();
    }
    return false;
}

// window thread: what the overlay sees before the game
bool on_message(HWND window, UINT message, WPARAM wparam, LPARAM lparam) {
    if (render::overlay::is_frame_message(message)) {
        render::overlay::build_frame();
        return true;
    }
    return render::overlay::handle_message(window, message, wparam, lparam);
}

void on_frame() {
    php::dispatch(php::Event::Render, {});
}

bool overlay_wanted() {
    return php::listening(php::Event::Render);
}

// the id the app gave its request, so even a reply php couldn't write finds its way back
std::string_view request_id(std::string_view request) {
    const std::size_t key = request.find("\"id\":");
    if (key == std::string_view::npos) {
        return "0";
    }
    const std::size_t start = request.find_first_not_of(' ', key + 5);
    const std::size_t end = request.find_first_not_of("0123456789", start);
    return start == std::string_view::npos || end == start ? "0" : request.substr(start, end - start);
}

// the app's requests are answered by the framework, which knows the plugins
std::string on_app_request(std::string_view request) {
    php::dispatch(php::Event::AppCommand, {request});
    if (auto reply = php::take_replacement()) {
        return std::move(*reply);
    }
    return std::format(R"({{"id":{},"ok":false,"error":"PHP isn't running, see the log."}})", request_id(request));
}

struct BlockChange {
    std::uintptr_t region;
    game::world::BlockPosition position;
    std::string name;
};

constexpr std::size_t kMaxBlockChanges = 4096;
std::mutex block_changes_mutex;
std::vector<BlockChange> block_changes;

bool wants_block_changes() {
    return php::listening(php::Event::BlockChanged);
}

void on_block_change(std::uintptr_t region, const game::world::BlockPosition& position, std::uintptr_t block) {
    const std::lock_guard lock(block_changes_mutex);
    if (block_changes.size() >= kMaxBlockChanges) {
        return;
    }
    std::string name = game::world::name_of(block);
    if (!name.empty()) {
        block_changes.push_back({region, position, std::move(name)});
    }
}

void flush_block_changes() {
    std::vector<BlockChange> changes;
    {
        const std::lock_guard lock(block_changes_mutex);
        changes.swap(block_changes);
    }
    if (!wants_block_changes() || !game::tick::in_world()) {
        return;
    }
    for (const auto& change : changes) {
        if (change.region == game::game_mode::region()) {
            const auto& position = change.position;
            php::dispatch(php::Event::BlockChanged,
                          {static_cast<std::int64_t>(position.x), static_cast<std::int64_t>(position.y),
                           static_cast<std::int64_t>(position.z), std::string_view(change.name)});
        }
    }
}

void on_tick() {
    link::poll(&on_app_request);
    flush_block_changes();
    if (php::listening(php::Event::Tick)) {
        php::dispatch(php::Event::Tick, {});
    }
    if (reload::begin()) {
        const bool restarted = php::restart_request();
        unsafe::hooks::remove_all();
        if (restarted && bootstrap_plugins()) {
            log::info("plugins reloaded");
        } else {
            log::error("plugin reload failed");
        }
        reload::complete();
    }
}

bool on_click(const game::window::Click& click) {
    if (!php::listening(php::Event::MouseButton)) {
        return false;
    }
    return php::dispatch(php::Event::MouseButton,
                         {static_cast<std::int64_t>(click.button), static_cast<std::int64_t>(click.pressed)});
}

bool on_scroll(const game::window::Scroll& scroll) {
    if (!php::listening(php::Event::MouseScroll)) {
        return false;
    }
    return php::dispatch(php::Event::MouseScroll,
                         {static_cast<double>(scroll.amount), static_cast<std::int64_t>(scroll.horizontal)});
}

bool on_chat(php::Event event, std::string_view text, std::optional<std::string>& replacement) {
    if (!php::listening(event) || !php::on_php_thread()) {
        return false;
    }
    const bool cancelled = php::dispatch(event, {text});
    replacement = php::take_replacement();
    return cancelled;
}

bool on_chat_send(std::string_view text, std::optional<std::string>& replacement) {
    const bool cancelled = on_chat(php::Event::ChatSend, text, replacement);
    if (!cancelled) {
        game::network::note_chat(replacement.value_or(std::string(text)));
    }
    return cancelled;
}

bool on_chat_receive(std::string_view text, std::optional<std::string>& replacement) {
    return on_chat(php::Event::ChatReceive, text, replacement);
}

// singleplayer's server runs the same game mode code for its own copy of the player, on its own thread
bool on_block(php::Event event, const game::world::BlockPosition& position, int face) {
    if (!php::listening(event) || !php::on_php_thread()) {
        return false;
    }
    const std::uintptr_t player = in_world() ? game::client::local_player() : 0;
    const std::string block = player != 0 ? game::world::block_name(player, position) : std::string();
    return php::dispatch(event,
                         {static_cast<std::int64_t>(position.x), static_cast<std::int64_t>(position.y),
                          static_cast<std::int64_t>(position.z), static_cast<std::int64_t>(face),
                          std::string_view(block)});
}

bool on_interact(const game::world::BlockPosition& position, int face) {
    return on_block(php::Event::PlayerInteract, position, face);
}

bool on_break(const game::world::BlockPosition& position, int face) {
    return on_block(php::Event::BlockBreak, position, face);
}

bool on_place(const game::world::BlockPosition& placed, std::uintptr_t block, const game::world::BlockPosition& against,
              int face) {
    if (!php::listening(php::Event::BlockPlace) || !php::on_php_thread()) {
        return false;
    }
    const std::uintptr_t player = in_world() ? game::client::local_player() : 0;
    const std::string name = game::world::name_of(block);
    const std::string against_name = player != 0 ? game::world::block_name(player, against) : std::string();
    return php::dispatch(
        php::Event::BlockPlace,
        {static_cast<std::int64_t>(placed.x), static_cast<std::int64_t>(placed.y), static_cast<std::int64_t>(placed.z),
         std::string_view(name), static_cast<std::int64_t>(against.x), static_cast<std::int64_t>(against.y),
         static_cast<std::int64_t>(against.z), std::string_view(against_name), static_cast<std::int64_t>(face)});
}

bool on_attack(std::uintptr_t target) {
    if (!php::listening(php::Event::PlayerAttack) || !php::on_php_thread()) {
        return false;
    }
    const std::string type = game::entity::type(target);
    const auto runtime_id = game::entity::runtime_id(target);
    const auto position = game::entity::position(target).value_or(std::array<float, 3>{});
    // -1: the entity has no runtime id the client could read
    const auto id = runtime_id ? static_cast<std::int64_t>(*runtime_id) : std::int64_t{-1};
    return php::dispatch(php::Event::PlayerAttack,
                         {std::string_view(type), id, static_cast<double>(position[0]),
                          static_cast<double>(position[1]), static_cast<double>(position[2]),
                          static_cast<std::int64_t>(target)});
}

void raise_turn(float* turn) {
    if (turn == nullptr || (turn[0] == 0.0F && turn[1] == 0.0F) || !php::listening(php::Event::PlayerTurn)) {
        return;
    }
    // php lives on the window thread; if the game ever updates elsewhere, the event stays off instead of racing
    if (!php::on_php_thread()) {
        static bool warned = false;
        if (!warned) {
            warned = true;
            log::error("the game updates off the window thread, PlayerTurnEvent can't be raised");
        }
        return;
    }
    if (php::dispatch(php::Event::PlayerTurn, {static_cast<double>(turn[0]), static_cast<double>(turn[1])})) {
        turn[0] = 0.0F;
        turn[1] = 0.0F;
    }
}

// game thread
void on_update(std::uintptr_t local_player, float* turn) {
    game::client::remember(local_player);
    const auto block_region = game::world::region(local_player);
    game::game_mode::prepare(block_region);
    game::chat::flush(local_player);
    raise_turn(turn);
    // after the event, so a plugin's own turn isn't cancelled by another plugin's PlayerTurnEvent
    game::self_check::update(local_player);
    game::player::update(local_player, turn, block_region);
    game::hitbox::update(local_player);
    game::timer::update();
}

DWORD WINAPI unload(LPVOID) {
    Sleep(kUnloadDelay);
    FreeLibraryAndExitThread(self, 0);
}

// window thread, between two messages: never inside a php call
void uninject() {
    static bool done = false;
    if (done) {
        return;
    }
    done = true;
    log::info("uninjecting");
    link::stop();
    const bool camera_gone = render::camera::uninstall();
    game::reach::uninstall();
    game::timer::uninstall();
    game::options::uninstall();
    game::screen::uninstall();
    game::container::uninstall();
    if (game::client::in_world()) {
        game::hitbox::reset(game::client::local_player());
    }
    game::tick::uninstall();
    game::network::uninstall();
    game::chat::uninstall();
    game::game_mode::uninstall();
    game::client::uninstall();
    unsafe::hooks::remove_all();
    const bool overlay_gone = render::overlay::uninstall();
    const bool restored = game::window::uninstall();
    php::stop();
    if (!restored) {
        log::error("another mod subclassed the window after Mammoth: Mammoth stays loaded, switched off");
        return;
    }
    if (!camera_gone) {
        log::error("the game kept drawing the camera: Mammoth stays loaded, switched off");
        return;
    }
    if (!overlay_gone) {
        log::error("the game kept drawing the overlay: Mammoth stays loaded, switched off");
        return;
    }
    log::info("Mammoth uninjected");
    HANDLE thread = CreateThread(nullptr, 0, &unload, nullptr, 0, nullptr);
    if (thread != nullptr) {
        CloseHandle(thread);
    }
}

// window thread, which is the game's main one: it can't be running the code being patched while it patches it.
// patched from another thread, the game sometimes froze or crashed under Wine
void install_hooks() {
    game::tick::install();
    game::network::install(&on_send, &on_receive, &php::on_php_thread);
    game::chat::install(&on_chat_receive, &on_chat_send);
    const game::game_mode::Listeners actions{
        .interact = &on_interact,
        .break_block = &on_break,
        .attack = &on_attack,
        .place = &on_place,
        .watch_blocks = &wants_block_changes,
        .block_changed = &on_block_change,
    };
    game::game_mode::install(actions);
    game::options::install();
    game::screen::install();
    game::container::install();
    render::camera::install();
}

// a changed prologue means another build or another mod's patch: what needs it is turned off, the rest keeps going
void check_build(const game::Image& image) {
    for (const offsets::Function* function : offsets::get().code()) {
        if (!image.matches(*function)) {
            log::warning(std::format("{} doesn't match this build, it won't be hooked", function->name));
        }
    }
    for (const EventNeeds& event : event_needs()) {
        const bool available = works(image, event.needs);
        php::set_available(event.event, available);
        if (!available) {
            log::warning(std::format("{} is off on this build", event.needs.name));
        }
    }
    for (const Needs& feature : feature_needs()) {
        if (!works(image, feature)) {
            log::warning(std::format("{} won't work on this build", feature.name));
        }
    }
}

}

void start(void* module) {
    self = static_cast<HMODULE>(module);
    paths::init(module);
    log::open(paths::logs() / "mammoth.log");

    const game::Image& image = game::Image::current();
    const offsets::Table& table = offsets::select(image.build());
    if (table.build == image.build()) {
        log::info(std::format("Mammoth loaded into Minecraft {}", image.build()));
    } else {
        log::warning(
            std::format("Mammoth has no offsets for Minecraft {}, trying those of {}", image.build(), table.build));
    }

    check_build(image);

    game::tick::listen(&on_update);
    unsafe::hooks::listen(&on_custom_hook);
    const game::window::Listeners listeners{
        .startup = &boot,
        .tick = &on_tick,
        .message = &on_message,
        .key = &on_key,
        .click = &on_click,
        .scroll = &on_scroll,
        .uninject = &uninject,
    };
    if (!game::window::install(listeners)) {
        log::error("couldn't find the game's window");
        return;
    }
    if (!link::start()) {
        log::warning(std::format("port {} is taken, the Mammoth app can't reach this game", link::kPort));
    }
    const render::overlay::Listeners overlay{
        .frame = &on_frame,
        .wanted = &overlay_wanted,
    };
    if (!render::overlay::install(game::window::handle(), overlay)) {
        log::warning("couldn't hook D3D12, ImGui is off");
    }
}

}
