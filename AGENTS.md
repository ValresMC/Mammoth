# AGENTS.md

Instructions for AI coding agents working in the Mammoth repository.

If you are a human, read [CONTRIBUTING.md](CONTRIBUTING.md) instead. It is the authoritative document, and where
the two disagree, CONTRIBUTING.md wins.

---

## The project

Mammoth loads PHP plugins into the Minecraft: Bedrock Edition client on Windows. A native DLL is injected into
the game, hooks its functions and embeds the PHP interpreter; plugins use the PocketMine-MP plugin format.

- **Languages:** C++23 for the loader and launcher, C17 for the PHP SAPI, PHP 8.4 for the framework.
- **Toolchain:** MinGW-w64 (GCC), cross-compiled from macOS or built in MSYS2 UCRT64. Not MSVC.
- **Build system:** CMake, dependencies pulled with `FetchContent` (PHP 8.4 ZTS x64, SafetyHook).
- **Platforms:** the Windows game, natively or through Wine on macOS.
- **Branches:** pull requests target `main`.
- **License:** LGPL-3.0.

---

## Required reading

| File                               | Read it for                                                        |
|------------------------------------|--------------------------------------------------------------------|
| [CONTRIBUTING.md](CONTRIBUTING.md) | **Mandatory.** Contribution rules, AI disclosure, closing reasons. |
| [README.md](README.md)             | Project overview and the plugin format.                            |

---

## Commands

| Task                | Command                                                         |
|---------------------|-----------------------------------------------------------------|
| Build               | `./build.sh`                                                    |
| Test the PHP API    | `composer install`, then `vendor/bin/phpunit`                   |
| Load into the game  | `Mammoth.Tools/wine/launch.sh` on macOS, `build/dist/MammothLauncher.exe` on Windows |
| Take it out again   | the same with `--uninject`                                      |
| Run the app on a build | `MAMMOTH_HOME=build/dist build/macos/Mammoth.App/Mammoth.app/Contents/MacOS/Mammoth` |
| Port to a new build | `uv run --with pefile --with capstone Mammoth.Tools/offsets/update.py [new exe]`, then read the self check in the log |
| Reload after a change | `Mammoth.Tools/wine/launch.sh --reload`, `/-reload` in game, or Reload in the app |
| Refresh fingerprints | `uv run --with pefile Mammoth.Tools/offsets/fingerprint.py Mammoth.Loader/offsets/<version>.json <exe>` |

A change that does not compile is worse than no change.

---

## Layout

```
Mammoth.Loader/                 Mammoth.dll
  src/Entry.cpp, Loader.cpp     injection entry and lifetime
  src/game/                     the game: image, memory, hooks, chat, network, world, entities
  src/game/abi/                 MSVC layouts the game uses (std::string, shared_ptr, NonOwnerPointer)
  src/php/                      embedded PHP: C++ facade, C SAPI, MinGW shims for PHP's headers
  src/unsafe/                   raw memory, calls and hooks plugins can use
  src/link/                     the app's tcp link on 127.0.0.1:47200, json lines answered by the PHP framework
  offsets/<version>.json        every address, per game version; all are compiled in, the running build picks its own
  cmake/                        PHP, SafetyHook, offsets header
Mammoth.Launcher/src/           MammothLauncher.exe
Mammoth.App/                    the desktop app, Dear ImGui on GLFW and OpenGL, macOS and Windows
  src/core/                     the data folder, plugins, log tail, the link to the game
  src/ui/                       theme, hand drawn widgets, the window and its pages
  src/platform/                 what differs per OS, one file in macos/ and one in windows/
Mammoth.Libraries/              vendored Dear ImGui, stb_image, Inter
Mammoth.API/                    PHP API, shipped as source
  tests/                        PHPUnit tests; tests/native.php fakes the loader's functions
Mammoth.Examples/               example plugins
Mammoth.Tools/                  toolchain, offsets and php import tools, wine scripts
```

Headers sit next to their sources. There is no public C++ API: plugins are PHP.

---

## Hard rules

1. **Never invent offsets.** Every RVA, field offset and vtable slot lives in `Mammoth.Loader/offsets/<version>.json` with an
   `about` saying what it is, and was verified in the game executable. If you can't verify one, say so.
2. **Never invent APIs.** Before calling a function or a game object member, confirm it exists with that exact
   signature, in this codebase or in the executable.
3. **PHP runs on the game window's thread only.** Its thread cache is a plain global under MinGW (see `php/Compat.h`).
4. **PHP's headers are only included from C files** built by the `php_bridge` target. C++ goes through `Sapi.h`.
5. **A fatal PHP error must never cross C++ frames**: every call into PHP sits inside `zend_try`.
6. **One logical change per branch.** Report unrelated problems you notice instead of fixing them.
7. **No repository-wide reformatting** and no refactors outside the task.
8. **No new dependencies** without an issue first.
9. **No dead code** and no debug logging left in the diff.
10. **Never commit a game executable** or anything copied from one.
11. **Do not commit, push or open a pull request** unless the human explicitly asks.

---

## Best practices

- **Match the surrounding file** and run `clang-format`. Nothing is folded onto one line.
- **Search before writing.** Look for an existing helper first.
- **Prefer early returns** over nested conditions.
- **Read game memory through `game::memory::read`** when a pointer comes from the game.
- **Check before hooking.** A function is only hooked once its fingerprint matched.
- **Know the hot paths.** The tick and render hooks run every frame: no allocations or scans there without reason.

---

## Code comments

A comment says why: a game quirk, an ABI detail, a choice that isn't obvious. If deleting it loses nothing,
delete it.

- **Where:** non-obvious algorithms, platform requirements, thread-safety and lifetime rules, ABI layouts.
- **Density:** a file with none is fine. No doc block on every function, no section banners, nothing that repeats a
  name.
- **Tone:** short fragments, lowercase, no final period. One line, two at most.
- **Drop:** narration, history, commented-out code, authors, dates, apologies and hedging.
- A wrong comment is worse than none: fix it or delete it.

```cpp
// rcx is the local player at the entry
// the game copies what it keeps, the buffer stays ours
// gcc ignores __declspec(thread): php's cache is a plain global
```

---

## Testing

**You probably cannot verify the game.** Unless you can load the build into a running game and see the result,
never write "tested in game". Hand the human a concrete test plan instead: what to do, what to look for and what
would mean failure.

---

## What you must tell your human

1. **Your exact model name and version**, and which parts of the work you did.
2. **A test plan**, or exactly what you ran.
3. **Anything you were unsure about**: an offset you could not fully verify, a build you could not run.

---

## Working style

- Read before you write.
- Prefer the smallest change that fixes the problem.
- When the task is ambiguous, ask instead of guessing.
- If you cannot do part of the task, say which part and why.
