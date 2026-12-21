<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkShaderModule;

/**
 * A vertex and a fragment stage as Vulkan's shader modules, with the function each starts in.
 * Pipelines are made from them.
 */
final readonly class VulkanProgram
{
    public function __construct(
        public VkShaderModule $vertex,
        public string $vertex_entry,
        public VkShaderModule $fragment,
        public string $fragment_entry,
    ) {}
}
