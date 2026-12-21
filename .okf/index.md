---
okf_version: "0.2"
---

# jovian/topside-vulkan

* [Painter](architecture/painter.md) - VulkanPainter fills topside's shader painter hooks with ext-vulkan: one device for a bridge, bytes in by vkCmdUpdateBuffer, a pass recorded then written, a descriptor layout from each draw, frames into a mapped buffer or out by a host image copy, a swapchain on a handle.

# Runbooks

* [Testing](runbooks/testing.md) - Verify mapped memory, caller-owned buffers, native shader and text fixtures, the Linux painting thread, window presentation and CI.
