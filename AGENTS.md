# Agent guidance — jovian/topside-vulkan

1. **Read [`.okf/index.md`](.okf/index.md) first.** Open only the concepts the change touches.
2. **The contract is Topside's** (`Surface\Painting\Shading\ShaderPainter` and its hooks, `Surface\Contracts\Painting\Shading\*`). Ask before assuming a change to it. The design is topside's `designs/painting-vulkan.md`.
3. **This package ships no shaders.** A painter draws with the shaders of the sets it is handed, as SPIR-V, under the name config gives (`spirv`). It compiles nothing.
4. **Bytes move by Vulkan's own commands.** `vkCmdUpdateBuffer` in, through a staging buffer and `vkCmdCopyBuffer` when they are not whole 32-bit words at an offset that is one, a mapped buffer or `vkCopyImageToMemory` out. No pixel, vertex or value is copied by PHP, and nothing is ever converted.
5. **A pass is recorded, then written.** `vkCmdUpdateBuffer` may not be called inside a render pass, so `drawMesh()` adds to a list and `endPass()` writes the bytes, then the render pass. An upload and a new target's first clear run at once in a second command buffer.
6. **Given memory needs a host image copy.** A device without one refuses a painter prepared into given memory, logged; its painter lends memory. Never work around it.
7. **A descriptor layout comes from the draw**: binding 0 a dynamic uniform buffer, a combined image sampler at each binding the draw brings a texture at. PHP reads no SPIR-V.
8. **One device for a bridge**, chosen at `bringOnline()`: `painting.libraries.vulkan.device` by a part of its name, else the first that is not a CPU device. A painter has a command pool of its own. `leavesMainThread()` is true, `leavesProcess()` false.
9. **Package independence.** Use Surface, Voyager and ext-vulkan. Only macOS windows need ext-appkit and ext-metal. Keep sibling Jovian packages out of Composer, fixtures and CI. Use the native extension stubs and ask Angel before changing extension bindings.
10. **Tests.** Follow [the runbook](.okf/runbooks/testing.md) in a disposable copy. Exercise devices with and without host image copies. Keep the mapped-memory test unconditional. Preserve shared scenes, text comparison, custom draws and thread routing. Avoid machine-specific assertions and performance thresholds. Run the separate single-window test alone with Angel's go-ahead.
11. **CI.** Keep three jobs, Sequoia, Noble Arm64 and Noble x86, each with PHP 8.4, 8.5 and 8.6, NTS and ZTS. Take the extensions from brew and apt. Verify Vulkan, glslang, Blend2D and POSI, then confirm the device, llvmpipe on Noble, supports host image copies. Preserve exact-commit reuse on main, branch-only pushes and cancellation of superseded runs.
12. **House files.** Keep vendor files, lock files and scratch files out of the checkout. Update the README, relevant knowledge notes and timestamps, log and security model when behaviour changes.
13. **Version** 0.12.2, Topside's line.
