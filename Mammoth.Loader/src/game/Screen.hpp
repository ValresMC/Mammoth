#pragma once

#include <string>

// the screen over the world: every screen the game draws hands over its root control, named like inventory_screen
namespace mammoth::game::screen {

// only if the render's code matches this build
void install();
void uninstall();

// any thread: the screen drawn over the hud lately, empty while only the hud is
std::string current();

// any thread: the hud or chat was drawn recently
bool world_visible();

// the last web ui screen the game pushed through a function naming it, like pause_screen; it stays until forgotten,
// the game doesn't say when it closes
std::string web_screen();
void forget_web_screen();

}
