<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkImage;
use VkImageView;
use VkDeviceMemory;

/**
 * An image's pixels on the device, ready to be sampled.
 */
final readonly class VulkanTexture
{
    public function __construct(
        public VkImage $image,
        public VkDeviceMemory $memory,
        public VkImageView $view,
    ) {}
}
