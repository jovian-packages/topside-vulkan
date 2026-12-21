---
type: Module
title: Painter
description: VulkanPainter, Painting's vulkan library painter, with its device, frame, pipelines, output and window classes.
resource: src/Painting/VulkanPainter.php
tags: [vulkan, painting, shaders, spirv]
status: draft
generated: { by: claude-fable/5.2, at: 2026-12-17T20:00:00-05:00 }
sources:
  - id: painter
    resource: src/Painting/VulkanPainter.php
    title: VulkanPainter
  - id: api
    resource: src/Painting/VulkanPaintingAPI.php
    title: VulkanPaintingAPI
  - id: frame
    resource: src/Painting/VulkanFrame.php
    title: VulkanFrame
  - id: pipelines
    resource: src/Painting/VulkanPipelines.php
    title: VulkanPipelines
  - id: output
    resource: src/Painting/VulkanOutput.php
    title: VulkanOutput
  - id: window
    resource: src/Painting/VulkanWindow.php
    title: VulkanWindow
  - id: bridge
    resource: src/Painting/VulkanPaintingBridge.php
    title: VulkanPaintingBridge
---
# Role
* Topside's `ShaderPainter` turns the fifteen drawing commands, and a caller's meshes, into passes and draws. `VulkanPainter` fills its hooks with ext-vulkan; it holds no shader.[^painter]

# Device
* `VulkanPaintingAPI` is one instance and device for a bridge, opened at `bringOnline()`: `VK_KHR_surface`, the platform's surface extensions and portability enumeration where listed; the device `device` names by a part of its name, else the first that is not a CPU device; `VK_KHR_swapchain` and `VK_KHR_portability_subset` where listed; `hostImageCopy` enabled where the device is 1.4 and offers it. The stencil format is the first the device renders to of `S8_UINT`, `D24_UNORM_S8_UINT`, `D32_SFLOAT_S8_UINT`.[^api]
* It holds two render passes over the same three attachments, one loading and one clearing from any layout, so one pipeline serves both; the samplers; and the steps every painter makes alike: buffers, images, barriers, `update()` in pieces of 65,536 bytes, and `run()`, which submits and waits.

# A frame
* `VulkanFrame` has the painter's command pool, the buffer a frame is recorded into and a second for what runs at once. `commands()` begins the frame's buffer when it first records; `finish()` submits it and waits. `place()` writes bytes into the frame's data buffer at an aligned offset, and makes a buffer twice the size when it is full.[^frame]
* `beginPass()` opens a list, `drawMesh()` adds to it, and `endPass()` writes it: each draw's values (at a multiple of `minUniformBufferOffsetAlignment`) and vertices into the data buffer, a barrier, `vkCmdBeginRenderPass`, the viewport, partial clears by `vkCmdClearAttachments`, the draws, `vkCmdEndRenderPass`. `vkCmdUpdateBuffer` may not be called inside a render pass.[^painter]
* An image, a mesh and a new target's first clear run at once through `atOnce()`.

# Draws
* `VulkanPipelines` makes a descriptor layout from the draw's texture bindings: binding 0 `UNIFORM_BUFFER_DYNAMIC`, each other binding `COMBINED_IMAGE_SAMPLER`, both stages. A pipeline is kept for each distinct program, vertex layout, blend factors, write mask, stencil mode, topology and bindings. A set is allocated for a draw from a pool of 1,024, reset when the frame is done, and the set before is used again when it binds the same.[^pipelines]
* A draw binds its pipeline, its set with the block's offset as the dynamic offset, its vertex buffer and its scissor, then `vkCmdDraw`. A mesh that steps by instance starts at `firstInstance`.

# Out
* `VulkanOutput` copies one target's resolved image into another's, reads a frame into the buffer mapped behind lent memory with `vkCmdCopyImageToBuffer`, or, for given memory, copies it into an image kept in `GENERAL` and has the host copy that out with `vkCopyImageToMemory`.[^output]
* `prepare()` refuses given memory on a device without host image copies, with the reason logged.
* `VulkanWindow` makes the surface on a handle (`vkCreateXlibSurfaceKHR`, `vkCreateWaylandSurfaceKHR`, or `vkCreateMetalSurfaceEXT` on the handle's Metal layer or one added beneath a Cocoa layer at the host's scale, inside a `CATransaction`) and a FIFO swapchain at the surface's extent, made again when the surface changes. `show()` blits the resolved image into the acquired image and presents it.[^window]

# Threads
* `leavesMainThread()` is true and `leavesProcess()` false.[^bridge]

[^painter]: VulkanPainter
[^api]: VulkanPaintingAPI
[^frame]: VulkanFrame
[^pipelines]: VulkanPipelines
[^output]: VulkanOutput
[^window]: VulkanWindow
[^bridge]: VulkanPaintingBridge
