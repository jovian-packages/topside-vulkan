# Log

## 2026-12-26

* **0.12.1**: CI has three jobs, Sequoia, Noble Arm64 and Noble x86, each with all six PHPs. The extensions come from brew and apt. The suite passed on all six PHPs on a Mac, the thread tests included on ZTS; both Noble jobs passed. On the self-hosted Sequoia runner, a virtual machine, PHP crashed at the start of the suite on all six PHPs. The Sequoia job now uses Mesa's Lavapipe, as ext-vulkan's own CI does, and the suite passed on it on all six PHPs on a Mac. [testing](runbooks/testing.md)

## 2026-12-21

* **Native fixtures** use glslang, Blend2D and POSI directly. The separate window test uses AppKit and Metal. The fnk Pi passed the llvmpipe and V3D paths on PHP 8.4, 8.5 and 8.6 NTS and on 8.6 ZTS. MoltenVK passed the offscreen suite on PHP 8.4 NTS. The three Ubuntu jobs require host image copy support on llvmpipe. See [testing](runbooks/testing.md).

* **0.12.0**: promoted to topside's 0.12 line: every requirement and the branch alias at 0.12, Pest 5, CI on the 0.12.x branches. The suite had no performance tests to remove.

## 2026-12-17

* **Text**: the suite draws a line Blend2D set and compares it with Blend2D's own frame, within 1 in 255. Passes on MoltenVK on the Mac and llvmpipe on `fnk`, inline and on a painting thread; skipped on V3D, which takes no given memory. [testing](runbooks/testing.md)
* **0.11.6**: the `vulkan` painting library for topside's Painting, on ext-vulkan. `VulkanPainter` extends topside's `ShaderPainter`. One instance and device for a bridge; a pass is a list until it ends, then its bytes go in by `vkCmdUpdateBuffer` and the render pass after them; a descriptor layout comes from each draw; a frame is read into a buffer kept mapped, or to a given address by a host image copy. [painter](architecture/painter.md)
* Tests, with topside's `RoleShaders` from GLSL 450 through `glslang`. Devices with host image copies pass the scenes, the raw door and lent memory: MoltenVK on the Mac (Apple M1 Pro, 1.4.357) with the thread route, 4 passed; llvmpipe on `fnk` with the thread route, 4 passed; NVIDIA on `gamingpc` (RTX 5070 Ti, 1.4.329) and on `jetson-zts` (Tegra Orin), 3 passed each with the thread test skipped for want of ext-parallel. Devices without them pass lent memory and the refusal of given memory, 2 each: V3D 7.1.7.0 on `fnk` and RADV on `gamingpc`. [testing](runbooks/testing.md)
* **On a panel**: the gauge application with `painting.default` `vulkan` on the Mac, on a painting thread, presented on a 240×240 GC9A01 over an FT232H at 30 MHz through `pixman,lvgl`. 20 s: 1187 of 1193 ticks painted and presented, 59.3 frames a second, 6 skipped while a frame was in flight. Submit to painted: avg 5.48, p50 5.38, p95 6.07 ms. Mux and send: avg 5.01, p50 4.38, p95 10.80 ms. The frames are read from the memory the painter lends.
* **On a window**: `tests/Feature/VulkanOnWindowTest.php` passed on the Mac, Homebrew PHP 8.4 ZTS, MoltenVK: one AppKit window staged with a `ShaderSurface`, a Metal layer of the painter's own added beneath the content view's layer, a Vulkan surface and a FIFO swapchain made on it, two frames blitted and presented, and the layer taken out at release with nothing logged. The test asserts what the painter and Vulkan report, not the pixels on the glass. [testing](runbooks/testing.md)
* `jetson-zts` needed Vulkan headers and loader 1.4.309 built into `/usr/local`, as `gamingpc` has them: Ubuntu 24.04 ships 1.3.275 and ext-vulkan needs 1.4.309.
* Created the bundle. README, SECURITY.md and AGENTS.md in the house style; `.github/workflows/tests.yml`.
