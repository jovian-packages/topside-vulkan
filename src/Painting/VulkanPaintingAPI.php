<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkImage;
use VkQueue;
use VkBuffer;
use VkDevice;
use VkSampler;
use VkFence;
use VkInstance;
use VkImageView;
use VkRenderPass;
use VkSubmitInfo;
use VkClearValue;
use VkCommandPool;
use VkDeviceMemory;
use VkCommandBuffer;
use VkPhysicalDevice;
use VkClearColorValue;
use VkFenceCreateInfo;
use VkImageCreateInfo;
use VkApplicationInfo;
use VkBufferCreateInfo;
use VkDeviceCreateInfo;
use VkSubpassDependency;
use VkSubpassDescription;
use VkSamplerCreateInfo;
use VkExtensionProperties;
use VkImageMemoryBarrier;
use VkInstanceCreateInfo;
use VkMemoryAllocateInfo;
use VkAttachmentReference;
use VkRenderPassBeginInfo;
use VkBufferMemoryBarrier;
use VkImageViewCreateInfo;
use VkAttachmentDescription;
use VkCommandPoolCreateInfo;
use VkDeviceQueueCreateInfo;
use VkRenderPassCreateInfo;
use VkClearDepthStencilValue;
use VkCommandBufferBeginInfo;
use VkPhysicalDeviceFeatures2;
use VkCommandBufferAllocateInfo;
use VkPhysicalDeviceHostImageCopyFeatures;
use Surface\Painting\PaintingAPI;
use Surface\Contracts\Drawing\Commands\Spread;
use Surface\Contracts\Drawing\Commands\ImageFilter;

/**
 * One Vulkan instance and device, shared by the painters of a bridge: the physical device chosen, one
 * graphics queue, the two render passes every target is drawn through, the samplers, and the small
 * steps every painter makes the same way. A painter keeps its own command pool.
 */
class VulkanPaintingAPI extends PaintingAPI
{
    private ?VkInstance $instance = null;
    private ?VkPhysicalDevice $physical = null;
    private ?VkDevice $device = null;
    private ?VkQueue $queue = null;
    private int $family = 0;
    private string $device_name = '';

    /** Whether the device writes an image into an address: Vulkan 1.4's host image copies. */
    private bool $host_copy = false;

    private int $stencil_format = 0;
    private int $uniform_alignment = 16;

    /** Whether the application asked for depth: every target's stencil image then carries depth too. */
    private bool $depth = false;

    /** @var array<int, int> each memory type's property flags */
    private array $memory_types = [];

    private ?VkRenderPass $loading = null;
    private ?VkRenderPass $clearing = null;

    /** @var array<string, array{0: VkRenderPass, 1: VkRenderPass}|false> the loading and the clearing pass for a target of a caller's shape, by shapeKey() */
    private array $shape_passes = [];

    /** The largest side of an image and a framebuffer, and the most colours one pass writes, as the device reports them. */
    private int $max_side = 0;
    private int $max_colors = 0;

    /** @var array{bytes: int, groups: array{0: int, 1: int, 2: int}}|null what the queue computes, as the device reports it; null for a queue that does not */
    private ?array $compute_limits = null;

    /** @var array<string, VkSampler> by filter and spread */
    private array $samplers = [];

    public function available(): bool
    {
        return extension_loaded('vulkan');
    }

    /**
     * Makes the instance, chooses the physical device and makes the device and its render passes;
     * null when it did, or why not. $named is a part of the name of the device to paint with. With
     * $depth, the image every target tests its stencil in carries depth as well, kept between passes
     * and cleared to the far value wherever colour is cleared.
     */
    public function open(?string $named, bool $depth = false, ?string $prefer = null, int $minimum = 4198400): ?string
    {
        if (!is_null($this->device)) {
            return null;
        }

        $this->depth = $depth;
        $refusal = $this->makeInstance() ?? $this->choose($named, $prefer, $minimum) ?? $this->makeDevice() ?? $this->makeRenderPasses();

        if (!is_null($refusal)) {
            $this->close();
        }

        return $refusal;
    }

    public function close(): void
    {
        if (!is_null($this->device)) {
            vkDeviceWaitIdle($this->device);

            foreach ($this->samplers as $sampler) {
                vkDestroySampler($this->device, $sampler, 0);
            }

            vkDestroyRenderPass($this->device, $this->loading, 0);
            vkDestroyRenderPass($this->device, $this->clearing, 0);

            foreach (array_filter($this->shape_passes) as [$loading, $clearing]) {
                vkDestroyRenderPass($this->device, $loading, 0);
                vkDestroyRenderPass($this->device, $clearing, 0);
            }
            vkDestroyDevice($this->device, 0);
        }

        if (!is_null($this->instance)) {
            vkDestroyInstance($this->instance, 0);
        }

        $this->samplers = [];
        $this->shape_passes = [];
        $this->loading = null;
        $this->clearing = null;
        $this->queue = null;
        $this->device = null;
        $this->physical = null;
        $this->instance = null;
        $this->host_copy = false;
        $this->depth = false;
    }

    public function instance(): ?VkInstance
    {
        return $this->instance;
    }

    public function physical(): ?VkPhysicalDevice
    {
        return $this->physical;
    }

    public function device(): ?VkDevice
    {
        return $this->device;
    }

    public function queue(): ?VkQueue
    {
        return $this->queue;
    }

    public function family(): int
    {
        return $this->family;
    }

    public function deviceName(): string
    {
        return $this->device_name;
    }

    public function copiesToHost(): bool
    {
        return $this->host_copy;
    }

    public function stencilFormat(): int
    {
        return $this->stencil_format;
    }

    /**
     * The largest side of a target and the most colours one pass writes, as the device reports them.
     *
     * @return array{side: int, colors: int}
     */
    public function targetLimits(): array
    {
        return ['side' => $this->max_side, 'colors' => $this->max_colors];
    }

    /**
     * The most bytes a shader reads in one buffer and the most groups along each axis, as the device
     * reports them; null when its queue runs no compute shader.
     *
     * @return array{bytes: int, groups: array{0: int, 1: int, 2: int}}|null
     */
    public function computeLimits(): ?array
    {
        return $this->compute_limits;
    }

    /**
     * Whether the device offers every one of the features for images of the format.
     */
    public function formatOffers(int $format, int $features): bool
    {
        if (is_null($this->physical)) {
            return false;
        }

        vkGetPhysicalDeviceFormatProperties($this->physical, $format, $described);

        return ($described->optimalTilingFeatures & $features) === $features;
    }

    /**
     * A format that holds depth and stencil which the device renders to and, with $read, a shader
     * samples; null when it has none.
     */
    public function depthFormat(bool $read): ?int
    {
        $features = VK_FORMAT_FEATURE_DEPTH_STENCIL_ATTACHMENT_BIT | ($read ? VK_FORMAT_FEATURE_SAMPLED_IMAGE_BIT : 0);

        foreach ([VK_FORMAT_D32_SFLOAT_S8_UINT, VK_FORMAT_D24_UNORM_S8_UINT] as $format) {
            if ($this->formatOffers($format, $features)) {
                return $format;
            }
        }

        return null;
    }

    /**
     * A second view of an image, over the aspects named; null when Vulkan made none.
     */
    public function view(VkImage $image, int $format, int $aspects): ?VkImageView
    {
        $described = new VkImageViewCreateInfo();
        $described->image = $image;
        $described->viewType = VK_IMAGE_VIEW_TYPE_2D;
        $described->format = $format;
        $described->subresourceRange->aspectMask = $aspects;
        $described->subresourceRange->levelCount = 1;
        $described->subresourceRange->layerCount = 1;

        return (vkCreateImageView($this->device, $described, 0, $view) === VK_SUCCESS) ? $view : null;
    }

    /**
     * What tells one shape's render passes and pipelines from another's.
     *
     * @param list<int> $formats
     */
    public static function shapeKey(array $formats, int $depth_format, bool $depth, bool $reads_depth, int $samples): string
    {
        return implode(',', $formats)."/{$depth_format}/".($depth ? 'depth' : 'flat').'/'.($reads_depth ? 'read' : 'kept')."/{$samples}";
    }

    /**
     * The two render passes for a target of a caller's shape, one loading what it holds and one
     * clearing it from any layout, made once for each distinct shape; null when Vulkan made none.
     *
     * Attachments: each colour, then the depth and stencil image, then, with four samples, the image
     * each colour resolves into. Between passes an image a draw reads is in the layout it is read in.
     *
     * @param list<int> $formats
     * @return array{0: VkRenderPass, 1: VkRenderPass}|null
     */
    public function shapePasses(array $formats, int $depth_format, bool $depth, bool $reads_depth, int $samples): ?array
    {
        $key = self::shapeKey($formats, $depth_format, $depth, $reads_depth, $samples);

        if (array_key_exists($key, $this->shape_passes)) {
            return $this->shape_passes[$key] ?: null;
        }

        $this->shape_passes[$key] = false;
        $count = count($formats);
        $resolves = $samples > 1;
        $colour_rest = $resolves ? VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL : VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;
        $depth_rest = $reads_depth ? VK_IMAGE_LAYOUT_DEPTH_STENCIL_READ_ONLY_OPTIMAL : VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL;
        $made = [];

        foreach ([false, true] as $clears) {
            $attachments = [];

            foreach ($formats as $format) {
                $colour = new VkAttachmentDescription();
                $colour->format = $format;
                $colour->samples = $samples;
                $colour->loadOp = $clears ? VK_ATTACHMENT_LOAD_OP_CLEAR : VK_ATTACHMENT_LOAD_OP_LOAD;
                $colour->storeOp = VK_ATTACHMENT_STORE_OP_STORE;
                $colour->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
                $colour->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
                $colour->initialLayout = $clears ? VK_IMAGE_LAYOUT_UNDEFINED : $colour_rest;
                $colour->finalLayout = $colour_rest;
                $attachments[] = $colour;
            }

            $stencil = new VkAttachmentDescription();
            $stencil->format = $depth_format;
            $stencil->samples = $samples;
            $stencil->loadOp = $depth ? ($clears ? VK_ATTACHMENT_LOAD_OP_CLEAR : VK_ATTACHMENT_LOAD_OP_LOAD) : VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $stencil->storeOp = $depth ? VK_ATTACHMENT_STORE_OP_STORE : VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $stencil->stencilLoadOp = $clears ? VK_ATTACHMENT_LOAD_OP_CLEAR : VK_ATTACHMENT_LOAD_OP_LOAD;
            $stencil->stencilStoreOp = VK_ATTACHMENT_STORE_OP_STORE;
            $stencil->initialLayout = $clears ? VK_IMAGE_LAYOUT_UNDEFINED : $depth_rest;
            $stencil->finalLayout = $depth_rest;
            $attachments[] = $stencil;

            if ($resolves) {
                foreach ($formats as $format) {
                    $resolved = new VkAttachmentDescription();
                    $resolved->format = $format;
                    $resolved->samples = VK_SAMPLE_COUNT_1_BIT;
                    $resolved->loadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
                    $resolved->storeOp = VK_ATTACHMENT_STORE_OP_STORE;
                    $resolved->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
                    $resolved->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
                    $resolved->initialLayout = $clears ? VK_IMAGE_LAYOUT_UNDEFINED : VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;
                    $resolved->finalLayout = VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;
                    $attachments[] = $resolved;
                }
            }

            $subpass = new VkSubpassDescription();
            $subpass->pipelineBindPoint = VK_PIPELINE_BIND_POINT_GRAPHICS;
            $subpass->colorAttachmentCount = $count;
            $subpass->pColorAttachments = array_map(fn (int $index) => self::reference($index, VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL), range(0, $count - 1));

            if ($resolves) {
                $subpass->pResolveAttachments = array_map(fn (int $index) => self::reference($count + 1 + $index, VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL), range(0, $count - 1));
            }

            $subpass->pDepthStencilAttachment = self::reference($count, VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL);

            // What was sampled or copied before the pass, and what samples its colours and its depth after it.
            $before = new VkSubpassDependency();
            $before->srcSubpass = VK_SUBPASS_EXTERNAL;
            $before->dstSubpass = 0;
            $before->srcStageMask = VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT | VK_PIPELINE_STAGE_TRANSFER_BIT;
            $before->dstStageMask = VK_PIPELINE_STAGE_COLOR_ATTACHMENT_OUTPUT_BIT | VK_PIPELINE_STAGE_EARLY_FRAGMENT_TESTS_BIT;
            $before->srcAccessMask = VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_TRANSFER_READ_BIT | VK_ACCESS_TRANSFER_WRITE_BIT;
            $before->dstAccessMask = VK_ACCESS_COLOR_ATTACHMENT_READ_BIT | VK_ACCESS_COLOR_ATTACHMENT_WRITE_BIT
                | VK_ACCESS_DEPTH_STENCIL_ATTACHMENT_READ_BIT | VK_ACCESS_DEPTH_STENCIL_ATTACHMENT_WRITE_BIT;
            $after = new VkSubpassDependency();
            $after->srcSubpass = 0;
            $after->dstSubpass = VK_SUBPASS_EXTERNAL;
            $after->srcStageMask = VK_PIPELINE_STAGE_COLOR_ATTACHMENT_OUTPUT_BIT | VK_PIPELINE_STAGE_LATE_FRAGMENT_TESTS_BIT;
            $after->dstStageMask = VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT | VK_PIPELINE_STAGE_TRANSFER_BIT;
            $after->srcAccessMask = VK_ACCESS_COLOR_ATTACHMENT_WRITE_BIT | VK_ACCESS_DEPTH_STENCIL_ATTACHMENT_WRITE_BIT;
            $after->dstAccessMask = VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_TRANSFER_READ_BIT;

            $info = new VkRenderPassCreateInfo();
            $info->attachmentCount = count($attachments);
            $info->pAttachments = $attachments;
            $info->subpassCount = 1;
            $info->pSubpasses = [$subpass];
            $info->dependencyCount = 2;
            $info->pDependencies = [$before, $after];

            if (vkCreateRenderPass($this->device, $info, 0, $pass) !== VK_SUCCESS) {
                foreach ($made as $kept) {
                    vkDestroyRenderPass($this->device, $kept, 0);
                }

                return null;
            }

            $made[] = $pass;
        }

        return $this->shape_passes[$key] = $made;
    }

    /**
     * Whether the device was opened with depth: its targets carry it, and a draw may test and write it.
     */
    public function hasDepth(): bool
    {
        return $this->depth;
    }

    /**
     * The aspects a view of the stencil image names: a format with depth has both.
     */
    public function stencilAspects(): int
    {
        return ($this->stencil_format === VK_FORMAT_S8_UINT)
            ? VK_IMAGE_ASPECT_STENCIL_BIT
            : (VK_IMAGE_ASPECT_STENCIL_BIT | VK_IMAGE_ASPECT_DEPTH_BIT);
    }

    public function uniformAlignment(): int
    {
        return $this->uniform_alignment;
    }

    /**
     * The pass that keeps what a target holds, or the one that clears it from any layout.
     */
    public function renderPass(bool $clears): ?VkRenderPass
    {
        return $clears ? $this->clearing : $this->loading;
    }

    /**
     * A command pool whose buffers are reset one at a time, and one buffer from it.
     *
     * @return array{0: VkCommandPool, 1: VkCommandBuffer}|null
     */
    public function commandBuffer(): ?array
    {
        $pool = new VkCommandPoolCreateInfo();
        $pool->flags = VK_COMMAND_POOL_CREATE_RESET_COMMAND_BUFFER_BIT;
        $pool->queueFamilyIndex = $this->family;

        if (vkCreateCommandPool($this->device, $pool, 0, $made) !== VK_SUCCESS) {
            return null;
        }

        $allocate = new VkCommandBufferAllocateInfo();
        $allocate->commandPool = $made;
        $allocate->level = VK_COMMAND_BUFFER_LEVEL_PRIMARY;
        $allocate->commandBufferCount = 1;

        if (vkAllocateCommandBuffers($this->device, $allocate, $buffers) !== VK_SUCCESS) {
            vkDestroyCommandPool($this->device, $made, 0);

            return null;
        }

        return [$made, $buffers[0]];
    }

    public function begin(VkCommandBuffer $commands): bool
    {
        vkResetCommandBuffer($commands, 0);
        $begin = new VkCommandBufferBeginInfo();
        $begin->flags = VK_COMMAND_BUFFER_USAGE_ONE_TIME_SUBMIT_BIT;

        return vkBeginCommandBuffer($commands, $begin) === VK_SUCCESS;
    }

    /**
     * Ends the buffers, submits them together and waits until the device has run them in their order;
     * the VkResult that stopped it, or VK_SUCCESS. $wait and $signal are the semaphores a frame shown on
     * a window waits on and raises.
     *
     * @param non-empty-list<VkCommandBuffer> $commands
     */
    public function run(array $commands, array $wait = [], array $signal = []): int
    {
        $ended = $this->end($commands);

        if ($ended !== VK_SUCCESS) {
            return $ended;
        }

        $submit = new VkSubmitInfo();
        $submit->waitSemaphoreCount = count($wait);
        $submit->pWaitSemaphores = $wait;
        $submit->pWaitDstStageMask = array_fill(0, count($wait), VK_PIPELINE_STAGE_TRANSFER_BIT);
        $submit->commandBufferCount = count($commands);
        $submit->pCommandBuffers = $commands;
        $submit->signalSemaphoreCount = count($signal);
        $submit->pSignalSemaphores = $signal;

        [$results, $fence] = $this->fenced($submit);

        if (!is_null($fence)) {
            $results = vkWaitForFences($this->device, 1, [$fence], true, PHP_INT_MAX);
            vkDestroyFence($this->device, $fence, 0);
        }

        return $results;
    }

    /**
     * Ends the buffers and submits them together, waiting for nothing: the fence the device raises once
     * it has run them in their order, or null when they were not submitted.
     *
     * @param non-empty-list<VkCommandBuffer> $commands
     */
    public function start(array $commands): ?VkFence
    {
        if ($this->end($commands) !== VK_SUCCESS) {
            return null;
        }

        $submit = new VkSubmitInfo();
        $submit->commandBufferCount = count($commands);
        $submit->pCommandBuffers = $commands;

        return $this->fenced($submit)[1];
    }

    /**
     * Ends every buffer; the first VkResult that refused one, or VK_SUCCESS.
     *
     * @param list<VkCommandBuffer> $commands
     */
    private function end(array $commands): int
    {
        $results = VK_SUCCESS;

        foreach ($commands as $buffer) {
            $ended = vkEndCommandBuffer($buffer);
            $results = ($results === VK_SUCCESS) ? $ended : $results;
        }

        return $results;
    }

    /**
     * @return array{0: int, 1: VkFence|null} Vulkan's answer, and the fence when it took the work
     */
    private function fenced(VkSubmitInfo $submit): array
    {
        if (vkCreateFence($this->device, new VkFenceCreateInfo(), 0, $fence) !== VK_SUCCESS) {
            return [VK_ERROR_OUT_OF_HOST_MEMORY, null];
        }

        $results = vkQueueSubmit($this->queue, 1, [$submit], $fence);

        if ($results !== VK_SUCCESS) {
            vkDestroyFence($this->device, $fence, 0);
        }

        return [$results, ($results === VK_SUCCESS) ? $fence : null];
    }

    /**
     * A buffer and its memory, bound; null when the device made neither. $properties are the memory
     * property flags the memory must have.
     *
     * @return array{0: VkBuffer, 1: VkDeviceMemory}|null
     */
    public function buffer(int $size, int $usage, int $properties): ?array
    {
        $info = new VkBufferCreateInfo();
        $info->size = max(4, $size);
        $info->usage = $usage;

        if (vkCreateBuffer($this->device, $info, 0, $buffer) !== VK_SUCCESS) {
            return null;
        }

        vkGetBufferMemoryRequirements($this->device, $buffer, $requirements);
        $memory = $this->allocate($requirements->size, $requirements->memoryTypeBits, $properties);

        if (is_null($memory) || (vkBindBufferMemory($this->device, $buffer, $memory, 0) !== VK_SUCCESS)) {
            if (!is_null($memory)) {
                vkFreeMemory($this->device, $memory, 0);
            }

            vkDestroyBuffer($this->device, $buffer, 0);

            return null;
        }

        return [$buffer, $memory];
    }

    /**
     * A 2D image, its memory and a view of it; null when the device made none of them.
     *
     * @return array{0: VkImage, 1: VkDeviceMemory, 2: VkImageView}|null
     */
    public function image(int $format, int $width, int $height, int $samples, int $usage, int $aspects): ?array
    {
        $info = new VkImageCreateInfo();
        $info->imageType = VK_IMAGE_TYPE_2D;
        $info->format = $format;
        $info->extent->width = $width;
        $info->extent->height = $height;
        $info->extent->depth = 1;
        $info->mipLevels = 1;
        $info->arrayLayers = 1;
        $info->samples = $samples;
        $info->tiling = VK_IMAGE_TILING_OPTIMAL;
        $info->usage = $usage;

        if (vkCreateImage($this->device, $info, 0, $image) !== VK_SUCCESS) {
            return null;
        }

        vkGetImageMemoryRequirements($this->device, $image, $requirements);
        $memory = $this->allocate($requirements->size, $requirements->memoryTypeBits, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT)
            ?? $this->allocate($requirements->size, $requirements->memoryTypeBits, 0);
        $view = null;

        if (!is_null($memory) && (vkBindImageMemory($this->device, $image, $memory, 0) === VK_SUCCESS)) {
            $described = new VkImageViewCreateInfo();
            $described->image = $image;
            $described->viewType = VK_IMAGE_VIEW_TYPE_2D;
            $described->format = $format;
            $described->subresourceRange->aspectMask = $aspects;
            $described->subresourceRange->levelCount = 1;
            $described->subresourceRange->layerCount = 1;
            vkCreateImageView($this->device, $described, 0, $view);
        }

        if (is_null($view)) {
            if (!is_null($memory)) {
                vkFreeMemory($this->device, $memory, 0);
            }

            vkDestroyImage($this->device, $image, 0);

            return null;
        }

        return [$image, $memory, $view];
    }

    /**
     * A colour image moved from one layout to another.
     */
    public function barrier(VkImage $image, int $old, int $new, int $source_access, int $target_access): VkImageMemoryBarrier
    {
        $results = new VkImageMemoryBarrier();
        $results->srcAccessMask = $source_access;
        $results->dstAccessMask = $target_access;
        $results->oldLayout = $old;
        $results->newLayout = $new;
        $results->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $results->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $results->image = $image;
        $results->subresourceRange->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $results->subresourceRange->levelCount = 1;
        $results->subresourceRange->layerCount = 1;

        return $results;
    }

    /**
     * What vkCmdUpdateBuffer wrote to a buffer, made ready to be read by what comes next.
     */
    public function written(VkBuffer $buffer, int $read_as): VkBufferMemoryBarrier
    {
        $results = new VkBufferMemoryBarrier();
        $results->srcAccessMask = VK_ACCESS_TRANSFER_WRITE_BIT;
        $results->dstAccessMask = $read_as;
        $results->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $results->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $results->buffer = $buffer;
        $results->size = VK_WHOLE_SIZE;

        return $results;
    }

    /**
     * A buffer that draws have read, made ready for vkCmdUpdateBuffer or a copy to write it again.
     */
    public function rewritten(VkBuffer $buffer, int $read_as): VkBufferMemoryBarrier
    {
        $results = new VkBufferMemoryBarrier();
        $results->srcAccessMask = $read_as;
        $results->dstAccessMask = VK_ACCESS_TRANSFER_WRITE_BIT;
        $results->srcQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $results->dstQueueFamilyIndex = VK_QUEUE_FAMILY_IGNORED;
        $results->buffer = $buffer;
        $results->size = VK_WHOLE_SIZE;

        return $results;
    }

    /**
     * Writes bytes into a buffer in the pieces one vkCmdUpdateBuffer may carry. $data is a string, or
     * an address the device reads $length bytes from as each command is recorded. $length is a
     * multiple of 4, as the command rules.
     */
    public function update(VkCommandBuffer $commands, VkBuffer $buffer, int $offset, string|int $data, int $length): void
    {
        for ($at = 0; $at < $length; $at += 65536) {
            $size = min(65536, $length - $at);
            vkCmdUpdateBuffer($commands, $buffer, $offset + $at, $size, is_int($data) ? $data + $at : substr($data, $at, $size));
        }
    }

    public function sampler(ImageFilter $filter, Spread $spread): ?VkSampler
    {
        $key = "{$filter->name}:{$spread->name}";

        if (!isset($this->samplers[$key])) {
            $sampled = ($filter === ImageFilter::NEAREST) ? VK_FILTER_NEAREST : VK_FILTER_LINEAR;
            $address = match ($spread) {
                Spread::PAD => VK_SAMPLER_ADDRESS_MODE_CLAMP_TO_EDGE,
                Spread::REPEAT => VK_SAMPLER_ADDRESS_MODE_REPEAT,
                Spread::REFLECT => VK_SAMPLER_ADDRESS_MODE_MIRRORED_REPEAT,
            };
            $info = new VkSamplerCreateInfo();
            $info->magFilter = $sampled;
            $info->minFilter = $sampled;
            $info->mipmapMode = VK_SAMPLER_MIPMAP_MODE_NEAREST;
            $info->addressModeU = $address;
            $info->addressModeV = $address;
            $info->addressModeW = $address;

            if (vkCreateSampler($this->device, $info, 0, $sampler) !== VK_SUCCESS) {
                return null;
            }

            $this->samplers[$key] = $sampler;
        }

        return $this->samplers[$key];
    }

    /**
     * What a pass begins with for a target's framebuffer: the clear values are read by the clearing
     * pass alone.
     */
    public function passBegin(VulkanTarget $target, bool $clears): VkRenderPassBeginInfo
    {
        $transparent = new VkClearValue();
        $transparent->color = new VkClearColorValue();
        $transparent->color->float32 = [0.0, 0.0, 0.0, 0.0];
        // Stencil to zero, and depth to the far value.
        $zero = new VkClearValue();
        $zero->depthStencil = new VkClearDepthStencilValue();
        $zero->depthStencil->depth = 1.0;

        $results = new VkRenderPassBeginInfo();
        $results->renderPass = $this->renderPass($clears);
        $results->framebuffer = $target->framebuffer;
        $results->renderArea->extent->width = $target->width;
        $results->renderArea->extent->height = $target->height;
        $results->clearValueCount = 3;
        $results->pClearValues = [$transparent, $zero, $transparent];

        return $results;
    }

    private function allocate(int $size, int $type_bits, int $properties): ?VkDeviceMemory
    {
        foreach ($this->memory_types as $index => $flags) {
            if ((($type_bits & (1 << $index)) !== 0) && (($flags & $properties) === $properties)) {
                $allocate = new VkMemoryAllocateInfo();
                $allocate->allocationSize = $size;
                $allocate->memoryTypeIndex = $index;

                return (vkAllocateMemory($this->device, $allocate, 0, $memory) === VK_SUCCESS) ? $memory : null;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private static function names(?array $extensions): array
    {
        return array_map(fn (VkExtensionProperties $extension): string => $extension->extensionName, $extensions ?? []);
    }

    private function makeInstance(): ?string
    {
        vkEnumerateInstanceExtensionProperties(null, $count, null);
        vkEnumerateInstanceExtensionProperties(null, $count, $available);
        $listed = self::names($available);
        $wanted = [
            VK_KHR_SURFACE_EXTENSION_NAME,
            'VK_EXT_metal_surface',
            'VK_KHR_xlib_surface',
            'VK_KHR_wayland_surface',
            VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME,
        ];
        $app = new VkApplicationInfo();
        $app->pApplicationName = 'Venusian Topside';
        // Declare the highest API used. The optional host-copy path is gated on the device below.
        $app->apiVersion = VK_API_VERSION_1_4;
        $info = new VkInstanceCreateInfo();
        $info->pApplicationInfo = $app;
        $info->ppEnabledExtensionNames = array_values(array_intersect($wanted, $listed));
        $info->enabledExtensionCount = count($info->ppEnabledExtensionNames);

        if (in_array(VK_KHR_PORTABILITY_ENUMERATION_EXTENSION_NAME, $listed, true)) {
            $info->flags |= VK_INSTANCE_CREATE_ENUMERATE_PORTABILITY_BIT_KHR;
        }

        $made = vkCreateInstance($info, 0, $instance);
        $this->instance = ($made === VK_SUCCESS) ? $instance : null;

        return ($made === VK_SUCCESS) ? null : "Vulkan made no instance, VkResult {$made}";
    }

    /**
     * The device named, or the first with a graphics queue that is not a CPU device, or a CPU device
     * when there is no other; and the first of its stencil formats it renders to.
     */
    private function choose(?string $named, ?string $prefer, int $minimum): ?string
    {
        vkEnumeratePhysicalDevices($this->instance, $count, null);
        vkEnumeratePhysicalDevices($this->instance, $count, $devices);
        $available = [];
        foreach ($devices ?? [] as $candidate) {
            vkGetPhysicalDeviceProperties($candidate, $properties);
            vkGetPhysicalDeviceQueueFamilyProperties($candidate, $families, null);
            vkGetPhysicalDeviceQueueFamilyProperties($candidate, $families, $list);
            $family = array_key_first(array_filter($list ?? [], fn ($queue): bool => ($queue->queueFlags & VK_QUEUE_GRAPHICS_BIT) !== 0));
            $available[] = [$candidate, $family, $properties];
        }
        $first = self::selectDevice($available, $named, $prefer, $minimum);
        if (is_string($first)) {
            return $first;
        }

        [$this->physical, $this->family, $properties] = $first;
        $this->device_name = $properties->deviceName;
        $this->uniform_alignment = max(4, $properties->limits->minUniformBufferOffsetAlignment);
        $this->max_side = min($properties->limits->maxImageDimension2D, $properties->limits->maxFramebufferWidth, $properties->limits->maxFramebufferHeight);
        $this->max_colors = $properties->limits->maxColorAttachments;
        vkGetPhysicalDeviceQueueFamilyProperties($this->physical, $families, null);
        vkGetPhysicalDeviceQueueFamilyProperties($this->physical, $families, $queues);
        $this->compute_limits = (($queues[$this->family]->queueFlags & VK_QUEUE_COMPUTE_BIT) !== 0)
            ? ['bytes' => $properties->limits->maxStorageBufferRange, 'groups' => array_slice($properties->limits->maxComputeWorkGroupCount, 0, 3)]
            : null;
        $this->host_copy = false;
        if ($properties->apiVersion >= VK_API_VERSION_1_4) {
            $offered = new VkPhysicalDeviceHostImageCopyFeatures();
            $features = new VkPhysicalDeviceFeatures2();
            $features->pNext = $offered;
            vkGetPhysicalDeviceFeatures2($this->physical, $features);
            $this->host_copy = $offered->hostImageCopy;
        }
        vkGetPhysicalDeviceMemoryProperties($this->physical, $memory);
        $this->memory_types = array_map(fn ($type): int => $type->propertyFlags, $memory->memoryTypes);
        $this->stencil_format = 0;

        // With depth, a format that holds both: Vulkan rules that a device renders to one of these two.
        $formats = $this->depth
            ? [VK_FORMAT_D32_SFLOAT_S8_UINT, VK_FORMAT_D24_UNORM_S8_UINT]
            : [VK_FORMAT_S8_UINT, VK_FORMAT_D24_UNORM_S8_UINT, VK_FORMAT_D32_SFLOAT_S8_UINT];

        foreach ($formats as $format) {
            vkGetPhysicalDeviceFormatProperties($this->physical, $format, $described);

            if (($described->optimalTilingFeatures & VK_FORMAT_FEATURE_DEPTH_STENCIL_ATTACHMENT_BIT) !== 0) {
                $this->stencil_format = $format;
                break;
            }
        }

        $wanted = $this->depth ? 'format with depth and stencil' : 'stencil format';

        return ($this->stencil_format === 0) ? "Vulkan device [{$this->device_name}] renders to no {$wanted}" : null;
    }

    /** Each entry is a physical device, its graphics queue index (if any), and its properties. */
    public static function selectDevice(array $available, ?string $named, ?string $prefer, int $minimum): array|string
    {
        $chosen = [];
        $seen = [];
        foreach ($available as [$candidate, $family, $properties]) {
            $seen[] = $properties->deviceName.' API '.$properties->apiVersion;
            if ($properties->apiVersion < $minimum) {
                continue;
            }

            if (is_null($family) || (!is_null($named) && ($named !== '') && (stripos($properties->deviceName, $named) === false))) {
                continue;
            }

            $chosen[(int) (($properties->deviceType === VK_PHYSICAL_DEVICE_TYPE_CPU) !== ($prefer === 'cpu'))] ??= [$candidate, $family, $properties];
        }

        ksort($chosen);
        $first = reset($chosen);

        if ($first === false) {
            $found = empty($seen) ? 'none' : implode(', ', $seen);

            return (is_null($named) || ($named === ''))
                ? "no Vulkan device has a graphics queue and API >= {$minimum}; the devices are: {$found}"
                : "no Vulkan device with a graphics queue is named like [{$named}]; the devices are: {$found}";
        }

        return $first;
    }

    private function makeDevice(): ?string
    {
        vkEnumerateDeviceExtensionProperties($this->physical, null, $count, null);
        vkEnumerateDeviceExtensionProperties($this->physical, null, $count, $available);
        $listed = self::names($available);
        $queue = new VkDeviceQueueCreateInfo();
        $queue->queueFamilyIndex = $this->family;
        $queue->queueCount = 1;
        $queue->pQueuePriorities = [1.0];
        $info = new VkDeviceCreateInfo();
        $info->queueCreateInfoCount = 1;
        $info->pQueueCreateInfos = [$queue];
        $info->ppEnabledExtensionNames = array_values(array_intersect(
            [VK_KHR_SWAPCHAIN_EXTENSION_NAME, VK_KHR_PORTABILITY_SUBSET_EXTENSION_NAME],
            $listed,
        ));
        $info->enabledExtensionCount = count($info->ppEnabledExtensionNames);

        if ($this->host_copy) {
            $enable = new VkPhysicalDeviceHostImageCopyFeatures();
            $enable->hostImageCopy = true;
            $info->pNext = $enable;
        }

        $made = vkCreateDevice($this->physical, $info, 0, $device);

        if ($made !== VK_SUCCESS) {
            return "Vulkan made no device on [{$this->device_name}], VkResult {$made}";
        }

        $this->device = $device;
        vkGetDeviceQueue($device, $this->family, 0, $handed);
        $this->queue = $handed;

        return null;
    }

    /**
     * Two passes over the same three attachments, so one pipeline serves both: 4-sample colour,
     * 4-sample stencil, and the colour they resolve into. One loads what the images hold and one
     * clears them from any layout. Both leave the resolved image ready to be sampled.
     */
    private function makeRenderPasses(): ?string
    {
        foreach ([false, true] as $clears) {
            $colour = new VkAttachmentDescription();
            $colour->format = VK_FORMAT_B8G8R8A8_UNORM;
            $colour->samples = VK_SAMPLE_COUNT_4_BIT;
            $colour->loadOp = $clears ? VK_ATTACHMENT_LOAD_OP_CLEAR : VK_ATTACHMENT_LOAD_OP_LOAD;
            $colour->storeOp = VK_ATTACHMENT_STORE_OP_STORE;
            $colour->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $colour->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $colour->initialLayout = $clears ? VK_IMAGE_LAYOUT_UNDEFINED : VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL;
            $colour->finalLayout = VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL;

            $stencil = new VkAttachmentDescription();
            $stencil->format = $this->stencil_format;
            $stencil->samples = VK_SAMPLE_COUNT_4_BIT;
            // Depth, when it was asked for, is kept between passes as the stencil is.
            $stencil->loadOp = $this->depth ? ($clears ? VK_ATTACHMENT_LOAD_OP_CLEAR : VK_ATTACHMENT_LOAD_OP_LOAD) : VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $stencil->storeOp = $this->depth ? VK_ATTACHMENT_STORE_OP_STORE : VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $stencil->stencilLoadOp = $clears ? VK_ATTACHMENT_LOAD_OP_CLEAR : VK_ATTACHMENT_LOAD_OP_LOAD;
            $stencil->stencilStoreOp = VK_ATTACHMENT_STORE_OP_STORE;
            $stencil->initialLayout = $clears ? VK_IMAGE_LAYOUT_UNDEFINED : VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL;
            $stencil->finalLayout = VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL;

            $resolved = new VkAttachmentDescription();
            $resolved->format = VK_FORMAT_B8G8R8A8_UNORM;
            $resolved->samples = VK_SAMPLE_COUNT_1_BIT;
            $resolved->loadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $resolved->storeOp = VK_ATTACHMENT_STORE_OP_STORE;
            $resolved->stencilLoadOp = VK_ATTACHMENT_LOAD_OP_DONT_CARE;
            $resolved->stencilStoreOp = VK_ATTACHMENT_STORE_OP_DONT_CARE;
            $resolved->initialLayout = $clears ? VK_IMAGE_LAYOUT_UNDEFINED : VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;
            $resolved->finalLayout = VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL;

            $subpass = new VkSubpassDescription();
            $subpass->pipelineBindPoint = VK_PIPELINE_BIND_POINT_GRAPHICS;
            $subpass->colorAttachmentCount = 1;
            $subpass->pColorAttachments = [self::reference(0, VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL)];
            $subpass->pResolveAttachments = [self::reference(2, VK_IMAGE_LAYOUT_COLOR_ATTACHMENT_OPTIMAL)];
            $subpass->pDepthStencilAttachment = self::reference(1, VK_IMAGE_LAYOUT_DEPTH_STENCIL_ATTACHMENT_OPTIMAL);

            // What was sampled or copied before the pass, and what samples or copies its result after it.
            $before = new VkSubpassDependency();
            $before->srcSubpass = VK_SUBPASS_EXTERNAL;
            $before->dstSubpass = 0;
            $before->srcStageMask = VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT | VK_PIPELINE_STAGE_TRANSFER_BIT;
            $before->dstStageMask = VK_PIPELINE_STAGE_COLOR_ATTACHMENT_OUTPUT_BIT | VK_PIPELINE_STAGE_EARLY_FRAGMENT_TESTS_BIT;
            $before->srcAccessMask = VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_TRANSFER_READ_BIT | VK_ACCESS_TRANSFER_WRITE_BIT;
            $before->dstAccessMask = VK_ACCESS_COLOR_ATTACHMENT_READ_BIT | VK_ACCESS_COLOR_ATTACHMENT_WRITE_BIT
                | VK_ACCESS_DEPTH_STENCIL_ATTACHMENT_READ_BIT | VK_ACCESS_DEPTH_STENCIL_ATTACHMENT_WRITE_BIT;
            $after = new VkSubpassDependency();
            $after->srcSubpass = 0;
            $after->dstSubpass = VK_SUBPASS_EXTERNAL;
            $after->srcStageMask = VK_PIPELINE_STAGE_COLOR_ATTACHMENT_OUTPUT_BIT;
            $after->dstStageMask = VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT | VK_PIPELINE_STAGE_TRANSFER_BIT;
            $after->srcAccessMask = VK_ACCESS_COLOR_ATTACHMENT_WRITE_BIT;
            $after->dstAccessMask = VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_TRANSFER_READ_BIT;

            $info = new VkRenderPassCreateInfo();
            $info->attachmentCount = 3;
            $info->pAttachments = [$colour, $stencil, $resolved];
            $info->subpassCount = 1;
            $info->pSubpasses = [$subpass];
            $info->dependencyCount = 2;
            $info->pDependencies = [$before, $after];
            $made = vkCreateRenderPass($this->device, $info, 0, $pass);

            if ($made !== VK_SUCCESS) {
                return "Vulkan made no render pass, VkResult {$made}";
            }

            if ($clears) {
                $this->clearing = $pass;
            } else {
                $this->loading = $pass;
            }
        }

        return null;
    }

    private static function reference(int $attachment, int $layout): VkAttachmentReference
    {
        $results = new VkAttachmentReference();
        $results->attachment = $attachment;
        $results->layout = $layout;

        return $results;
    }
}
