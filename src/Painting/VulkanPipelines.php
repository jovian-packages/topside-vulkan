<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkBuffer;
use VkPipeline;
use VkDescriptorSet;
use VkPipelineLayout;
use VkDescriptorPool;
use VkWriteDescriptorSet;
use VkDescriptorPoolSize;
use VkDescriptorSetLayout;
use VkDescriptorImageInfo;
use VkDescriptorBufferInfo;
use VkDescriptorPoolCreateInfo;
use VkComputePipelineCreateInfo;
use VkPipelineLayoutCreateInfo;
use VkDescriptorSetAllocateInfo;
use VkDescriptorSetLayoutBinding;
use VkGraphicsPipelineCreateInfo;
use VkDescriptorSetLayoutCreateInfo;
use VkPipelineDynamicStateCreateInfo;
use VkPipelineShaderStageCreateInfo;
use VkVertexInputBindingDescription;
use VkPipelineViewportStateCreateInfo;
use VkVertexInputAttributeDescription;
use VkPipelineColorBlendStateCreateInfo;
use VkPipelineColorBlendAttachmentState;
use VkPipelineMultisampleStateCreateInfo;
use VkPipelineVertexInputStateCreateInfo;
use VkPipelineDepthStencilStateCreateInfo;
use VkPipelineInputAssemblyStateCreateInfo;
use VkPipelineRasterizationStateCreateInfo;
use Surface\Painting\Shading\ShaderDraw;
use Surface\Contracts\Painting\Shading\Winding;
use Surface\Contracts\Painting\Shading\CullMode;
use Surface\Contracts\Painting\Shading\VertexStep;
use Surface\Contracts\Painting\Shading\BlendFactor;
use Surface\Contracts\Painting\Shading\StencilMode;
use Surface\Contracts\Painting\Shading\VertexFormat;
use Surface\Contracts\Painting\Shading\VertexLayout;
use Surface\Contracts\Painting\Shading\DepthCompare;

/**
 * One painter's pipelines, descriptor layouts and descriptor sets.
 *
 * A SPIR-V module says what it binds and PHP reads no module, so a descriptor layout comes from the
 * draw: binding 0 a uniform buffer read at the draw's offset, and a combined image sampler at each
 * binding the draw brings a texture at, and a storage buffer at each it brings a buffer at. Vulkan lets
 * a layout hold bindings a shader does not use. A compute's layout is made the same way, for its stage.
 */
final class VulkanPipelines
{
    /** @var array<string, array{0: VkDescriptorSetLayout, 1: VkPipelineLayout}|false> by the texture and buffer bindings a draw brings */
    private array $layouts = [];

    /** @var array<string, VkPipeline|false> */
    private array $pipelines = [];

    /** @var list<VkDescriptorPool> */
    private array $pools = [];
    private int $pool_index = 0;

    /** The set of the draw before, used again while what it binds is the same. */
    private ?VkDescriptorSet $last_set = null;
    private string $last_key = '';

    public function __construct(
        private readonly VulkanPaintingAPI $api,
    ) {}

    /**
     * The descriptor layout and pipeline layout for a draw's texture bindings; null when Vulkan made
     * neither.
     *
     * @param list<int> $bindings sorted
     * @param list<int> $buffers sorted
     * @return array{0: VkDescriptorSetLayout, 1: VkPipelineLayout}|null
     */
    public function layout(array $bindings, array $buffers = [], bool $computes = false): ?array
    {
        $key = implode(',', $bindings).'|'.implode(',', $buffers).($computes ? '|computes' : '');

        if (!array_key_exists($key, $this->layouts)) {
            $stages = $computes ? VK_SHADER_STAGE_COMPUTE_BIT : (VK_SHADER_STAGE_VERTEX_BIT | VK_SHADER_STAGE_FRAGMENT_BIT);
            $described = [self::binding(0, VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER_DYNAMIC, $stages)];

            foreach ($bindings as $binding) {
                if ($binding !== 0) {
                    $described[] = self::binding($binding, VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER, $stages);
                }
            }

            foreach ($buffers as $binding) {
                $described[] = self::binding($binding, VK_DESCRIPTOR_TYPE_STORAGE_BUFFER, $stages);
            }

            $info = new VkDescriptorSetLayoutCreateInfo();
            $info->bindingCount = count($described);
            $info->pBindings = $described;
            $this->layouts[$key] = false;

            if (vkCreateDescriptorSetLayout($this->api->device(), $info, 0, $set_layout) === VK_SUCCESS) {
                $outer = new VkPipelineLayoutCreateInfo();
                $outer->setLayoutCount = 1;
                $outer->pSetLayouts = [$set_layout];

                if (vkCreatePipelineLayout($this->api->device(), $outer, 0, $pipeline_layout) === VK_SUCCESS) {
                    $this->layouts[$key] = [$set_layout, $pipeline_layout];
                } else {
                    vkDestroyDescriptorSetLayout($this->api->device(), $set_layout, 0);
                }
            }
        }

        return $this->layouts[$key] ?: null;
    }

    /**
     * A set for the draw, or the set of the draw before it when what they bind is the same; null
     * when Vulkan hands none.
     *
     * @param list<int> $bindings sorted
     * @param array<int, array{0: mixed, 1: \Surface\Contracts\Drawing\Commands\ImageFilter, 2: \Surface\Contracts\Drawing\Commands\Spread}> $textures
     * @param array<int, VkBuffer> $buffers by binding
     */
    public function set(VkDescriptorSetLayout $layout, array $bindings, VkBuffer $buffer, int $range, array $textures, array $buffers = []): ?VkDescriptorSet
    {
        $key = implode(',', $bindings).'|'.spl_object_id($buffer).'|'.$range;

        foreach ($textures as $binding => [$native, $filter, $spread]) {
            $key .= "|{$binding}:".spl_object_id($native).":{$filter->name}:{$spread->name}";
        }

        foreach ($buffers as $binding => $held) {
            $key .= "|{$binding}=".spl_object_id($held);
        }

        if (!is_null($this->last_set) && ($key === $this->last_key)) {
            return $this->last_set;
        }

        $set = $this->allocate($layout);

        if (is_null($set)) {
            return null;
        }

        $block = new VkDescriptorBufferInfo();
        $block->buffer = $buffer;
        $block->range = $range;
        $write = new VkWriteDescriptorSet();
        $write->dstSet = $set;
        $write->dstBinding = 0;
        $write->descriptorCount = 1;
        $write->descriptorType = VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER_DYNAMIC;
        $write->pBufferInfo = [$block];
        $writes = [$write];

        foreach ($textures as $binding => [$native, $filter, $spread]) {
            [$view, $read_in] = match (true) {
                $native instanceof VulkanTarget => [$native->resolved_view, VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL],
                $native instanceof VulkanTexture => [$native->view, VK_IMAGE_LAYOUT_SHADER_READ_ONLY_OPTIMAL],
                $native instanceof VulkanRead => [$native->view, $native->layout],
                default => [null, 0],
            };
            $sampler = $this->api->sampler($filter, $spread);

            if (is_null($view) || is_null($sampler) || ($binding === 0)) {
                continue;
            }

            $image = new VkDescriptorImageInfo();
            $image->sampler = $sampler;
            $image->imageView = $view;
            $image->imageLayout = $read_in;
            $write = new VkWriteDescriptorSet();
            $write->dstSet = $set;
            $write->dstBinding = $binding;
            $write->descriptorCount = 1;
            $write->descriptorType = VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER;
            $write->pImageInfo = [$image];
            $writes[] = $write;
        }

        foreach ($buffers as $binding => $held) {
            $whole = new VkDescriptorBufferInfo();
            $whole->buffer = $held;
            $whole->range = VK_WHOLE_SIZE;
            $write = new VkWriteDescriptorSet();
            $write->dstSet = $set;
            $write->dstBinding = $binding;
            $write->descriptorCount = 1;
            $write->descriptorType = VK_DESCRIPTOR_TYPE_STORAGE_BUFFER;
            $write->pBufferInfo = [$whole];
            $writes[] = $write;
        }

        vkUpdateDescriptorSets($this->api->device(), count($writes), $writes, 0, []);
        $this->last_set = $set;
        $this->last_key = $key;

        return $set;
    }

    /**
     * The sets of the pass before are not used again in a new pass.
     */
    public function newPass(): void
    {
        $this->last_set = null;
    }

    /**
     * Gives back every set a frame used, once the device has run the frame.
     */
    public function frameDone(): void
    {
        foreach ($this->pools as $pool) {
            vkResetDescriptorPool($this->api->device(), $pool, 0);
        }

        $this->pool_index = 0;
        $this->last_set = null;
    }

    /**
     * The pipeline for a draw's program, vertex layout, blending, stencil test, depth test, facing and
     * topology, and for the formats and samples of the target it draws into, made once for each
     * distinct set of them; null when Vulkan made none, with $result its answer.
     *
     * @param list<int> $bindings sorted
     * @param VulkanShapedTarget|null $shaped the target of a caller's shape the draw goes into; null for the frame and every target made like it
     */
    public function pipeline(ShaderDraw $draw, array $bindings, VkPipelineLayout $layout, ?int &$result = null, ?VulkanShapedTarget $shaped = null): ?VkPipeline
    {
        /** @var VulkanProgram $program */
        $program = $draw->program;
        $result = VK_SUCCESS;
        $key = implode('|', [
            spl_object_id($program),
            self::layoutKey($draw->layout),
            $draw->color_source->value,
            $draw->color_target->value,
            $draw->alpha_source->value,
            $draw->alpha_target->value,
            $draw->writes_color ? 'writes' : 'masks',
            $draw->stencil->value,
            $draw->depth->value,
            $draw->writes_depth ? 'depth' : 'keeps',
            $draw->cull->value,
            ($draw->cull === CullMode::NONE) ? 'either' : $draw->front->value,
            $draw->strip ? 'strip' : 'list',
            implode(',', $bindings).';'.implode(',', array_keys($draw->buffers)),
            $shaped?->signature() ?? 'frame',
        ]);

        if (!array_key_exists($key, $this->pipelines)) {
            $info = new VkGraphicsPipelineCreateInfo();
            $info->stageCount = 2;
            $info->pStages = [
                self::stage(VK_SHADER_STAGE_VERTEX_BIT, $program->vertex, $program->vertex_entry),
                self::stage(VK_SHADER_STAGE_FRAGMENT_BIT, $program->fragment, $program->fragment_entry),
            ];
            $info->pVertexInputState = self::vertexInput($draw->layout);
            $info->pInputAssemblyState = new VkPipelineInputAssemblyStateCreateInfo();
            $info->pInputAssemblyState->topology = $draw->strip ? VK_PRIMITIVE_TOPOLOGY_TRIANGLE_STRIP : VK_PRIMITIVE_TOPOLOGY_TRIANGLE_LIST;
            $info->pViewportState = new VkPipelineViewportStateCreateInfo();
            $info->pViewportState->viewportCount = 1;
            $info->pViewportState->scissorCount = 1;
            $info->pRasterizationState = new VkPipelineRasterizationStateCreateInfo();
            $info->pRasterizationState->polygonMode = VK_POLYGON_MODE_FILL;
            $info->pRasterizationState->cullMode = match ($draw->cull) {
                CullMode::NONE => VK_CULL_MODE_NONE,
                CullMode::BACK => VK_CULL_MODE_BACK_BIT,
                CullMode::FRONT => VK_CULL_MODE_FRONT_BIT,
            };
            // Vulkan reads a triangle's winding in the framebuffer, as the picture is shown, so a draw's
            // winding is Vulkan's own. A draw that culls nothing keeps the winding every draw had before
            // a draw could say, which the stencil's two faces go by.
            $info->pRasterizationState->frontFace = (($draw->cull !== CullMode::NONE) && ($draw->front === Winding::CLOCKWISE))
                ? VK_FRONT_FACE_CLOCKWISE
                : VK_FRONT_FACE_COUNTER_CLOCKWISE;
            $info->pRasterizationState->lineWidth = 1.0;
            $info->pMultisampleState = new VkPipelineMultisampleStateCreateInfo();
            $info->pMultisampleState->rasterizationSamples = $shaped?->samples ?? VK_SAMPLE_COUNT_4_BIT;
            $info->pDepthStencilState = self::stencil($draw->stencil, $draw->depth, $draw->writes_depth);
            $info->pColorBlendState = self::blend($draw, is_null($shaped) ? 1 : count($shaped->formats));
            $info->pDynamicState = new VkPipelineDynamicStateCreateInfo();
            $info->pDynamicState->dynamicStateCount = 2;
            $info->pDynamicState->pDynamicStates = [VK_DYNAMIC_STATE_VIEWPORT, VK_DYNAMIC_STATE_SCISSOR];
            $info->layout = $layout;
            $info->renderPass = $shaped?->loading ?? $this->api->renderPass(false);
            $result = vkCreateGraphicsPipelines($this->api->device(), 0, 1, [$info], 0, $pipelines);
            $this->pipelines[$key] = ($result === VK_SUCCESS) ? $pipelines[0] : false;
        }

        return $this->pipelines[$key] ?: null;
    }

    /**
     * The pipeline for a compute program and the layout it is run with, made once for each; null when
     * Vulkan made none, with $result its answer.
     */
    public function computing(VulkanCompute $program, VkPipelineLayout $layout, ?int &$result = null): ?VkPipeline
    {
        $result = VK_SUCCESS;
        $key = spl_object_id($program).'|computes|'.spl_object_id($layout);

        if (!array_key_exists($key, $this->pipelines)) {
            $info = new VkComputePipelineCreateInfo();
            $info->stage = self::stage(VK_SHADER_STAGE_COMPUTE_BIT, $program->module, $program->entry);
            $info->layout = $layout;
            $result = vkCreateComputePipelines($this->api->device(), 0, 1, [$info], 0, $pipelines);
            $this->pipelines[$key] = ($result === VK_SUCCESS) ? $pipelines[0] : false;
        }

        return $this->pipelines[$key] ?: null;
    }

    /**
     * Destroys the pipelines made from a program that is being let go.
     */
    public function forget(VulkanProgram|VulkanCompute $program): void
    {
        $prefix = spl_object_id($program).'|';

        foreach ($this->pipelines as $key => $pipeline) {
            if (str_starts_with($key, $prefix)) {
                if ($pipeline !== false) {
                    vkDestroyPipeline($this->api->device(), $pipeline, 0);
                }

                unset($this->pipelines[$key]);
            }
        }
    }

    public function release(): void
    {
        $device = $this->api->device();

        if (!is_null($device)) {
            foreach ($this->pipelines as $pipeline) {
                if ($pipeline !== false) {
                    vkDestroyPipeline($device, $pipeline, 0);
                }
            }

            foreach ($this->layouts as $layout) {
                if ($layout !== false) {
                    vkDestroyPipelineLayout($device, $layout[1], 0);
                    vkDestroyDescriptorSetLayout($device, $layout[0], 0);
                }
            }

            foreach ($this->pools as $pool) {
                vkDestroyDescriptorPool($device, $pool, 0);
            }
        }

        $this->pipelines = [];
        $this->layouts = [];
        $this->pools = [];
        $this->pool_index = 0;
        $this->last_set = null;
    }

    /**
     * A set from the pool in use, or from the next pool when that one is spent.
     */
    private function allocate(VkDescriptorSetLayout $layout): ?VkDescriptorSet
    {
        for ($tries = 0; $tries < 2; $tries++) {
            if (!isset($this->pools[$this->pool_index])) {
                $blocks = new VkDescriptorPoolSize();
                $blocks->type = VK_DESCRIPTOR_TYPE_UNIFORM_BUFFER_DYNAMIC;
                $blocks->descriptorCount = 1024;
                $images = new VkDescriptorPoolSize();
                $images->type = VK_DESCRIPTOR_TYPE_COMBINED_IMAGE_SAMPLER;
                $images->descriptorCount = 4096;
                $info = new VkDescriptorPoolCreateInfo();
                $info->maxSets = 1024;
                $stored = new VkDescriptorPoolSize();
                $stored->type = VK_DESCRIPTOR_TYPE_STORAGE_BUFFER;
                $stored->descriptorCount = 4096;
                $info->poolSizeCount = 3;
                $info->pPoolSizes = [$blocks, $images, $stored];

                if (vkCreateDescriptorPool($this->api->device(), $info, 0, $pool) !== VK_SUCCESS) {
                    return null;
                }

                $this->pools[$this->pool_index] = $pool;
            }

            $allocate = new VkDescriptorSetAllocateInfo();
            $allocate->descriptorPool = $this->pools[$this->pool_index];
            $allocate->descriptorSetCount = 1;
            $allocate->pSetLayouts = [$layout];

            if (vkAllocateDescriptorSets($this->api->device(), $allocate, $sets) === VK_SUCCESS) {
                return $sets[0];
            }

            $this->pool_index++;
        }

        return null;
    }

    private static function binding(int $binding, int $type, int $stages): VkDescriptorSetLayoutBinding
    {
        $results = new VkDescriptorSetLayoutBinding();
        $results->binding = $binding;
        $results->descriptorType = $type;
        $results->descriptorCount = 1;
        $results->stageFlags = $stages;

        return $results;
    }

    private static function stage(int $bit, \VkShaderModule $module, string $entry): VkPipelineShaderStageCreateInfo
    {
        $results = new VkPipelineShaderStageCreateInfo();
        $results->stage = $bit;
        $results->module = $module;
        $results->pName = $entry;

        return $results;
    }

    private static function vertexInput(?VertexLayout $layout): VkPipelineVertexInputStateCreateInfo
    {
        $results = new VkPipelineVertexInputStateCreateInfo();

        if (!is_null($layout)) {
            $binding = new VkVertexInputBindingDescription();
            $binding->stride = $layout->stride;
            $binding->inputRate = ($layout->step === VertexStep::INSTANCE) ? VK_VERTEX_INPUT_RATE_INSTANCE : VK_VERTEX_INPUT_RATE_VERTEX;
            $attributes = [];

            foreach ($layout->attributes as $attribute) {
                $described = new VkVertexInputAttributeDescription();
                $described->location = $attribute->location;
                $described->format = self::format($attribute->format);
                $described->offset = $attribute->offset;
                $attributes[] = $described;
            }

            $results->vertexBindingDescriptionCount = 1;
            $results->pVertexBindingDescriptions = [$binding];
            $results->vertexAttributeDescriptionCount = count($attributes);
            $results->pVertexAttributeDescriptions = $attributes;
        }

        return $results;
    }

    /**
     * Vulkan writes depth only while its test is on, so a draw that writes it and passes always has
     * the test on with a compare that always passes.
     */
    private static function stencil(StencilMode $mode, DepthCompare $depth, bool $writes_depth): VkPipelineDepthStencilStateCreateInfo
    {
        $results = new VkPipelineDepthStencilStateCreateInfo();
        $results->depthTestEnable = $writes_depth || ($depth !== DepthCompare::ALWAYS);
        $results->depthWriteEnable = $writes_depth;
        $results->depthCompareOp = match ($depth) {
            DepthCompare::ALWAYS => VK_COMPARE_OP_ALWAYS,
            DepthCompare::NEVER => VK_COMPARE_OP_NEVER,
            DepthCompare::LESS => VK_COMPARE_OP_LESS,
            DepthCompare::LESS_OR_EQUAL => VK_COMPARE_OP_LESS_OR_EQUAL,
            DepthCompare::EQUAL => VK_COMPARE_OP_EQUAL,
            DepthCompare::NOT_EQUAL => VK_COMPARE_OP_NOT_EQUAL,
            DepthCompare::GREATER_OR_EQUAL => VK_COMPARE_OP_GREATER_OR_EQUAL,
            DepthCompare::GREATER => VK_COMPARE_OP_GREATER,
        };
        $results->stencilTestEnable = $mode !== StencilMode::NONE;
        [$compare, $front, $back] = match ($mode) {
            StencilMode::NONE => [VK_COMPARE_OP_ALWAYS, VK_STENCIL_OP_KEEP, VK_STENCIL_OP_KEEP],
            StencilMode::NON_ZERO => [VK_COMPARE_OP_ALWAYS, VK_STENCIL_OP_INCREMENT_AND_WRAP, VK_STENCIL_OP_DECREMENT_AND_WRAP],
            StencilMode::EVEN_ODD => [VK_COMPARE_OP_ALWAYS, VK_STENCIL_OP_INVERT, VK_STENCIL_OP_INVERT],
            StencilMode::COVER => [VK_COMPARE_OP_NOT_EQUAL, VK_STENCIL_OP_ZERO, VK_STENCIL_OP_ZERO],
        };

        foreach ([[$results->front, $front], [$results->back, $back]] as [$face, $passes]) {
            $face->failOp = VK_STENCIL_OP_KEEP;
            $face->passOp = $passes;
            $face->depthFailOp = VK_STENCIL_OP_KEEP;
            $face->compareOp = $compare;
            $face->compareMask = 0xFF;
            $face->writeMask = 0xFF;
            $face->reference = 0;
        }

        return $results;
    }

    /**
     * A draw's blend applies to every colour it writes.
     */
    private static function blend(ShaderDraw $draw, int $colours): VkPipelineColorBlendStateCreateInfo
    {
        $attachment = new VkPipelineColorBlendAttachmentState();
        $attachment->blendEnable = true;
        $attachment->srcColorBlendFactor = self::factor($draw->color_source);
        $attachment->dstColorBlendFactor = self::factor($draw->color_target);
        $attachment->colorBlendOp = VK_BLEND_OP_ADD;
        $attachment->srcAlphaBlendFactor = self::factor($draw->alpha_source);
        $attachment->dstAlphaBlendFactor = self::factor($draw->alpha_target);
        $attachment->alphaBlendOp = VK_BLEND_OP_ADD;
        $attachment->colorWriteMask = $draw->writes_color
            ? VK_COLOR_COMPONENT_R_BIT | VK_COLOR_COMPONENT_G_BIT | VK_COLOR_COMPONENT_B_BIT | VK_COLOR_COMPONENT_A_BIT
            : 0;
        $results = new VkPipelineColorBlendStateCreateInfo();
        $results->attachmentCount = $colours;
        $results->pAttachments = array_fill(0, $colours, $attachment);

        return $results;
    }

    private static function layoutKey(?VertexLayout $layout): string
    {
        $results = 'none';

        if (!is_null($layout)) {
            $results = "{$layout->stride}:{$layout->step->value}";

            foreach ($layout->attributes as $attribute) {
                $results .= ":{$attribute->location}={$attribute->format->value}@{$attribute->offset}";
            }
        }

        return $results;
    }

    private static function factor(BlendFactor $factor): int
    {
        return match ($factor) {
            BlendFactor::ZERO => VK_BLEND_FACTOR_ZERO,
            BlendFactor::ONE => VK_BLEND_FACTOR_ONE,
            BlendFactor::SRC_ALPHA => VK_BLEND_FACTOR_SRC_ALPHA,
            BlendFactor::ONE_MINUS_SRC_ALPHA => VK_BLEND_FACTOR_ONE_MINUS_SRC_ALPHA,
            BlendFactor::ONE_MINUS_SRC_COLOR => VK_BLEND_FACTOR_ONE_MINUS_SRC_COLOR,
        };
    }

    private static function format(VertexFormat $format): int
    {
        return match ($format) {
            VertexFormat::FLOAT => VK_FORMAT_R32_SFLOAT,
            VertexFormat::FLOAT_2 => VK_FORMAT_R32G32_SFLOAT,
            VertexFormat::FLOAT_3 => VK_FORMAT_R32G32B32_SFLOAT,
            VertexFormat::FLOAT_4 => VK_FORMAT_R32G32B32A32_SFLOAT,
            VertexFormat::UBYTE_4_NORMALIZED => VK_FORMAT_R8G8B8A8_UNORM,
            VertexFormat::UINT => VK_FORMAT_R32_UINT,
        };
    }
}
