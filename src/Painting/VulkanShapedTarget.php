<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkImage;
use VkImageView;
use VkRenderPass;
use VkFramebuffer;
use VkDeviceMemory;

/**
 * A target of a caller's own shape: an image for each colour a draw writes, the images they resolve
 * into when it has four samples, one image for its stencil and, with depth, its depth, the two
 * render passes made for those formats, and the framebuffer over them all.
 */
final readonly class VulkanShapedTarget
{
    /**
     * @param list<int> $formats the VkFormat of each colour
     * @param list<VulkanRead> $read what a draw binds to read each colour
     * @param list<array{0: VkImage, 1: VkDeviceMemory, 2: VkImageView}> $images every image made for it
     */
    public function __construct(
        public int $width,
        public int $height,
        public int $samples,
        public array $formats,
        public int $depth_format,
        public bool $depth,
        public bool $reads_depth,
        public VkRenderPass $loading,
        public VkRenderPass $clearing,
        public VkFramebuffer $framebuffer,
        public array $read,
        public ?VulkanRead $depth_read,
        public array $images,
        public ?VkImageView $depth_view,
    ) {}

    /**
     * What a pipeline that draws into it is made for.
     */
    public function signature(): string
    {
        return VulkanPaintingAPI::shapeKey($this->formats, $this->depth_format, $this->depth, $this->reads_depth, $this->samples);
    }
}
