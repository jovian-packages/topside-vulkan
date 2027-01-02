<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkImage;
use VkBuffer;
use VkViewport;
use VkBufferCopy;
use VkClearRect;
use VkClearValue;
use VkShaderModule;
use VkMemoryBarrier;
use VkDeviceMemory;
use VkCommandBuffer;
use VkClearAttachment;
use VkClearColorValue;
use VkBufferImageCopy;
use VkFramebufferCreateInfo;
use VkRenderPassBeginInfo;
use VkClearDepthStencilValue;
use VkShaderModuleCreateInfo;
use Surface\Painting\Shading\ShaderDraw;
use Surface\Painting\Shading\ShaderCompute;
use Surface\Painting\Shading\ComputingPainter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\MemorySpan;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Painting\PaintingStatus;
use Surface\Contracts\Painting\Shading\DataFormat;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\IndexFormat;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\TargetShape;
use Surface\Contracts\Painting\Shading\TextureFormat;
use Surface\Contracts\Painting\Shading\PresentSync;

/**
 * Paints with Vulkan: the hooks a shader painter asks for, written with ext-vulkan. It holds no
 * shader.
 *
 * Bytes reach the device through vkCmdUpdateBuffer alone, which may not be called inside a render
 * pass. So a pass is a list until it ends: endPass() writes every draw's vertices and values into the
 * frame's data buffer, then the render pass with its draws. A frame's commands are submitted once,
 * when it is shown or read.
 *
 * vkCmdUpdateBuffer writes whole 32-bit words at an offset that is one. Bytes that are not so go
 * into a staging buffer first and are copied from it, which has no such rule: see recordWrite().
 */
class VulkanPainter extends ComputingPainter
{
    private VulkanFrame $frame;
    private VulkanPipelines $pipelines;
    private VulkanOutput $output;
    private ?VulkanWindow $window = null;

    /** @var array{target: VulkanTarget|VulkanShapedTarget, clear: list<Rect>, draws: list<ShaderDraw>}|null the pass that is open */
    private ?array $pass = null;

    /** @var array<int, array{0: VkBuffer, 1: VkDeviceMemory}> the buffers mapped behind memory lent for a frame, by address */
    private array $memories = [];

    /** @var list<array{0: VkBuffer, 1: VkDeviceMemory}> staging buffers a frame's commands copy from, let go once the device has run them */
    private array $staged = [];

    /** Whether what is recorded was asked for outside a frame, and no frame has drawn since. */
    private bool $ahead = false;

    public function __construct(
        string $name,
        VulkanPaintingBridge $bridge,
        private readonly VulkanPaintingAPI $api,
        private readonly string $language,
    ) {
        parent::__construct($name, $bridge);
        $this->frame = new VulkanFrame($api, $this->frameDone(...));
        $this->pipelines = new VulkanPipelines($api);
        $this->output = new VulkanOutput($api, $this->frame);
    }

    /**
     * A frame reaches memory the caller gives only through a host image copy. A device without one
     * writes no address but its own buffers', so its painter is prepared with no memory and lends it.
     */
    public function prepare(SurfaceGeometry $geometry, PixelFormat $format = PixelFormat::ARGB8888, ?PixelMemory $into = null): bool
    {
        if (!is_null($into) && !$this->api->copiesToHost()) {
            $this->bridge->logFailure(
                "Painter [{$this->name}] did not prepare: Vulkan device [{$this->api->deviceName()}] has no host image copy, so its frames reach only memory the painter lends. Prepare it with no memory.",
            );

            return false;
        }

        return parent::prepare($geometry, $format, $into);
    }

    public function release(): static
    {
        parent::release();
        $device = $this->api->device();

        if (!is_null($device)) {
            vkDeviceWaitIdle($device);
            $this->window?->release();
            $this->pipelines->release();

            foreach (array_keys($this->memories) as $address) {
                $this->unmap($address);
            }

            $this->discard($this->staged);

            $this->frame->release();
        }

        $this->window = null;
        $this->pass = null;
        $this->memories = [];
        $this->staged = [];

        return $this;
    }

    protected function language(): string
    {
        return $this->language;
    }

    /**
     * Vulkan's clip space has y down, and an image's first row is its top.
     */
    protected function clipSpaceYDown(): bool
    {
        return true;
    }

    protected function rendersBottomUp(): bool
    {
        return false;
    }

    /**
     * A draw's depth compare, depth write, cull mode and winding are part of its pipeline, and a
     * target carries depth when the application asked for it as the device was opened.
     */
    protected function takesDrawState(): bool
    {
        return true;
    }

    /**
     * Vulkan's depth runs from 0 at the near plane to 1 at the far.
     */
    protected function clipSpaceDepthFromZero(): bool
    {
        return true;
    }

    protected function compileShader(ShaderSource $vertex, ShaderSource $fragment): mixed
    {
        $first = $this->module($vertex);
        $second = is_null($first) ? null : $this->module($fragment);

        if (is_null($second)) {
            if (!is_null($first)) {
                vkDestroyShaderModule($this->api->device(), $first, 0);
            }

            return null;
        }

        return new VulkanProgram($first, $vertex->entry, $second, $fragment->entry);
    }

    protected function compileCompute(ShaderSource $source): mixed
    {
        $module = $this->module($source);

        return is_null($module) ? null : new VulkanCompute($module, $source->entry);
    }

    /**
     * A stage's module; null, with the reason logged, when Vulkan made none.
     */
    private function module(ShaderSource $source): ?VkShaderModule
    {
        $info = new VkShaderModuleCreateInfo();
        $info->pCode = $source->code;
        $info->codeSize = strlen($source->code);
        $whole = ($info->codeSize > 0) && (($info->codeSize % 4) === 0);
        $made = ($whole && !is_null($this->api->device())) ? vkCreateShaderModule($this->api->device(), $info, 0, $module) : null;

        if ($made !== VK_SUCCESS) {
            $reason = $whole ? 'VkResult '.($made ?? 'none: the device is gone') : 'it is not whole 32-bit words';
            $this->bridge->logFailure(
                "Painter [{$this->name}] could not make a Vulkan module of a {$source->stage->value} stage of {$info->codeSize} bytes: {$reason}.",
            );

            return null;
        }

        return $module;
    }

    protected function freeShader(mixed $program): void
    {
        if (($program instanceof VulkanProgram) && !is_null($this->api->device())) {
            $this->idle();
            $this->pipelines->forget($program);
            vkDestroyShaderModule($this->api->device(), $program->vertex, 0);
            vkDestroyShaderModule($this->api->device(), $program->fragment, 0);
        } elseif (($program instanceof VulkanCompute) && !is_null($this->api->device())) {
            $this->idle();
            $this->pipelines->forget($program);
            vkDestroyShaderModule($this->api->device(), $program->module, 0);
        }
    }

    protected function makeTarget(int $width, int $height, ?NativeHandle $handle, ?string $api): mixed
    {
        if (!is_null($api) && ($api !== 'vulkan')) {
            $this->bridge->logFailure("Painter [{$this->name}] draws with Vulkan, not [{$api}].");

            return null;
        }

        if (!$this->ready()) {
            return null;
        }

        if (is_null($handle) || ($this->window?->place !== VulkanWindow::placeOf($handle))) {
            $this->window?->release();
            $this->window = null;
        }

        if (!is_null($handle)) {
            $refusal = null;
            $this->window ??= VulkanWindow::onHandle($this->api, $handle, $refusal);
            $refusal ??= $this->window?->rebuild($width, $height);

            if (!is_null($refusal)) {
                $this->bridge->logFailure("Painter [{$this->name}] could not draw on its {$handle->kind->name} handle: {$refusal}.");
                $this->window?->release();
                $this->window = null;

                return null;
            }
        }

        return $this->images($width, $height, !is_null($handle));
    }

    /**
     * Vulkan shows a swapchain's images by its present mode: FIFO waits for the display, IMMEDIATE
     * shows at once, MAILBOX keeps only the newest of the images waiting. The swapchain is made again
     * with the mode, between frames; a mode the window's surface does not list is refused.
     */
    protected function applySync(PresentSync $sync): bool
    {
        if (is_null($this->window) || ($this->status() === PaintingStatus::PAINTING)) {
            return false;
        }

        $refusal = $this->window->presentAs(match ($sync) {
            PresentSync::SYNCED => VK_PRESENT_MODE_FIFO_KHR,
            PresentSync::IMMEDIATE => VK_PRESENT_MODE_IMMEDIATE_KHR,
            PresentSync::LATEST => VK_PRESENT_MODE_MAILBOX_KHR,
        });

        if (!is_null($refusal)) {
            $this->bridge->logFailure("Painter [{$this->name}] cannot show its frames [{$sync->value}]: {$refusal}.");
        }

        return is_null($refusal);
    }

    protected function freeFrameTarget(mixed $target): void
    {
        $this->freeOffscreen($target);
    }

    /**
     * The swapchain and the surface made on a window are kept through each time the painter is
     * prepared again on it. Leaving the window, they are destroyed here, once nothing drawn is still
     * in use, so the window can be closed after.
     */
    protected function forgetHandle(): void
    {
        if (is_null($this->window)) {
            return;
        }

        $device = $this->api->device();

        if (!is_null($device)) {
            $this->idle();
        }

        $this->window->release();
        $this->window = null;
    }

    protected function makeOffscreen(int $width, int $height): mixed
    {
        return $this->ready() ? $this->images($width, $height, false) : null;
    }

    protected function freeOffscreen(mixed $target): void
    {
        $device = $this->api->device();

        if (!($target instanceof VulkanTarget) || is_null($device)) {
            return;
        }

        $this->idle();
        vkDestroyFramebuffer($device, $target->framebuffer, 0);

        foreach (array_filter([...$target->views, $target->readback_view]) as $view) {
            vkDestroyImageView($device, $view, 0);
        }

        foreach (array_filter([$target->colour, $target->stencil, $target->resolved, $target->readback]) as $image) {
            vkDestroyImage($device, $image, 0);
        }

        foreach (array_filter([...$target->memories, $target->readback_memory]) as $memory) {
            vkFreeMemory($device, $memory, 0);
        }
    }

    protected function targetLimits(): array
    {
        return $this->api->targetLimits();
    }

    /**
     * An image for each colour in the format asked, the images they resolve into with four samples,
     * one image for the stencil every target carries and, with depth, the depth beside it, and a
     * first pass that clears them, so every pass after it finds them in the layouts it loads from.
     */
    protected function makeShapedTarget(TargetShape $shape): mixed
    {
        if (!$this->ready()) {
            return null;
        }

        $formats = array_map(fn (TextureFormat $format): int => match ($format) {
            TextureFormat::BGRA_8 => VK_FORMAT_B8G8R8A8_UNORM,
            TextureFormat::RGBA_16_FLOAT => VK_FORMAT_R16G16B16A16_SFLOAT,
            TextureFormat::R_8 => VK_FORMAT_R8_UNORM,
        }, $shape->colors);
        $drawn = VK_FORMAT_FEATURE_COLOR_ATTACHMENT_BIT | VK_FORMAT_FEATURE_COLOR_ATTACHMENT_BLEND_BIT | VK_FORMAT_FEATURE_SAMPLED_IMAGE_BIT;

        foreach ($shape->colors as $index => $format) {
            if (!$this->api->formatOffers($formats[$index], $drawn)) {
                $this->bridge->logFailure("Painter [{$this->name}] made no target: Vulkan device [{$this->api->deviceName()}] does not draw into, blend and read [{$format->name}].");

                return null;
            }
        }

        $depth_format = $shape->depth ? $this->api->depthFormat($shape->reads_depth) : $this->api->stencilFormat();
        $passes = is_null($depth_format) ? null : $this->api->shapePasses($formats, $depth_format, $shape->depth, $shape->reads_depth, $shape->samples);

        if (is_null($passes)) {
            $why = is_null($depth_format) ? 'has no format with depth and stencil that '.($shape->reads_depth ? 'a shader reads' : 'it renders to') : 'made no render pass for it';
            $this->bridge->logFailure("Painter [{$this->name}] made no target: Vulkan device [{$this->api->deviceName()}] {$why}.");

            return null;
        }

        $resolves = $shape->samples > 1;
        $images = [];
        $attached = [];
        $read = [];
        $complete = true;

        foreach ($formats as $format) {
            $colour = $this->api->image(
                $format, $shape->width, $shape->height, $shape->samples,
                VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT | ($resolves ? 0 : VK_IMAGE_USAGE_SAMPLED_BIT), VK_IMAGE_ASPECT_COLOR_BIT,
            );
            $complete = $complete && !is_null($colour);

            if (!is_null($colour)) {
                $images[] = $colour;
                $attached[] = $colour[2];

                if (!$resolves) {
                    $read[] = new VulkanRead($colour[2], VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL);
                }
            }
        }

        $aspects = ($depth_format === VK_FORMAT_S8_UINT) ? VK_IMAGE_ASPECT_STENCIL_BIT : (VK_IMAGE_ASPECT_STENCIL_BIT | VK_IMAGE_ASPECT_DEPTH_BIT);
        $stencil = $complete ? $this->api->image(
            $depth_format, $shape->width, $shape->height, $shape->samples,
            VK_IMAGE_USAGE_DEPTH_STENCIL_ATTACHMENT_BIT | ($shape->reads_depth ? VK_IMAGE_USAGE_SAMPLED_BIT : 0), $aspects,
        ) : null;
        $complete = $complete && !is_null($stencil);

        if (!is_null($stencil)) {
            $images[] = $stencil;
            $attached[] = $stencil[2];
        }

        foreach ($resolves && $complete ? $formats : [] as $format) {
            $resolved = $this->api->image(
                $format, $shape->width, $shape->height, VK_SAMPLE_COUNT_1_BIT,
                VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT | VK_IMAGE_USAGE_SAMPLED_BIT, VK_IMAGE_ASPECT_COLOR_BIT,
            );
            $complete = $complete && !is_null($resolved);

            if (!is_null($resolved)) {
                $images[] = $resolved;
                $attached[] = $resolved[2];
                $read[] = new VulkanRead($resolved[2], VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL);
            }
        }

        // A shader reads depth through a view of the depth alone.
        $depth_view = ($complete && $shape->reads_depth) ? $this->api->view($stencil[0], $depth_format, VK_IMAGE_ASPECT_DEPTH_BIT) : null;
        $complete = $complete && (!$shape->reads_depth || !is_null($depth_view));
        $framebuffer = null;

        if ($complete) {
            $info = new VkFramebufferCreateInfo();
            $info->renderPass = $passes[0];
            $info->attachmentCount = count($attached);
            $info->pAttachments = $attached;
            $info->width = $shape->width;
            $info->height = $shape->height;
            $info->layers = 1;
            vkCreateFramebuffer($this->api->device(), $info, 0, $framebuffer);
        }

        if (is_null($framebuffer)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not make a {$shape->width} x {$shape->height} Vulkan target of ".count($formats)." colours with {$shape->samples} samples.");

            if (!is_null($depth_view)) {
                vkDestroyImageView($this->api->device(), $depth_view, 0);
            }

            array_map($this->destroyImage(...), $images);

            return null;
        }

        $results = new VulkanShapedTarget(
            $shape->width, $shape->height, $shape->samples, $formats, $depth_format, $shape->depth, $shape->reads_depth,
            $passes[0], $passes[1], $framebuffer, $read,
            is_null($depth_view) ? null : new VulkanRead($depth_view, VK_IMAGE_LAYOUT_DEPTH_STENCIL_READ_ONLY_OPTIMAL),
            $images, $depth_view,
        );
        $cleared = $this->beforehand(function (VkCommandBuffer $commands) use ($results): array {
            vkCmdBeginRenderPass($commands, $this->shapedBegin($results, true), VK_SUBPASS_CONTENTS_INLINE);
            vkCmdEndRenderPass($commands);

            return [];
        });

        if ($cleared !== VK_SUCCESS) {
            $this->bridge->logFailure("Painter [{$this->name}] could not clear a new Vulkan target, VkResult {$cleared}.");
            $this->freeShapedTarget($results);

            return null;
        }

        return $results;
    }

    protected function freeShapedTarget(mixed $target): void
    {
        $device = $this->api->device();

        if (!($target instanceof VulkanShapedTarget) || is_null($device)) {
            return;
        }

        $this->idle();
        vkDestroyFramebuffer($device, $target->framebuffer, 0);

        if (!is_null($target->depth_view)) {
            vkDestroyImageView($device, $target->depth_view, 0);
        }

        array_map($this->destroyImage(...), $target->images);
    }

    protected function shapedTargetColor(mixed $target, int $index): mixed
    {
        return ($target instanceof VulkanShapedTarget) ? ($target->read[$index] ?? null) : null;
    }

    protected function shapedTargetDepth(mixed $target): mixed
    {
        return ($target instanceof VulkanShapedTarget) ? $target->depth_read : null;
    }

    /**
     * The pixels go into a staging buffer laid out as the memory is, in the pieces vkCmdUpdateBuffer
     * carries, and from it into the image, in commands that run before the frame's: the base makes an
     * image while a pass is open, and it must hold its pixels before that pass is written.
     */
    protected function makeTexture(Image $image): mixed
    {
        if ($image->format() !== PixelFormat::ARGB8888) {
            $this->bridge->logFailure("Painter [{$this->name}] reads ARGB8888 images, not [{$image->format()->name}].");

            return null;
        }

        $memory = $image->memory();
        $bytes = $memory->pitch * $image->height();
        $made = $this->ready() ? $this->api->image(
            VK_FORMAT_B8G8R8A8_UNORM, $image->width(), $image->height(), VK_SAMPLE_COUNT_1_BIT,
            VK_IMAGE_USAGE_SAMPLED_BIT | VK_IMAGE_USAGE_TRANSFER_DST_BIT, VK_IMAGE_ASPECT_COLOR_BIT,
        ) : null;
        $staging = is_null($made)
            ? null
            : $this->api->buffer($bytes, VK_BUFFER_USAGE_TRANSFER_SRC_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT);
        $ran = null;

        if (!is_null($staging)) {
            $copy = new VkBufferImageCopy();
            $copy->bufferRowLength = intdiv($memory->pitch, 4);
            $copy->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
            $copy->imageSubresource->layerCount = 1;
            [$copy->imageExtent->width, $copy->imageExtent->height, $copy->imageExtent->depth] = [$image->width(), $image->height(), 1];
            $ran = $this->beforehand(function (VkCommandBuffer $commands) use ($made, $staging, $memory, $bytes, $copy): array {
                $this->api->update($commands, $staging[0], 0, $memory->address, $bytes);
                vkCmdPipelineBarrier(
                    $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [],
                    1, [$this->api->written($staging[0], VK_ACCESS_TRANSFER_READ_BIT)],
                    1, [$this->api->barrier($made[0], VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT)],
                );
                vkCmdCopyBufferToImage($commands, $staging[0], $made[0], VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$copy]);
                vkCmdPipelineBarrier(
                    $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_VERTEX_SHADER_BIT | VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT, 0, 0, [], 0, [],
                    1, [$this->api->barrier($made[0], VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL, VK_ACCESS_TRANSFER_WRITE_BIT, VK_ACCESS_SHADER_READ_BIT)],
                );

                return [$staging];
            });
        }

        if ($ran !== VK_SUCCESS) {
            $reason = is_null($ran) ? 'the device made no image or buffer' : "VkResult {$ran}";
            $this->bridge->logFailure("Painter [{$this->name}] could not upload a {$image->width()} x {$image->height()} image to Vulkan: {$reason}.");

            if (!is_null($made)) {
                $this->destroyImage($made);
            }

            return null;
        }

        return new VulkanTexture($made[0], $made[1], $made[2]);
    }

    protected function freeTexture(mixed $texture): void
    {
        if (($texture instanceof VulkanTexture) && !is_null($this->api->device())) {
            $this->idle();
            $this->destroyImage([$texture->image, $texture->memory, $texture->view]);
        }
    }

    protected function makeMesh(string $data, VertexLayout $layout): mixed
    {
        return $this->upload($data, VK_BUFFER_USAGE_VERTEX_BUFFER_BIT, VK_ACCESS_VERTEX_ATTRIBUTE_READ_BIT, 'a mesh');
    }

    /**
     * From memory the caller owns: the device reads it at its address as the upload is recorded.
     */
    protected function makeMeshFrom(MemorySpan $data, VertexLayout $layout): mixed
    {
        return $this->upload($data, VK_BUFFER_USAGE_VERTEX_BUFFER_BIT, VK_ACCESS_VERTEX_ATTRIBUTE_READ_BIT, 'a mesh');
    }

    protected function freeMesh(mixed $mesh): void
    {
        if (is_array($mesh) && !is_null($this->api->device())) {
            $this->idle();
            $this->discard([$mesh]);
        }
    }

    protected function makeIndices(string|MemorySpan $data, IndexFormat $format): mixed
    {
        return $this->upload($data, VK_BUFFER_USAGE_INDEX_BUFFER_BIT, VK_ACCESS_INDEX_READ_BIT, 'index data');
    }

    protected function freeIndices(mixed $indices): void
    {
        $this->freeMesh($indices);
    }

    protected function writeMesh(mixed $mesh, string|MemorySpan $data, int $offset): bool
    {
        return $this->rewrite($mesh, $data, $offset, VK_ACCESS_VERTEX_ATTRIBUTE_READ_BIT);
    }

    protected function writeIndices(mixed $indices, string|MemorySpan $data, int $offset): bool
    {
        return $this->rewrite($indices, $data, $offset, VK_ACCESS_INDEX_READ_BIT);
    }

    protected function dataSide(): int
    {
        return $this->api->targetLimits()['side'];
    }

    protected function makeData(string|MemorySpan $bytes, DataFormat $format, int $width, int $height): mixed
    {
        $made = $this->ready() ? $this->api->image(
            self::dataFormat($format), $width, $height, VK_SAMPLE_COUNT_1_BIT,
            VK_IMAGE_USAGE_SAMPLED_BIT | VK_IMAGE_USAGE_TRANSFER_DST_BIT, VK_IMAGE_ASPECT_COLOR_BIT,
        ) : null;
        $ran = is_null($made) ? null : $this->beforehand(
            fn (VkCommandBuffer $commands): ?array => $this->recordRows($commands, $made[0], $bytes, $width, 0, $height, VK_IMAGE_LAYOUT_UNDEFINED),
        );

        if ($ran !== VK_SUCCESS) {
            if (!is_null($made)) {
                $this->destroyImage($made);
            }

            return null;
        }

        return new VulkanTexture($made[0], $made[1], $made[2]);
    }

    /**
     * Inside a frame the write is recorded with the frame's commands, so it lies in order with the
     * draws before and after it; outside one it runs at once.
     */
    protected function writeData(mixed $native, string|MemorySpan $bytes, DataFormat $format, int $width, int $row, int $rows): bool
    {
        if (!($native instanceof VulkanTexture) || !$this->ready()) {
            return false;
        }

        $record = fn (VkCommandBuffer $commands): ?array => $this->recordRows(
            $commands, $native->image, $bytes, $width, $row, $rows, VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL,
        );

        if ($this->status() === PaintingStatus::PAINTING) {
            $commands = $this->frame->commands();
            $staged = is_null($commands) ? null : $record($commands);
            $this->staged = [...$this->staged, ...($staged ?? [])];

            return !is_null($staged);
        }

        $this->catchUp();

        return $this->beforehand($record) === VK_SUCCESS;
    }

    protected function freeData(mixed $native): void
    {
        $this->freeTexture($native);
    }

    protected function computeLimits(): array
    {
        return $this->api->computeLimits() ?? ['bytes' => 0, 'groups' => [0, 0, 0]];
    }

    protected function makeComputeBuffer(int $bytes, string|MemorySpan|null $from): mixed
    {
        $usage = VK_BUFFER_USAGE_STORAGE_BUFFER_BIT | VK_BUFFER_USAGE_TRANSFER_SRC_BIT;

        if (!is_null($from)) {
            return $this->upload($from, $usage, VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_SHADER_WRITE_BIT, 'a buffer', $this->shaderStages());
        }

        return $this->ready()
            ? $this->api->buffer(intdiv($bytes + 3, 4) * 4, $usage | VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT)
            : null;
    }

    /**
     * Commands that are recorded and not yet run may read it: it goes once they are done.
     */
    protected function freeComputeBuffer(mixed $native): void
    {
        if ($this->frame->recording()) {
            $this->staged[] = $native;
        } elseif (!is_null($this->api->device())) {
            vkDeviceWaitIdle($this->api->device());
            $this->discard([$native]);
        }
    }

    protected function writeComputeBuffer(mixed $native, string|MemorySpan $from, int $first): bool
    {
        $commands = $this->recorded();

        if (is_null($commands)) {
            return false;
        }

        $this->inOrder($commands);
        $this->api->update($commands, $native[0], $first, ($from instanceof MemorySpan) ? $from->address : $from, self::lengthOf($from));
        $this->inOrder($commands);

        return true;
    }

    protected function runCompute(ShaderCompute $compute): bool
    {
        if (is_null($this->api->computeLimits())) {
            $this->bridge->logFailure("Painter [{$this->name}] cannot compute: the queue of Vulkan device [{$this->api->deviceName()}] runs no compute shader.");

            return false;
        }

        $commands = ($compute->program instanceof VulkanCompute) ? $this->recorded() : null;

        if (is_null($commands)) {
            return false;
        }

        $bindings = array_keys($compute->textures);
        $buffers = array_map(fn (array $given) => $given[0][0], $compute->buffers);
        $stored = array_keys($buffers);
        sort($bindings);
        sort($stored);
        $values = VulkanShapes::padded($compute->values);
        $placed = ($values === '') ? [$this->frame->anyData(), 0] : $this->frame->place($values, $this->api->uniformAlignment());
        $layout = $this->pipelines->layout($bindings, $stored, true);
        $made = VK_SUCCESS;
        $pipeline = is_null($layout) ? null : $this->pipelines->computing($compute->program, $layout[1], $made);
        $set = (is_null($pipeline) || is_null($placed[0] ?? null))
            ? null
            : $this->pipelines->set($layout[0], $bindings, $placed[0], max(16, strlen($values)), $compute->textures, $buffers);

        if (is_null($set)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not make a Vulkan compute pipeline or its descriptor set, VkResult {$made}.");

            return false;
        }

        $this->inOrder($commands);
        vkCmdBindPipeline($commands, VK_PIPELINE_BIND_POINT_COMPUTE, $pipeline);
        vkCmdBindDescriptorSets($commands, VK_PIPELINE_BIND_POINT_COMPUTE, $layout[1], 0, 1, [$set], 1, [$placed[1]]);
        vkCmdDispatch($commands, ...$compute->groups);
        $this->inOrder($commands);

        return true;
    }

    /**
     * Copied into a buffer kept mapped at an address, and handed to the device with everything
     * recorded before it.
     */
    protected function startRead(mixed $native, int $bytes, mixed $lent): mixed
    {
        $commands = $this->recorded();
        $size = intdiv($bytes + 3, 4) * 4;
        $into = is_null($commands) ? null : (($lent instanceof VulkanLent) ? [$lent->buffer, $lent->memory] : $this->api->buffer(
            $size, VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_COHERENT_BIT,
        ));

        if (is_null($into)) {
            return null;
        }

        $address = $lent?->address ?? 0;

        if (($address === 0) && ((vkMapMemory($this->api->device(), $into[1], 0, $size, 0, $address) !== VK_SUCCESS) || (($address ?? 0) === 0))) {
            $this->discard([$into]);

            return null;
        }

        $this->inOrder($commands);
        vkCmdCopyBuffer($commands, $native[0], $into[0], 1, [self::copy(0, 0, $size)]);
        $read = $this->api->written($into[0], VK_ACCESS_HOST_READ_BIT);
        vkCmdPipelineBarrier($commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_HOST_BIT, 0, 0, [], 1, [$read], 0, []);
        $start = $this->frame->start();
        $results = new VulkanLent($into[0], $into[1], $address, $bytes, $start ?? 0);

        if (is_null($start)) {
            $this->freeRead($results);

            return null;
        }

        return $results;
    }

    protected function endRead(mixed $read, bool $waits): MemorySpan|false|null
    {
        $answer = $this->frame->outcome($read->start, $waits);

        if (!is_null($answer) && ($answer !== VK_SUCCESS)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not read a buffer back, VkResult {$answer}.");
        }

        return match ($answer) {
            null => null,
            VK_SUCCESS => new MemorySpan($read->address, $read->bytes),
            default => false,
        };
    }

    protected function freeRead(mixed $read): void
    {
        if (!is_null($this->api->device())) {
            vkUnmapMemory($this->api->device(), $read->memory);
            $this->discard([[$read->buffer, $read->memory]]);
        }
    }

    /**
     * The commands a write or a compute is recorded into, in a frame and outside one alike. Outside
     * one they wait there for a read back, for the next frame, or for whatever must run after them.
     */
    private function recorded(): ?VkCommandBuffer
    {
        $this->ahead = $this->status() !== PaintingStatus::PAINTING;

        return $this->ready() ? $this->frame->commands() : null;
    }

    /**
     * Runs what was recorded outside a frame: something that runs at once comes after it.
     */
    private function catchUp(): void
    {
        if ($this->ahead && $this->frame->recording()) {
            $this->frame->finish();
            $this->frameDone();
        }

        $this->ahead = false;
    }

    /**
     * Records what the frame's draws rely on, to run before all of them: in a frame it goes to the
     * device with the frame, and outside one it is run and waited for. What is recorded into the frame's
     * own commands, and not by this, is in order with the draws around it.
     *
     * @param callable(VkCommandBuffer): (list<array{0: VkBuffer, 1: VkDeviceMemory}>|null) $record answers
     *        the staging buffers to let go once the device has run it, or null having recorded nothing
     * @return int|null Vulkan's answer; null when $record answered null
     */
    private function beforehand(callable $record): ?int
    {
        $painting = $this->status() === PaintingStatus::PAINTING;
        $staged = null;
        $results = $this->frame->beforehand(function (VkCommandBuffer $commands) use ($record, &$staged): void {
            $staged = $record($commands);
        }, !$painting);

        if ($painting) {
            $this->staged = [...$this->staged, ...($staged ?? [])];
        } else {
            $this->discard($staged ?? []);
        }

        return (($results === VK_SUCCESS) && is_null($staged)) ? null : $results;
    }

    /**
     * Waits until nothing the painter was asked for is in use, so what it used can be destroyed.
     */
    private function idle(): void
    {
        $this->catchUp();
        vkDeviceWaitIdle($this->api->device());
    }

    /**
     * What was written before is there for what comes after, whichever of a copy and a shader each is.
     */
    private function inOrder(VkCommandBuffer $commands): void
    {
        $stages = VK_PIPELINE_STAGE_TRANSFER_BIT | $this->shaderStages();
        $barrier = new VkMemoryBarrier();
        $barrier->srcAccessMask = VK_ACCESS_TRANSFER_WRITE_BIT | VK_ACCESS_SHADER_WRITE_BIT;
        $barrier->dstAccessMask = VK_ACCESS_TRANSFER_READ_BIT | VK_ACCESS_TRANSFER_WRITE_BIT
            | VK_ACCESS_SHADER_READ_BIT | VK_ACCESS_SHADER_WRITE_BIT | VK_ACCESS_UNIFORM_READ_BIT;
        vkCmdPipelineBarrier($commands, $stages, $stages, 0, 1, [$barrier], 0, [], 0, []);
    }

    private function shaderStages(): int
    {
        return VK_PIPELINE_STAGE_COMPUTE_SHADER_BIT | VK_PIPELINE_STAGE_VERTEX_SHADER_BIT | VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT;
    }

    /**
     * Memory of the painter's own is a host-visible buffer kept mapped for as long as it is lent.
     */
    protected function makeMemory(int $width, int $height): ?PixelMemory
    {
        $bytes = $width * $height * 4;
        $made = $this->ready()
            ? $this->api->buffer($bytes, VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_HOST_VISIBLE_BIT | VK_MEMORY_PROPERTY_HOST_COHERENT_BIT)
            : null;
        $address = 0;

        if (!is_null($made) && (vkMapMemory($this->api->device(), $made[1], 0, $bytes, 0, $address) !== VK_SUCCESS)) {
            $address = 0;
        }

        if (($address ?? 0) === 0) {
            if (!is_null($made)) {
                vkDestroyBuffer($this->api->device(), $made[0], 0);
                vkFreeMemory($this->api->device(), $made[1], 0);
            }

            $this->bridge->logFailure("Painter [{$this->name}] could not map {$bytes} bytes of Vulkan memory for its frames.");

            return null;
        }

        $this->memories[$address] = $made;

        return new PixelMemory($address, $width * 4);
    }

    protected function freeMemory(PixelMemory $memory): void
    {
        if (isset($this->memories[$memory->address]) && !is_null($this->api->device())) {
            $this->idle();
            $this->unmap($memory->address);
        }
    }

    protected function beginPass(mixed $target, array $clear): bool
    {
        if (!(($target instanceof VulkanTarget) || ($target instanceof VulkanShapedTarget)) || is_null($this->frame->commands())) {
            $this->bridge->logFailure("Painter [{$this->name}] could not open a Vulkan pass: its device or its commands are gone.");

            return false;
        }

        $this->ahead = false;
        $this->pass = ['target' => $target, 'clear' => array_values($clear), 'draws' => []];

        return true;
    }

    protected function drawMesh(ShaderDraw $draw): void
    {
        if (!is_null($this->pass) && ($draw->program instanceof VulkanProgram)) {
            $this->pass['draws'][] = $draw;
        }
    }

    /**
     * Writes the pass: every draw's bytes into the data buffer, then the render pass and its draws.
     */
    protected function endPass(): void
    {
        $pass = $this->pass;
        $this->pass = null;
        $commands = is_null($pass) ? null : $this->frame->commands();

        if (is_null($commands)) {
            return;
        }

        $target = $pass['target'];
        $placed = [];
        $written = [];

        foreach ($pass['draws'] as $index => $draw) {
            $values = VulkanShapes::padded($draw->values);
            $vertices = is_array($draw->mesh) ? '' : VulkanShapes::padded($draw->vertices);
            $placed[$index] = [
                'values' => ($values === '') ? null : $this->frame->place($values, $this->api->uniformAlignment()),
                'vertices' => ($vertices === '') ? null : $this->frame->place($vertices, 4),
                'range' => max(16, strlen($values)),
            ];

            foreach ([$placed[$index]['values'], $placed[$index]['vertices']] as $where) {
                if (!is_null($where)) {
                    $written[spl_object_id($where[0])] = $where[0];
                }
            }
        }

        if (!empty($written)) {
            vkCmdPipelineBarrier(
                $commands,
                VK_PIPELINE_STAGE_TRANSFER_BIT,
                VK_PIPELINE_STAGE_VERTEX_INPUT_BIT | VK_PIPELINE_STAGE_VERTEX_SHADER_BIT | VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT,
                0, 0, [],
                count($written),
                array_values(array_map(
                    fn (VkBuffer $buffer) => $this->api->written($buffer, VK_ACCESS_VERTEX_ATTRIBUTE_READ_BIT | VK_ACCESS_UNIFORM_READ_BIT),
                    $written,
                )),
                0, [],
            );
        }

        $whole = VulkanShapes::covers($pass['clear'], $target->width, $target->height);
        $shaped = $target instanceof VulkanShapedTarget;
        vkCmdBeginRenderPass($commands, $shaped ? $this->shapedBegin($target, $whole) : $this->api->passBegin($target, $whole), VK_SUBPASS_CONTENTS_INLINE);
        $viewport = new VkViewport();
        $viewport->width = (float) $target->width;
        $viewport->height = (float) $target->height;
        $viewport->maxDepth = 1.0;
        vkCmdSetViewport($commands, 0, 1, [$viewport]);

        // A target of a caller's shape is cleared whole as it is entered, or loaded: never in part.
        if (!$whole && !$shaped) {
            $this->clearAreas($commands, $target, $pass['clear']);
        }

        $this->pipelines->newPass();

        foreach ($pass['draws'] as $index => $draw) {
            $this->writeDraw($commands, $target, $draw, $placed[$index]);
        }

        vkCmdEndRenderPass($commands);
    }

    protected function copyTarget(mixed $from, mixed $into, array $areas): void
    {
        if (!($from instanceof VulkanTarget) || !($into instanceof VulkanTarget)) {
            return;
        }

        $regions = $this->regions($areas, min($from->width, $into->width), min($from->height, $into->height));
        $refusal = empty($regions) ? null : $this->output->copy($from, $into, $regions);

        if (!is_null($refusal)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not copy a target: {$refusal}.");
        }
    }

    protected function show(mixed $target): bool
    {
        $refusal = (($target instanceof VulkanTarget) && !is_null($this->window))
            ? $this->output->show($target, $this->window)
            : 'it has no window';
        $this->frame->finish();
        $this->frameDone();

        if (!is_null($refusal)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not show its frame: {$refusal}.");
        }

        return is_null($refusal);
    }

    /**
     * Into memory the painter lent, the frame is copied into the buffer mapped behind it. Into memory
     * the caller gave, it is copied into an image the host then copies out of, to the address.
     */
    protected function readInto(mixed $target, PixelMemory $memory, array $areas): bool
    {
        if (!($target instanceof VulkanTarget)) {
            return false;
        }

        $regions = $this->regions($areas, $target->width, $target->height);
        $lent = $this->memories[$memory->address] ?? null;
        $refusal = match (true) {
            empty($regions) => ($this->frame->finish() === VK_SUCCESS) ? null : "Vulkan refused its frame's commands",
            !is_null($lent) => $this->output->toLent($target, $lent[0], $memory, $regions),
            default => $this->output->toGiven($target, $memory, $regions),
        };
        $this->frame->finish();
        $this->frameDone();

        if (!is_null($refusal)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not read its frame: {$refusal}.");
        }

        return is_null($refusal);
    }

    private function ready(): bool
    {
        if (!$this->frame->ready()) {
            $this->bridge->logFailure("Painter [{$this->name}] has no Vulkan device or could not make its command buffers.");

            return false;
        }

        return true;
    }

    /**
     * @param list<Rect> $areas
     * @return list<array{0: int, 1: int, 2: int, 3: int}>
     */
    private function regions(array $areas, int $width, int $height): array
    {
        return array_values(array_filter(array_map(fn (Rect $area) => VulkanShapes::region($area, $width, $height), $areas)));
    }

    /**
     * The three images, their framebuffer, and a first pass that clears them, so every pass after it
     * finds them in the layouts it loads from.
     */
    private function images(int $width, int $height, bool $shown): ?VulkanTarget
    {
        $colour = $this->api->image(VK_FORMAT_B8G8R8A8_UNORM, $width, $height, VK_SAMPLE_COUNT_4_BIT, VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT, VK_IMAGE_ASPECT_COLOR_BIT);
        $stencil = is_null($colour) ? null : $this->api->image(
            $this->api->stencilFormat(), $width, $height, VK_SAMPLE_COUNT_4_BIT, VK_IMAGE_USAGE_DEPTH_STENCIL_ATTACHMENT_BIT, $this->api->stencilAspects(),
        );
        $resolved = is_null($stencil) ? null : $this->api->image(
            VK_FORMAT_B8G8R8A8_UNORM, $width, $height, VK_SAMPLE_COUNT_1_BIT,
            VK_IMAGE_USAGE_COLOR_ATTACHMENT_BIT | VK_IMAGE_USAGE_SAMPLED_BIT | VK_IMAGE_USAGE_TRANSFER_SRC_BIT | VK_IMAGE_USAGE_TRANSFER_DST_BIT,
            VK_IMAGE_ASPECT_COLOR_BIT,
        );
        $framebuffer = null;

        if (!is_null($resolved)) {
            $info = new VkFramebufferCreateInfo();
            $info->renderPass = $this->api->renderPass(false);
            $info->attachmentCount = 3;
            $info->pAttachments = [$colour[2], $stencil[2], $resolved[2]];
            $info->width = $width;
            $info->height = $height;
            $info->layers = 1;
            vkCreateFramebuffer($this->api->device(), $info, 0, $framebuffer);
        }

        if (is_null($framebuffer)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not make a {$width} x {$height} Vulkan target with 4 samples.");
            array_map($this->destroyImage(...), array_filter([$colour, $stencil, $resolved]));

            return null;
        }

        $results = new VulkanTarget(
            $width, $height, $colour[0], $stencil[0], $resolved[0], $resolved[2], $framebuffer,
            [$colour[1], $stencil[1], $resolved[1]], [$colour[2], $stencil[2], $resolved[2]], $shown,
        );
        $cleared = $this->beforehand(function (VkCommandBuffer $commands) use ($results): array {
            vkCmdBeginRenderPass($commands, $this->api->passBegin($results, true), VK_SUBPASS_CONTENTS_INLINE);
            vkCmdEndRenderPass($commands);

            return [];
        });

        if ($cleared !== VK_SUCCESS) {
            $this->bridge->logFailure("Painter [{$this->name}] could not clear a new Vulkan target, VkResult {$cleared}.");
            $this->freeOffscreen($results);

            return null;
        }

        return $results;
    }

    /**
     * A pass on a target of a caller's shape: every colour cleared to nothing, stencil to zero and
     * depth to the far value, when it clears.
     */
    private function shapedBegin(VulkanShapedTarget $target, bool $clears): VkRenderPassBeginInfo
    {
        $transparent = new VkClearValue();
        $transparent->color = new VkClearColorValue();
        $transparent->color->float32 = [0.0, 0.0, 0.0, 0.0];
        $far = new VkClearValue();
        $far->depthStencil = new VkClearDepthStencilValue();
        $far->depthStencil->depth = 1.0;
        $colours = array_fill(0, count($target->formats), $transparent);
        $values = [...$colours, $far, ...(($target->samples > 1) ? $colours : [])];

        $results = new VkRenderPassBeginInfo();
        $results->renderPass = $clears ? $target->clearing : $target->loading;
        $results->framebuffer = $target->framebuffer;
        $results->renderArea->extent->width = $target->width;
        $results->renderArea->extent->height = $target->height;
        $results->clearValueCount = count($values);
        $results->pClearValues = $values;

        return $results;
    }

    /**
     * @param list<Rect> $clear
     */
    private function clearAreas(VkCommandBuffer $commands, VulkanTarget $target, array $clear): void
    {
        $rects = [];

        foreach ($this->regions($clear, $target->width, $target->height) as $region) {
            $rect = new VkClearRect();
            $rect->rect = VulkanShapes::rect($region);
            $rect->layerCount = 1;
            $rects[] = $rect;
        }

        if (empty($rects)) {
            return;
        }

        $colour = new VkClearAttachment();
        $colour->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $colour->colorAttachment = 0;
        $colour->clearValue = new VkClearValue();
        $colour->clearValue->color = new VkClearColorValue();
        $colour->clearValue->color->float32 = [0.0, 0.0, 0.0, 0.0];
        // Stencil to zero and, when the target carries depth, depth to the far value.
        $stencil = new VkClearAttachment();
        $stencil->aspectMask = $this->api->hasDepth() ? (VK_IMAGE_ASPECT_STENCIL_BIT | VK_IMAGE_ASPECT_DEPTH_BIT) : VK_IMAGE_ASPECT_STENCIL_BIT;
        $stencil->clearValue = new VkClearValue();
        $stencil->clearValue->depthStencil = new VkClearDepthStencilValue();
        $stencil->clearValue->depthStencil->depth = 1.0;
        vkCmdClearAttachments($commands, 2, [$colour, $stencil], count($rects), $rects);
    }

    /**
     * @param array{values: array{0: VkBuffer, 1: int}|null, vertices: array{0: VkBuffer, 1: int}|null, range: int} $placed
     */
    private function writeDraw(VkCommandBuffer $commands, VulkanTarget|VulkanShapedTarget $target, ShaderDraw $draw, array $placed): void
    {
        $scissor = is_null($draw->scissor)
            ? [0, 0, $target->width, $target->height]
            : VulkanShapes::region($draw->scissor, $target->width, $target->height);

        if (is_null($scissor)) {
            return;
        }

        $bindings = array_keys($draw->textures);
        sort($bindings);
        $buffers = array_map(fn (array $native) => $native[0], $draw->buffers);
        $stored = array_keys($buffers);
        sort($stored);
        $layout = $this->pipelines->layout($bindings, $stored);
        $made = VK_SUCCESS;
        $pipeline = is_null($layout) ? null : $this->pipelines->pipeline($draw, $bindings, $layout[1], $made, ($target instanceof VulkanShapedTarget) ? $target : null);
        [$block, $block_at] = $placed['values'] ?? [$this->frame->anyData(), 0];
        $set = (is_null($pipeline) || is_null($block)) ? null : $this->pipelines->set($layout[0], $bindings, $block, $placed['range'], $draw->textures, $buffers);

        if (is_null($set)) {
            $this->bridge->logFailure("Painter [{$this->name}] could not make a Vulkan pipeline or descriptor set for a draw, VkResult {$made}.");

            return;
        }

        vkCmdBindPipeline($commands, VK_PIPELINE_BIND_POINT_GRAPHICS, $pipeline);
        vkCmdBindDescriptorSets($commands, VK_PIPELINE_BIND_POINT_GRAPHICS, $layout[1], 0, 1, [$set], 1, [$block_at]);
        vkCmdSetScissor($commands, 0, 1, [VulkanShapes::rect($scissor)]);
        $first_vertex = $draw->first;
        $first_instance = 0;

        if (is_array($draw->mesh)) {
            vkCmdBindVertexBuffers($commands, 0, 1, [$draw->mesh[0]], [0]);

            if ($draw->layout?->step === VertexStep::INSTANCE) {
                [$first_vertex, $first_instance] = [0, $draw->first];
            }
        } elseif (!is_null($placed['vertices'])) {
            vkCmdBindVertexBuffers($commands, 0, 1, [$placed['vertices'][0]], [$placed['vertices'][1]]);
        }

        if (is_array($draw->indices)) {
            vkCmdBindIndexBuffer(
                $commands, $draw->indices[0], 0,
                ($draw->index_format === IndexFormat::UINT_32) ? VK_INDEX_TYPE_UINT32 : VK_INDEX_TYPE_UINT16,
            );
            vkCmdDrawIndexed($commands, $draw->count, $draw->instances, $draw->first, 0, 0);

            return;
        }

        vkCmdDraw($commands, $draw->count, $draw->instances, $first_vertex, $first_instance);
    }

    /**
     * A buffer of the device's own holding the bytes, which are there before the frame's draws; null,
     * logged, when it could not be made.
     *
     * @return array{0: VkBuffer, 1: VkDeviceMemory}|null
     */
    private function upload(string|MemorySpan $data, int $usage, int $read_as, string $what, int $read_in = VK_PIPELINE_STAGE_VERTEX_INPUT_BIT): ?array
    {
        $length = ($data instanceof MemorySpan) ? $data->length : strlen($data);
        $made = $this->ready()
            ? $this->api->buffer(intdiv($length + 3, 4) * 4, $usage | VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT)
            : null;
        $ran = is_null($made) ? null : $this->beforehand(function (VkCommandBuffer $commands) use ($made, $data, $read_as, $read_in): ?array {
            // A string is padded to whole words, which its buffer has room for; a span is read for its length and no further.
            $staged = $this->recordWrite($commands, $made[0], 0, is_string($data) ? VulkanShapes::padded($data) : $data);

            if (!is_null($staged)) {
                vkCmdPipelineBarrier(
                    $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, $read_in, 0, 0, [],
                    1, [$this->api->written($made[0], $read_as)], 0, [],
                );
            }

            return $staged;
        });

        if ($ran !== VK_SUCCESS) {
            $reason = match (true) {
                is_null($made) => 'the device made no buffer',
                !is_null($ran) => "VkResult {$ran}",
                default => 'memory of fewer than 4 bytes cannot be read by Vulkan without reading past it',
            };
            $this->bridge->logFailure("Painter [{$this->name}] could not upload {$what} of {$length} bytes to Vulkan: {$reason}.");

            if (!is_null($made)) {
                $this->discard([$made]);
            }

            return null;
        }

        return $made;
    }

    /**
     * Writes over a buffer from $offset on. Inside a frame the write is recorded with the frame's
     * commands, so it lies in order with the draws before and after it; outside one it runs at once.
     */
    private function rewrite(mixed $held, string|MemorySpan $data, int $offset, int $read_as): bool
    {
        if (!is_array($held) || !$this->ready()) {
            return false;
        }

        $record = function (VkCommandBuffer $commands) use ($held, $data, $offset, $read_as): ?array {
            vkCmdPipelineBarrier(
                $commands, VK_PIPELINE_STAGE_VERTEX_INPUT_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [],
                1, [$this->api->rewritten($held[0], $read_as)], 0, [],
            );
            $staged = $this->recordWrite($commands, $held[0], $offset, $data);
            vkCmdPipelineBarrier(
                $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_VERTEX_INPUT_BIT, 0, 0, [],
                1, [$this->api->written($held[0], $read_as)], 0, [],
            );

            return $staged;
        };

        if ($this->status() === PaintingStatus::PAINTING) {
            $commands = $this->frame->commands();
            $staged = is_null($commands) ? null : $record($commands);
            $this->staged = [...$this->staged, ...($staged ?? [])];

            return !is_null($staged);
        }

        $this->catchUp();

        return $this->beforehand($record) === VK_SUCCESS;
    }

    /**
     * Records the writing of bytes into a buffer from $offset on. Whole 32-bit words at an offset that
     * is one go straight in with vkCmdUpdateBuffer. Anything else goes into a staging buffer, in whole
     * words, and is copied from it. A span's last 1 to 3 bytes are taken as the last word of the span,
     * so no byte past the span is read, and only those bytes are copied out of that word.
     *
     * @return list<array{0: VkBuffer, 1: VkDeviceMemory}>|null the staging buffers to let go once the
     *         commands have run; null when a span of fewer than 4 bytes cannot be read so, or the device
     *         made no staging buffer
     */
    private function recordWrite(VkCommandBuffer $commands, VkBuffer $into, int $offset, string|MemorySpan $data): ?array
    {
        $length = ($data instanceof MemorySpan) ? $data->length : strlen($data);

        if ((($offset % 4) === 0) && (($length % 4) === 0)) {
            $this->api->update($commands, $into, $offset, ($data instanceof MemorySpan) ? $data->address : $data, $length);

            return [];
        }

        $over = $length % 4;
        $whole = $length - $over;

        if (($data instanceof MemorySpan) && ($length < 4)) {
            return null;
        }

        $staging = $this->api->buffer(
            $whole + (($over > 0) ? 4 : 0),
            VK_BUFFER_USAGE_TRANSFER_SRC_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT,
            VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT,
        );

        if (is_null($staging)) {
            return null;
        }

        $copies = [];

        if ($data instanceof MemorySpan) {
            if ($whole > 0) {
                $this->api->update($commands, $staging[0], 0, $data->address, $whole);
                $copies[] = self::copy(0, $offset, $whole);
            }

            if ($over > 0) {
                $this->api->update($commands, $staging[0], $whole, $data->address + $length - 4, 4);
                $copies[] = self::copy($whole + 4 - $over, $offset + $whole, $over);
            }
        } else {
            $padded = VulkanShapes::padded($data);
            $this->api->update($commands, $staging[0], 0, $padded, strlen($padded));
            $copies[] = self::copy(0, $offset, $length);
        }

        vkCmdPipelineBarrier(
            $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [],
            1, [$this->api->written($staging[0], VK_ACCESS_TRANSFER_READ_BIT)], 0, [],
        );
        vkCmdCopyBuffer($commands, $staging[0], $into, count($copies), $copies);

        return [$staging];
    }

    /**
     * Records the writing of whole rows into an image of whole numbers, through a staging buffer, and
     * makes it ready for both stages to read. $layout is the one the image is in: undefined for one
     * just made, which holds nothing yet.
     *
     * @return list<array{0: VkBuffer, 1: VkDeviceMemory}>|null the staging buffers to let go once the
     *         commands have run; null when the device made none, and for a span of fewer than 4 bytes
     */
    private function recordRows(
        VkCommandBuffer $commands,
        VkImage $into,
        string|MemorySpan $bytes,
        int $width,
        int $row,
        int $rows,
        int $layout,
    ): ?array {
        $length = ($bytes instanceof MemorySpan) ? $bytes->length : strlen($bytes);

        // The device reads memory in whole words, and nothing is read past a span's end.
        if (($bytes instanceof MemorySpan) && ($length < 4)) {
            return null;
        }

        $staging = $this->api->buffer(
            intdiv($length + 3, 4) * 4,
            VK_BUFFER_USAGE_TRANSFER_SRC_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT,
            VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT,
        );
        $staged = is_null($staging) ? null : $this->recordWrite($commands, $staging[0], 0, is_string($bytes) ? VulkanShapes::padded($bytes) : $bytes);

        if (is_null($staged)) {
            $this->discard(is_null($staging) ? [] : [$staging]);

            return null;
        }

        $stages = VK_PIPELINE_STAGE_VERTEX_SHADER_BIT | VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT;
        $fresh = $layout === VK_IMAGE_LAYOUT_UNDEFINED;
        $copy = new VkBufferImageCopy();
        $copy->imageSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $copy->imageSubresource->layerCount = 1;
        $copy->imageOffset->y = $row;
        [$copy->imageExtent->width, $copy->imageExtent->height, $copy->imageExtent->depth] = [$width, $rows, 1];
        vkCmdPipelineBarrier(
            $commands, $fresh ? VK_PIPELINE_STAGE_TRANSFER_BIT : ($stages | VK_PIPELINE_STAGE_TRANSFER_BIT), VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [],
            1, [$this->api->written($staging[0], VK_ACCESS_TRANSFER_READ_BIT)],
            1, [$this->api->barrier($into, $layout, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, $fresh ? 0 : VK_ACCESS_SHADER_READ_BIT, VK_ACCESS_TRANSFER_WRITE_BIT)],
        );
        vkCmdCopyBufferToImage($commands, $staging[0], $into, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$copy]);
        vkCmdPipelineBarrier(
            $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, $stages, 0, 0, [], 0, [],
            1, [$this->api->barrier($into, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL, VK_ACCESS_TRANSFER_WRITE_BIT, VK_ACCESS_SHADER_READ_BIT)],
        );

        return [...$staged, $staging];
    }

    private static function dataFormat(DataFormat $format): int
    {
        return match ($format) {
            DataFormat::UBYTE => VK_FORMAT_R8_UINT,
            DataFormat::UBYTE_4 => VK_FORMAT_R8G8B8A8_UINT,
            DataFormat::SHORT => VK_FORMAT_R16_SINT,
        };
    }

    private static function copy(int $from, int $to, int $size): VkBufferCopy
    {
        $results = new VkBufferCopy();
        $results->srcOffset = $from;
        $results->dstOffset = $to;
        $results->size = $size;

        return $results;
    }

    /**
     * The device has run the frame: its descriptor sets are given back and its staging buffers let go.
     */
    private function frameDone(): void
    {
        $this->pipelines->frameDone();
        $this->discard($this->staged);
        $this->staged = [];
    }

    /**
     * @param list<array{0: VkBuffer, 1: VkDeviceMemory}> $buffers
     */
    private function discard(array $buffers): void
    {
        $device = $this->api->device();

        foreach (is_null($device) ? [] : $buffers as [$buffer, $memory]) {
            vkDestroyBuffer($device, $buffer, 0);
            vkFreeMemory($device, $memory, 0);
        }
    }

    private function unmap(int $address): void
    {
        [$buffer, $memory] = $this->memories[$address];
        vkUnmapMemory($this->api->device(), $memory);
        vkDestroyBuffer($this->api->device(), $buffer, 0);
        vkFreeMemory($this->api->device(), $memory, 0);
        unset($this->memories[$address]);
    }

    /**
     * @param array{0: \VkImage, 1: VkDeviceMemory, 2: \VkImageView} $made
     */
    private function destroyImage(array $made): void
    {
        vkDestroyImageView($this->api->device(), $made[2], 0);
        vkDestroyImage($this->api->device(), $made[0], 0);
        vkFreeMemory($this->api->device(), $made[1], 0);
    }
}
