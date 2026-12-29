<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkImageView;

/**
 * What a draw binds to read one colour, or the depth, of a target of a caller's own shape: the view,
 * and the layout its image is in between passes.
 */
final readonly class VulkanRead
{
    public function __construct(
        public VkImageView $view,
        public int $layout,
    ) {}
}
