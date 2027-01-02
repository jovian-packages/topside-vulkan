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
* `VulkanPaintingAPI` is one instance and device for a bridge, opened at `bringOnline()`: `VK_KHR_surface`, the platform's surface extensions and portability enumeration where listed; the device `device` names by a part of its name, else the first that is not a CPU device; `VK_KHR_swapchain` and `VK_KHR_portability_subset` where listed; `hostImageCopy` enabled where the device is 1.4 and offers it. The stencil format is the first the device renders to of `S8_UINT`, `D24_UNORM_S8_UINT`, `D32_SFLOAT_S8_UINT`. When the application asks for depth (`config.painting.depth`, read as the device is opened) it is the first of `D32_SFLOAT_S8_UINT`, `D24_UNORM_S8_UINT`, one of which Vulkan rules a device renders to; the attachment's depth is then loaded and stored between passes as its stencil is, and cleared to 1 wherever colour is cleared.[^api]
* It holds two render passes over the same three attachments, one loading and one clearing from any layout, so one pipeline serves both; the samplers; and the steps every painter makes alike: buffers, images, barriers, `update()` in pieces of 65,536 bytes, and `run()`, which submits and waits.

# A frame
* `VulkanFrame` has the painter's command pool, the buffer a frame is recorded into and a second for what must be there before any of it. `commands()` begins the frame's buffer when it first records; `finish()` submits both in one submission, the second buffer first, and waits. `place()` writes bytes into the frame's data buffer at an aligned offset, and makes a buffer twice the size when it is full.[^frame]
* `beginPass()` opens a list, `drawMesh()` adds to it, and `endPass()` writes it: each draw's values (at a multiple of `minUniformBufferOffsetAlignment`) and vertices into the data buffer, a barrier, `vkCmdBeginRenderPass`, the viewport, partial clears by `vkCmdClearAttachments`, the draws, `vkCmdEndRenderPass`. `vkCmdUpdateBuffer` may not be called inside a render pass.[^painter]
* An image, a mesh, data, index data and a new target's first clear go through `beforehand()`. In a frame they are recorded into the second buffer and cost no submission of their own; their staging buffers are let go with the frame's. Outside a frame they are submitted and waited for. Nothing a frame made is freed before the next frame begins, so nothing recorded is destroyed before it runs.

# Draws
* `VulkanPipelines` makes a descriptor layout from the draw's texture bindings: binding 0 `UNIFORM_BUFFER_DYNAMIC`, each other binding `COMBINED_IMAGE_SAMPLER`, both stages. A pipeline is kept for each distinct program, vertex layout, blend factors, write mask, stencil mode, depth compare, depth write, cull mode, winding, topology and bindings. Vulkan reads a triangle's winding in the framebuffer, as the picture is shown, so a draw's winding is Vulkan's own; a draw that culls nothing keeps counter-clockwise, which every draw had before a draw could say and the stencil's two faces go by. Depth is written only while its test is on, so a draw that writes depth and always passes has the test on. A set is allocated for a draw from a pool of 1,024, reset when the frame is done, and the set before is used again when it binds the same.[^pipelines]
* A draw binds its pipeline, its set with the block's offset as the dynamic offset, its vertex buffer and its scissor, then `vkCmdDraw`. A mesh that steps by instance starts at `firstInstance`. A draw through indices binds its index buffer and is `vkCmdDrawIndexed` from the draw's first index.
* **A target of a caller's shape** is a `VulkanShapedTarget`: an image for each colour in the format asked (`B8G8R8A8_UNORM`, `R16G16B16A16_SFLOAT`, `R8_UNORM`), the images they resolve into with four samples, one image for its stencil and, with depth, its depth, and a framebuffer over them. `VulkanPaintingAPI::shapePasses()` makes a loading and a clearing render pass for each distinct shape, kept for the device; between passes an image a draw reads rests in the layout it is read in. A pipeline is kept for the shape of the target it draws into as well, with the draw's blend on every colour. Depth is read through a view of the depth alone. The limits are the device's own: the smallest of `maxImageDimension2D` and the two framebuffer sides, and `maxColorAttachments`. A format the device does not draw into, blend and read is refused, logged.
* **Depth runs from 0 to 1** and `takesDrawState()` is true.
* **A mesh or index set from memory** is read at its address by `vkCmdUpdateBuffer` as the upload is recorded. **Written over**, inside a frame the write is recorded with the frame's commands, in order with the draws around it; outside one it runs at once.
* **Bytes that are not whole 32-bit words, or not at an offset that is one,** go into a staging buffer in whole words and are copied from it with `vkCmdCopyBuffer`, which has no such rule. A span's last 1 to 3 bytes are read as the last word of the span, so nothing past it is read, and only those bytes are copied out. A span of fewer than 4 bytes cannot be read so and is refused, logged. A frame's staging buffers are let go once the device has run it.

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
The bridge probes availability before opening a window. Set VULKAN_PREFER to cpu or gpu to rank suitable devices. VULKAN_DEVICE filters by name first.
