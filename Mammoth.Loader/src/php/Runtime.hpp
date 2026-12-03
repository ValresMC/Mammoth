#pragma once

#include <cstdint>
#include <filesystem>
#include <initializer_list>
#include <optional>
#include <span>
#include <string>
#include <string_view>

#include "php/Sapi.h"

// window thread only: php's state is a plain global, see Compat.h
namespace mammoth::php {

// same ids as Mammoth.API/src/mammoth/native/NativeEvent.php
enum class Event : int {
    KeyPress = 0,
    KeyHeld = 1,
    KeyRelease = 2,
    PlayerTurn = 3,
    DataPacketReceive = 4,
    DataPacketSend = 5,
    MouseButton = 6,
    MouseScroll = 7,
    ChatSend = 8,
    ChatReceive = 9,
    PlayerInteract = 10,
    BlockBreak = 11,
    PlayerAttack = 12,
    BlockPlace = 13,
    // the scheduler's heartbeat, not an event plugins see
    Tick = 14,
    Render = 15,
    // a request from the desktop app, answered through the replacement
    AppCommand = 16,
    BlockChanged = 17,
    ResourcePackPacket = 18,
    CommandRequest = 19,
    AvailableCommands = 20,
    Count,
};

// what the framework's native functions do in the game
struct Bindings {
    void (*send_message)(std::string_view text);
    bool (*in_world)();
    bool (*grab_cursor)();
    bool (*release_cursor)();
    // only asks: php can't be stopped from inside a php call
    void (*uninject)();
    bool (*send_packet)(std::string_view buffer);
    // same values as Mammoth.API/src/mammoth/Session.php
    int (*session)();
    bool (*playing)();
    const char* (*game_version)();
    // mammoth\unsafe
    std::uintptr_t (*game_base)();
    bool (*memory_read)(std::uintptr_t address, std::span<std::byte> out);
    bool (*memory_write)(std::uintptr_t address, std::span<const std::byte> bytes);
    std::uint64_t (*call)(std::uintptr_t address, std::span<const std::uint64_t> arguments);
    int (*hook_add)(std::uintptr_t address);
    void (*hook_remove)(int id);
    const char* (*imgui)(int op, const MammothValue* arguments, std::size_t count, const MammothValue** results,
                         std::size_t* result_count);
    const char* (*player)(int op, const MammothValue* arguments, std::size_t count, const MammothValue** results,
                          std::size_t* result_count);
};

class Argument {
public:
    Argument(std::int64_t integer);
    Argument(double number);
    // the bytes must outlive the dispatch
    Argument(std::string_view text);

private:
    friend bool dispatch(Event event, std::initializer_list<Argument> arguments);

    enum class Type {
        Integer,
        Float,
        String,
    };

    Type type_;
    std::int64_t integer_ = 0;
    double number_ = 0.0;
    std::string_view text_;
};

// php_dir holds php.ini, ext/ and the libraries the extensions need
bool start(const std::filesystem::path& php_dir, const Bindings& bindings);
bool execute(const std::filesystem::path& script);
// runs the framework's shutdown functions, so plugins are disabled first
void stop();
bool restart_request();

// any thread; false while no plugin handles the event, so it is never built
bool listening(Event event);

// before start(): an event whose game code changed in this build is never raised
void set_available(Event event, bool available);

// the thread php started on, the only one dispatch may run on
bool on_php_thread();

// true when a plugin cancelled the event
bool dispatch(Event event, std::initializer_list<Argument> arguments);

// php thread; the plugin's hook reads and may change the registers
void run_hook(int id, std::span<std::int64_t> registers);

// the packet bytes or chat text a plugin set during the last dispatch, if any
std::optional<std::string> take_replacement();

}
