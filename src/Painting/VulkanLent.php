<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkBuffer;
use VkDeviceMemory;

/**
 * Where a buffer is read back to: a buffer mapped at an address, and the number of the start() that
 * copies into it.
 */
final readonly class VulkanLent
{
    public function __construct(
        public VkBuffer $buffer,
        public VkDeviceMemory $memory,
        public int $address,
        public int $bytes,
        public int $start,
    ) {}
}
