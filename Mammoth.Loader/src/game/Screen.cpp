#include "game/Screen.hpp"

#include "game/Hook.hpp"
#include "game/Memory.hpp"
#include "game/Offsets.hpp"
#include "game/abi/String.hpp"

#include <safetyhook.hpp>

#include <array>
#include <atomic>
#include <chrono>
#include <mutex>

namespace mammoth::game::screen {
namespace {

using Clock = std::chrono::steady_clock;

constexpr std::size_t kMaxName = 96;
// a screen no frame drew for this long is closed
constexpr auto kForgotten = std::chrono::milliseconds(200);
constexpr auto kWorldForgotten = std::chrono::seconds(1);
// what the world draws under every screen, never a screen of its own
constexpr std::string_view kHud = "hud_screen";
constexpr std::string_view kChat = "chat_screen";

safetyhook::MidHook render_hook;
// the web ui screens draw elsewhere; the few pushed by a function of their own are named by that function
struct Pushed {
    safetyhook::MidHook hook;
    const char* name;
};
std::array<Pushed, 3> pushes{{{{}, "pause_screen"}, {{}, "realms_pending_invitations_screen"},
                               {{}, "adhoc_inprogress_screen"}}};
std::string web;
std::mutex mutex;
std::string top;
Clock::time_point top_at{};
std::atomic<Clock::rep> world_at{0};

// ScreenView: its tree, the tree's holder, then the root control and its name
std::string name_of(std::uintptr_t view) {
    const auto& layout = offsets::get().ScreenView;
    const auto tree = memory::read<std::uintptr_t>(view + layout.Tree);
    const auto holder = tree && *tree != 0 ? memory::read<std::uintptr_t>(*tree + layout.TreeHolder) : std::nullopt;
    const auto root = holder && *holder != 0 ? memory::read<std::uintptr_t>(*holder + layout.HolderRoot) : std::nullopt;
    return root && *root != 0 ? abi::read_string(*root + layout.ControlName, kMaxName) : std::string();
}

// at the render's entry, once a frame for every screen on the stack: rcx is the view. a mid hook only reads it and
// lets the game's own code run untouched, whatever else it takes
void on_render(safetyhook::Context& context) {
    std::string name = name_of(context.rcx);
    if (name.empty()) {
        return;
    }
    const auto now = Clock::now();
    if (name == kHud || name == kChat) {
        world_at.store(now.time_since_epoch().count(), std::memory_order_relaxed);
    }
    if (name == kHud) {
        return;
    }
    std::lock_guard lock(mutex);
    top = std::move(name);
    top_at = now;
}

template <std::size_t Index>
void on_push(safetyhook::Context&) {
    std::lock_guard lock(mutex);
    web = pushes[Index].name;
}

}

void install() {
    hook::mid_at(render_hook, offsets::get().ScreenView.SetupAndRender, &on_render);
    const auto& screens = offsets::get().OreUiScreens;
    hook::mid_at(pushes[0].hook, screens.Pause, &on_push<0>);
    hook::mid_at(pushes[1].hook, screens.RealmsInvitations, &on_push<1>);
    hook::mid_at(pushes[2].hook, screens.AdhocInProgress, &on_push<2>);
}

void uninstall() {
    (void)render_hook.disable();
    for (Pushed& pushed : pushes) {
        (void)pushed.hook.disable();
    }
}

std::string web_screen() {
    std::lock_guard lock(mutex);
    return web;
}

void forget_web_screen() {
    std::lock_guard lock(mutex);
    web.clear();
}

std::string current() {
    std::lock_guard lock(mutex);
    return Clock::now() - top_at < kForgotten ? top : std::string();
}

bool world_visible() {
    const Clock::time_point drawn{Clock::duration(world_at.load(std::memory_order_relaxed))};
    return drawn.time_since_epoch().count() != 0 && Clock::now() - drawn < kWorldForgotten;
}
}
