<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkImage;
use VkImageView;
use VkFramebuffer;
use VkDeviceMemory;

/**
 * What a painter draws into: 4-sample colour and stencil images kept between passes, the colour they
 * resolve into at each pass's end, which is what is sampled, copied, shown and read, and the
 * framebuffer over the three. A target read into memory the caller gave also has an image the host
 * copies out of.
 */
final class VulkanTarget
{
    /** The image a frame is copied into for the host to read, made when a frame is first read so. */
    public ?VkImage $readback = null;
    public ?VkDeviceMemory $readback_memory = null;
    public ?VkImageView $readback_view = null;

    /**
     * @param list<VkDeviceMemory> $memories
     * @param list<VkImageView> $views
     */
    public function __construct(
        public readonly int $width,
        public readonly int $height,
        public readonly VkImage $colour,
        public readonly VkImage $stencil,
        public readonly VkImage $resolved,
        public readonly VkImageView $resolved_view,
        public readonly VkFramebuffer $framebuffer,
        public readonly array $memories,
        public readonly array $views,
        public readonly bool $shown = false,
    ) {}
}
