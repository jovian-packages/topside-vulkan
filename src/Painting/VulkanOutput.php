<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkBuffer;
use VkImageBlit;
use VkCommandBuffer;
use VkBufferImageCopy;
use VkImageToMemoryCopy;
use VkCopyImageToMemoryInfo;
use VkHostImageLayoutTransitionInfo;
use Surface\Contracts\Drawing\PixelMemory;

/**
 * Where a painter's resolved frame goes: into another target, into the buffer mapped behind memory
 * the painter lent, into an address the caller gave, or onto a window. Each answers null when it was
 * recorded or done, or why not.
 */
final class VulkanOutput
{
    public function __construct(
        private readonly VulkanPaintingAPI $api,
        private readonly VulkanFrame $frame,
    ) {}

    /**
     * Copies regions of one target's resolved image to the same places in another's. A pass ends in a
     * resolve, so the resolved image is what was drawn, and a copy is only ever read.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $regions
     */
    public function copy(VulkanTarget $from, VulkanTarget $into, array $regions): ?string
    {
        $commands = $this->frame->commands();

        if (is_null($commands)) {
            return 'its commands are gone';
        }

        $read = VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT | VK_PIPELINE_STAGE_COLOR_ATTACHMENT_OUTPUT_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [], 0, [], 2, [
            $this->api->barrier($from->resolved, $read, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_COLOR_ATTACHMENT_WRITE_BIT, VK_ACCESS_TRANSFER_READ_BIT),
            $this->api->barrier($into->resolved, $read, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_ACCESS_SHADER_READ_BIT, VK_ACCESS_TRANSFER_WRITE_BIT),
        ]);
        vkCmdCopyImage(
            $commands, $from->resolved, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $into->resolved, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL,
            count($regions), array_map(VulkanShapes::imageCopy(...), $regions),
        );
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT, 0, 0, [], 0, [], 2, [
            $this->api->barrier($from->resolved, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $read, VK_ACCESS_TRANSFER_READ_BIT, VK_ACCESS_SHADER_READ_BIT),
            $this->api->barrier($into->resolved, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, $read, VK_ACCESS_TRANSFER_WRITE_BIT, VK_ACCESS_SHADER_READ_BIT),
        ]);

        return null;
    }

    /**
     * The frame into the buffer mapped behind memory the painter lent, laid out by the memory's pitch;
     * then the frame's commands run.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $regions
     */
    public function toLent(VulkanTarget $target, VkBuffer $buffer, PixelMemory $memory, array $regions): ?string
    {
        $commands = $this->frame->commands();

        if (is_null($commands)) {
            return 'its commands are gone';
        }

        $copies = [];

        foreach ($regions as [$x, $y, $width, $height]) {
            $copy = new VkBufferImageCopy();
            $copy->bufferOffset = ($y * $memory->pitch) + ($x * 4);
            $copy->bufferRowLength = intdiv($memory->pitch, 4);
            $copy->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $copy->imageSubresource->layerCount = 1;
            [$copy->imageOffset->x, $copy->imageOffset->y] = [$x, $y];
            [$copy->imageExtent->width, $copy->imageExtent->height, $copy->imageExtent->depth] = [$width, $height, 1];
            $copies[] = $copy;
        }

        $this->reading($commands, $target, true);
        vkCmdCopyImageToBuffer($commands, $target->resolved, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $buffer, count($copies), $copies);
        $this->reading($commands, $target, false);
        $ran = $this->frame->finish();

        return ($ran === VK_SUCCESS) ? null : "Vulkan refused its frame's commands, VkResult {$ran}";
    }

    /**
     * The frame to an address the caller gave: copied into an image the host reads from, the frame's
     * commands run, then the host copies that image out row by row of the memory's pitch.
     *
     * @param list<array{0: int, 1: int, 2: int, 3: int}> $regions
     */
    public function toGiven(VulkanTarget $target, PixelMemory $memory, array $regions): ?string
    {
        $commands = $this->frame->commands();
        $refusal = is_null($commands) ? 'its commands are gone' : $this->readback($target);

        if (!is_null($refusal)) {
            return $refusal;
        }

        $this->reading($commands, $target, true);
        vkCmdCopyImage(
            $commands, $target->resolved, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $target->readback, VK_IMAGE_LAYOUT_GENERAL,
            count($regions), array_map(VulkanShapes::imageCopy(...), $regions),
        );
        $this->reading($commands, $target, false);
        $ran = $this->frame->finish();

        if ($ran !== VK_SUCCESS) {
            return "Vulkan refused its frame's commands, VkResult {$ran}";
        }

        $copies = [];

        foreach ($regions as [$x, $y, $width, $height]) {
            $copy = new VkImageToMemoryCopy();
            $copy->pHostPointer = $memory->address + ($y * $memory->pitch) + ($x * 4);
            $copy->memoryRowLength = intdiv($memory->pitch, 4);
            $copy->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $copy->imageSubresource->layerCount = 1;
            [$copy->imageOffset->x, $copy->imageOffset->y] = [$x, $y];
            [$copy->imageExtent->width, $copy->imageExtent->height, $copy->imageExtent->depth] = [$width, $height, 1];
            $copies[] = $copy;
        }

        $info = new VkCopyImageToMemoryInfo();
        $info->srcImage = $target->readback;
        $info->srcImageLayout = VK_IMAGE_LAYOUT_GENERAL;
        $info->regionCount = count($copies);
        $info->pRegions = $copies;
        $copied = vkCopyImageToMemory($this->api->device(), $info);

        return ($copied === VK_SUCCESS) ? null : "Vulkan copied no frame to memory, VkResult {$copied}";
    }

    /**
     * The frame onto the window: blitted into the swapchain image Vulkan hands over, the frame's
     * commands run, and the image presented. A swapchain the surface has outgrown is made again.
     */
    public function show(VulkanTarget $target, VulkanWindow $window): ?string
    {
        $commands = $this->frame->commands();

        if (is_null($commands)) {
            return 'its commands are gone';
        }

        $acquired = $window->acquire($result);

        if (is_null($acquired) && ($result === VK_ERROR_OUT_OF_DATE_KHR) && is_null($window->rebuild($target->width, $target->height))) {
            $acquired = $window->acquire($result);
        }

        if (is_null($acquired)) {
            $this->frame->finish();

            return "Vulkan handed over no swapchain image, VkResult {$result}";
        }

        [$index, $image, $may_write, $ready] = $acquired;
        $same = ($window->width() === $target->width) && ($window->height() === $target->height);
        $blit = new VkImageBlit();
        $blit->srcSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $blit->srcSubresource->layerCount = 1;
        $blit->dstSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $blit->dstSubresource->layerCount = 1;
        $blit->srcOffsets = [VulkanShapes::offset(0, 0, 0), VulkanShapes::offset($target->width, $target->height, 1)];
        $blit->dstOffsets = [VulkanShapes::offset(0, 0, 0), VulkanShapes::offset($window->width(), $window->height(), 1)];

        $this->reading($commands, $target, true);
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_TOP_OF_PIPE_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [], 0, [], 1, [
            $this->api->barrier($image, VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT),
        ]);
        vkCmdBlitImage(
            $commands, $target->resolved, VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL, $image, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL,
            1, [$blit], $same ? VK_FILTER_NEAREST : VK_FILTER_LINEAR,
        );
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_BOTTOM_OF_PIPE_BIT, 0, 0, [], 0, [], 1, [
            $this->api->barrier($image, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_PRESENT_SRC_KHR, VK_ACCESS_TRANSFER_WRITE_BIT, 0),
        ]);
        $this->reading($commands, $target, false);
        $ran = $this->frame->finish([$may_write], [$ready]);

        if ($ran !== VK_SUCCESS) {
            return "Vulkan refused its frame's commands, VkResult {$ran}";
        }

        $presented = $window->present($index);

        if (in_array($presented, [VK_SUBOPTIMAL_KHR, VK_ERROR_OUT_OF_DATE_KHR], true) || ($result === VK_SUBOPTIMAL_KHR)) {
            // The surface changed under the swapchain: the frames after this one get a new one.
            return $window->rebuild($target->width, $target->height);
        }

        return ($presented === VK_SUCCESS) ? null : "Vulkan presented nothing, VkResult {$presented}";
    }

    /**
     * Moves a target's resolved image to where a transfer reads it, or back to where it is sampled.
     */
    private function reading(VkCommandBuffer $commands, VulkanTarget $target, bool $begins): void
    {
        $sampled = VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;
        $read = VK_IMAGE_LAYOUT_TRANSFER_SRC_OPTIMAL;

        if ($begins) {
            vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT | VK_PIPELINE_STAGE_COLOR_ATTACHMENT_OUTPUT_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [], 0, [], 1, [
                $this->api->barrier($target->resolved, $sampled, $read, VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_COLOR_ATTACHMENT_WRITE_BIT, VK_ACCESS_TRANSFER_READ_BIT),
            ]);
        } else {
            vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT, 0, 0, [], 0, [], 1, [
                $this->api->barrier($target->resolved, $read, $sampled, VK_ACCESS_TRANSFER_READ_BIT, VK_ACCESS_SHADER_READ_BIT),
            ]);
        }
    }

    /**
     * The image a frame is copied into for the host to read, made once for a target and moved by the
     * host into the layout it copies from.
     */
    private function readback(VulkanTarget $target): ?string
    {
        if (!is_null($target->readback)) {
            return null;
        }

        $made = $this->api->image(
            VK_FORMAT_B8G8R8A8_UNORM, $target->width, $target->height, VK_SAMPLE_COUNT_1_BIT,
            VK_IMAGE_USAGE_TRANSFER_DST_BIT | VK_IMAGE_USAGE_HOST_TRANSFER_BIT, VK_IMAGE_ASPECT_COLOR_BIT,
        );

        if (is_null($made)) {
            return 'Vulkan made no image for the host to copy its frames from';
        }

        $transition = new VkHostImageLayoutTransitionInfo();
        $transition->image = $made[0];
        $transition->oldLayout = VK_IMAGE_LAYOUT_UNDEFINED;
        $transition->newLayout = VK_IMAGE_LAYOUT_GENERAL;
        $transition->subresourceRange->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $transition->subresourceRange->levelCount = 1;
        $transition->subresourceRange->layerCount = 1;
        $moved = vkTransitionImageLayout($this->api->device(), 1, [$transition]);

        if ($moved !== VK_SUCCESS) {
            vkDestroyImageView($this->api->device(), $made[2], 0);
            vkDestroyImage($this->api->device(), $made[0], 0);
            vkFreeMemory($this->api->device(), $made[1], 0);

            return "Vulkan's host could not ready the image its frames are copied from, VkResult {$moved}";
        }

        [$target->readback, $target->readback_memory, $target->readback_view] = $made;

        return null;
    }
}
