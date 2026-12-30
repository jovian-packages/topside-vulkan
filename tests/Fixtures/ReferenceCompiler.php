<?php

namespace Jovian\Graphics\Vulkan\Tests\Fixtures;

use RuntimeException;
use Surface\Contracts\Painting\Shading\ShaderStage;
use Surface\Contracts\Painting\Shading\ShaderSource;
use Surface\Contracts\Painting\Shading\ShaderCompiler;
use Surface\Contracts\Painting\Shading\ShaderConversion;

/** Compile the test suite's single-entry GLSL 450 stages where the painter runs. */
final class ReferenceCompiler implements ShaderCompiler
{
    public function __construct()
    {
        if (glslang_initialize_process() !== 1) {
            throw new RuntimeException('Cannot initialize glslang.');
        }
    }

    public function conversions(): array
    {
        return [new ShaderConversion('glsl', 'spirv')];
    }

    public function compile(ShaderSource $source, string $to): ShaderSource
    {
        if ($to !== 'spirv' || $source->language !== 'glsl') {
            throw new RuntimeException('The reference compiler only converts GLSL to SPIR-V.');
        }

        $input = new \glslang_input_t();
        $input->language = GLSLANG_SOURCE_GLSL;
        $input->stage = match ($source->stage) {
            ShaderStage::VERTEX => GLSLANG_STAGE_VERTEX,
            ShaderStage::FRAGMENT => GLSLANG_STAGE_FRAGMENT,
            ShaderStage::COMPUTE => GLSLANG_STAGE_COMPUTE,
        };
        $input->client = GLSLANG_CLIENT_VULKAN;
        $input->client_version = GLSLANG_TARGET_VULKAN_1_0;
        $input->target_language = GLSLANG_TARGET_SPV;
        $input->target_language_version = GLSLANG_TARGET_SPV_1_0;
        $input->code = $source->code;
        $input->default_version = 450;
        $input->default_profile = GLSLANG_NO_PROFILE;
        $input->messages = GLSLANG_MSG_SPV_RULES_BIT | GLSLANG_MSG_VULKAN_RULES_BIT;
        $input->resource = glslang_default_resource();
        $shader = glslang_shader_create($input) ?? throw new RuntimeException('Cannot create shader.');
        $program = null;

        try {
            if (!glslang_shader_preprocess($shader, $input) || !glslang_shader_parse($shader, $input)) {
                throw new RuntimeException(glslang_shader_get_info_log($shader));
            }
            $program = glslang_program_create();
            glslang_program_add_shader($program, $shader);
            if (!glslang_program_link($program, $input->messages)) {
                throw new RuntimeException(glslang_program_get_info_log($program));
            }
            glslang_program_SPIRV_generate($program, $input->stage);
            glslang_program_SPIRV_get($program, $words);
            if (!$words) {
                throw new RuntimeException(glslang_program_SPIRV_get_messages($program) ?: 'Empty SPIR-V module.');
            }

            return new ShaderSource('spirv', $source->stage, $words);
        } finally {
            if ($program) {
                glslang_program_delete($program);
            }
            glslang_shader_delete($shader);
        }
    }

    public function refusal(): ?string
    {
        return null;
    }

    public function release(): void
    {
        glslang_finalize_process();
    }
}
