<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkBuffer;
use VkViewport;
use VkClearRect;
use VkClearValue;
use VkDeviceMemory;
use VkCommandBuffer;
use VkClearAttachment;
use VkClearColorValue;
use VkBufferImageCopy;
use VkFramebufferCreateInfo;
use VkClearDepthStencilValue;
use VkShaderModuleCreateInfo;
use Surface\Painting\Shading\ShaderDraw;
use Surface\Painting\Shading\ShaderPainter;
use Surface\Contracts\Drawing\PixelFormat;
use Surface\Contracts\Drawing\PixelMemory;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Contracts\Drawing\Commands\Rect;
use Surface\Contracts\Drawing\Commands\Image;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\VertexLayout;

/**
 * Paints with Vulkan: the hooks a shader painter asks for, written with ext-vulkan. It holds no
 * shader.
 *
 * Bytes reach the device through vkCmdUpdateBuffer alone, which may not be called inside a render
 * pass. So a pass is a list until it ends: endPass() writes every draw's vertices and values into the
 * frame's data buffer, then the render pass with its draws. A frame's commands are submitted once,
 * when it is shown or read.
 */
class VulkanPainter extends ShaderPainter
{
    private VulkanFrame $frame;
    private VulkanPipelines $pipelines;
    private VulkanOutput $output;
    private ?VulkanWindow $window = null;

    /** @var array{target: VulkanTarget, clear: list<Rect>, draws: list<ShaderDraw>}|null the pass that is open */
    private ?array $pass = null;

    /** @var array<int, array{0: VkBuffer, 1: VkDeviceMemory}> the buffers mapped behind memory lent for a frame, by address */
    private array $memories = [];

    public function __construct(
        string $name,
        VulkanPaintingBridge $bridge,
        private readonly VulkanPaintingAPI $api,
        private readonly string $language,
    ) {
        parent::__construct($name, $bridge);
        $this->frame = new VulkanFrame($api);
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

            $this->frame->release();
        }

        $this->window = null;
        $this->pass = null;
        $this->memories = [];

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

    protected function compileShader(ShaderSource $vertex, ShaderSource $fragment): mixed
    {
        $modules = [];

        foreach ([$vertex, $fragment] as $source) {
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

                foreach ($modules as $kept) {
                    vkDestroyShaderModule($this->api->device(), $kept, 0);
                }

                return null;
            }

            $modules[] = $module;
        }

        return new VulkanProgram($modules[0], $vertex->entry, $modules[1], $fragment->entry);
    }

    protected function freeShader(mixed $program): void
    {
        if (($program instanceof VulkanProgram) && !is_null($this->api->device())) {
            vkDeviceWaitIdle($this->api->device());
            $this->pipelines->forget($program);
            vkDestroyShaderModule($this->api->device(), $program->vertex, 0);
            vkDestroyShaderModule($this->api->device(), $program->fragment, 0);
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

    protected function freeFrameTarget(mixed $target): void
    {
        $this->freeOffscreen($target);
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

        vkDeviceWaitIdle($device);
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

    /**
     * The pixels go into a staging buffer laid out as the memory is, in the pieces vkCmdUpdateBuffer
     * carries, and from it into the image, in commands run at once: the base makes an image while a
     * pass is open, and it must hold its pixels before that pass is written.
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
            $ran = $this->frame->atOnce(function (VkCommandBuffer $commands) use ($made, $staging, $memory, $bytes, $copy): void {
                $this->api->update($commands, $staging[0], 0, $memory->address, $bytes);
                vkCmdPipelineBarrier(
                    $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_TRANSFER_BIT, 0, 0, [],
                    1, [$this->api->written($staging[0], VK_ACCESS_TRANSFER_READ_BIT)],
                    1, [$this->api->barrier($made[0], VK_IMAGE_LAYOUT_UNDEFINED, VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 0, VK_ACCESS_TRANSFER_WRITE_BIT)],
                );
                vkCmdCopyBufferToImage($commands, $staging[0], $made[0], VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, 1, [$copy]);
                vkCmdPipelineBarrier(
                    $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_FRAGMENT_SHADER_BIT, 0, 0, [], 0, [],
                    1, [$this->api->barrier($made[0], VK_IMAGE_LAYOUT_TRANSFER_DST_OPTIMAL, VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL, VK_ACCESS_TRANSFER_WRITE_BIT, VK_ACCESS_SHADER_READ_BIT)],
                );
            });
            vkDestroyBuffer($this->api->device(), $staging[0], 0);
            vkFreeMemory($this->api->device(), $staging[1], 0);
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
            vkDeviceWaitIdle($this->api->device());
            $this->destroyImage([$texture->image, $texture->memory, $texture->view]);
        }
    }

    protected function makeMesh(string $data, VertexLayout $layout): mixed
    {
        $padded = VulkanShapes::padded($data);
        $made = $this->ready()
            ? $this->api->buffer(strlen($padded), VK_BUFFER_USAGE_VERTEX_BUFFER_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT)
            : null;
        $ran = is_null($made) ? null : $this->frame->atOnce(function (VkCommandBuffer $commands) use ($made, $padded): void {
            $this->api->update($commands, $made[0], 0, $padded, strlen($padded));
            vkCmdPipelineBarrier(
                $commands, VK_PIPELINE_STAGE_TRANSFER_BIT, VK_PIPELINE_STAGE_VERTEX_INPUT_BIT, 0, 0, [],
                1, [$this->api->written($made[0], VK_ACCESS_VERTEX_ATTRIBUTE_READ_BIT)], 0, [],
            );
        });

        if ($ran !== VK_SUCCESS) {
            $reason = is_null($ran) ? 'the device made no buffer' : "VkResult {$ran}";
            $this->bridge->logFailure("Painter [{$this->name}] could not upload a mesh of ".strlen($data)." bytes to Vulkan: {$reason}.");

            if (!is_null($made)) {
                vkDestroyBuffer($this->api->device(), $made[0], 0);
                vkFreeMemory($this->api->device(), $made[1], 0);
            }

            return null;
        }

        return $made;
    }

    protected function freeMesh(mixed $mesh): void
    {
        if (is_array($mesh) && !is_null($this->api->device())) {
            vkDeviceWaitIdle($this->api->device());
            vkDestroyBuffer($this->api->device(), $mesh[0], 0);
            vkFreeMemory($this->api->device(), $mesh[1], 0);
        }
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
            vkDeviceWaitIdle($this->api->device());
            $this->unmap($memory->address);
        }
    }

    protected function beginPass(mixed $target, array $clear): bool
    {
        if (!($target instanceof VulkanTarget) || is_null($this->frame->commands())) {
            $this->bridge->logFailure("Painter [{$this->name}] could not open a Vulkan pass: its device or its commands are gone.");

            return false;
        }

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
        vkCmdBeginRenderPass($commands, $this->api->passBegin($target, $whole), VK_SUBPASS_CONTENTS_INLINE);
        $viewport = new VkViewport();
        $viewport->width = (float) $target->width;
        $viewport->height = (float) $target->height;
        $viewport->maxDepth = 1.0;
        vkCmdSetViewport($commands, 0, 1, [$viewport]);

        if (!$whole) {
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
        $this->pipelines->frameDone();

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
        $this->pipelines->frameDone();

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
        $cleared = $this->frame->atOnce(function (VkCommandBuffer $commands) use ($results): void {
            vkCmdBeginRenderPass($commands, $this->api->passBegin($results, true), VK_SUBPASS_CONTENTS_INLINE);
            vkCmdEndRenderPass($commands);
        });

        if ($cleared !== VK_SUCCESS) {
            $this->bridge->logFailure("Painter [{$this->name}] could not clear a new Vulkan target, VkResult {$cleared}.");
            $this->freeOffscreen($results);

            return null;
        }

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
        $stencil = new VkClearAttachment();
        $stencil->aspectMask = VK_IMAGE_ASPECT_STENCIL_BIT;
        $stencil->clearValue = new VkClearValue();
        $stencil->clearValue->depthStencil = new VkClearDepthStencilValue();
        vkCmdClearAttachments($commands, 2, [$colour, $stencil], count($rects), $rects);
    }

    /**
     * @param array{values: array{0: VkBuffer, 1: int}|null, vertices: array{0: VkBuffer, 1: int}|null, range: int} $placed
     */
    private function writeDraw(VkCommandBuffer $commands, VulkanTarget $target, ShaderDraw $draw, array $placed): void
    {
        $scissor = is_null($draw->scissor)
            ? [0, 0, $target->width, $target->height]
            : VulkanShapes::region($draw->scissor, $target->width, $target->height);

        if (is_null($scissor)) {
            return;
        }

        $bindings = array_keys($draw->textures);
        sort($bindings);
        $layout = $this->pipelines->layout($bindings);
        $made = VK_SUCCESS;
        $pipeline = is_null($layout) ? null : $this->pipelines->pipeline($draw, $bindings, $layout[1], $made);
        [$block, $block_at] = $placed['values'] ?? [$this->frame->anyData(), 0];
        $set = (is_null($pipeline) || is_null($block)) ? null : $this->pipelines->set($layout[0], $bindings, $block, $placed['range'], $draw->textures);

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

        vkCmdDraw($commands, $draw->count, $draw->instances, $first_vertex, $first_instance);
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
