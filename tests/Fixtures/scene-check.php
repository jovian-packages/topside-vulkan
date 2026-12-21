<?php

/*
 * The app and the scene check this package's tests share, the routed-scenes child included. The
 * app is one that paints with Vulkan and compiles topside's reference role shaders from GLSL 450:
 * glslang makes the SPIR-V Vulkan reads. VULKAN_DEVICE names the device to paint with.
 */

use Voyager\Config\Repository;
use Voyager\Core\RenderedInstance;
use Surface\Painting\Testing\SceneCheck;
use Surface\Painting\Testing\SamplePoint;
use Surface\Contracts\Drawing\Commands\BlendMode;
use Surface\Painting\Testing\RoleShaders;
use Surface\Painting\PaintingServiceProvider;
use Jovian\Graphics\Vulkan\Providers\VulkanServiceProvider;
use Jovian\Graphics\Vulkan\Tests\Fixtures\SceneProvider;
use Jovian\Graphics\Vulkan\Tests\Fixtures\TextLine;
use Surface\Contracts\Drawing\Commands\FontSource;

function makeVulkanApp(?object $log = null): RenderedInstance
{
    $root = dirname(__DIR__, 2);
    $app = new RenderedInstance($root);
    $app->registerInstance('config', new Repository([
        'painting' => require "{$root}/vendor/venusian/topside/config/painting.php",
    ]));
    $app['config']['painting.compilers'] = ['reference'];
    $app['config']['painting.shader-compilers.reference.provider'] = SceneProvider::class;
    $app['config']['painting.shader-cache'] = null;
    $app['config']['painting.libraries.vulkan.device'] = getenv('VULKAN_DEVICE') ?: null;

    if (!is_null($log)) {
        $app->registerInstance('log', $log);
    }

    foreach ([PaintingServiceProvider::class, SceneProvider::class, VulkanServiceProvider::class] as $provider) {
        $app->register($provider);
    }

    return $app;
}

function makeVulkanTextApp(?object $log = null): RenderedInstance
{
    $app = makeVulkanApp($log);
    $app['config']['painting.default'] = 'vulkan';
    $app['config']['painting.text'] = 'blend2d';

    return $app;
}

function bodyLine(): TextLine
{
    $font = PHP_OS_FAMILY === 'Darwin'
        ? '/System/Library/Fonts/Helvetica.ttc'
        : '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';

    return new TextLine(new FontSource($font), 32.0, 'Hamburgefonstiv 0123');
}

/**
 * Every shared scene, drawn with the reference role shaders.
 */
function vulkanSceneCheck(): SceneCheck
{
    return (new SceneCheck(
        fn(int $bytes) => posi_mem_alloc($bytes),
        fn(int $address, string $bytes) => posi_mem_write($address, $bytes),
        fn(int $address, int $bytes, int $offset) => posi_mem_read($address, $bytes, $offset),
        fn(int $address) => posi_mem_free($address),
    ))
        ->shaders(RoleShaders::set('glsl'))
        // A shader painter blends with factors: NORMAL, SCREEN and ADD; every other mode draws as NORMAL.
        ->fallback('blend_modes', 'does not support blend mode', fn(SamplePoint $point) => !in_array(
            $point->blend_mode,
            [BlendMode::NORMAL, BlendMode::SCREEN, BlendMode::ADD],
            true,
        ))
        ->fallback('blend_inside_clip', 'does not support blend mode [MULTIPLY]');
}

/** Caller-owned memory requires a host image copy. A failed device startup is a test failure. */
function vulkanCopiesToHost(): bool
{
    static $answer = null;

    if ($answer === null) {
        $log = new Surface\Painting\Testing\SceneLog();
        $bridge = makeVulkanApp($log)['painting-bridge:vulkan'];
        if (!$bridge->bringOnline()) {
            throw new RuntimeException('Vulkan could not start. '.implode(' ', $log->warnings()));
        }
        try {
            $answer = $bridge->api()->copiesToHost();
        } finally {
            $bridge->takeOffline();
        }
    }

    return $answer;
}

/** Copy the mapped frame into POSI-owned storage before reading it, excluding row padding. */
function bytesAt(int $address, int $pitch, int $width, int $height): string
{
    $rowBytes = $width * 4;
    $copy = posi_mem_alloc($rowBytes * $height);

    try {
        for ($row = 0; $row < $height; $row++) {
            memcpy($copy + $row * $rowBytes, $address + $row * $pitch, $rowBytes);
        }

        return posi_mem_read($copy, $rowBytes * $height);
    } finally {
        posi_mem_free($copy);
    }
}
