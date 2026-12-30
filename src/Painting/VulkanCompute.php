<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkShaderModule;

/**
 * A compute stage as Vulkan's shader module, with the function it starts in. Pipelines are made from it.
 */
final readonly class VulkanCompute
{
    public function __construct(
        public VkShaderModule $module,
        public string $entry,
    ) {}
}
