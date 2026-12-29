<?php

namespace Jovian\Graphics\Vulkan\Painting;

use Surface\Painting\PaintingLibraryConnectionBridge;
use Surface\Contracts\Painting\Painter as PainterContract;
use Jovian\Graphics\Vulkan\Providers\VulkanServiceProvider;

class VulkanPaintingBridge extends PaintingLibraryConnectionBridge
{
    public function bringOnline(): bool
    {
        /** @var VulkanPaintingAPI $api */
        $api = $this->api;

        if (!$api->available()) {
            $this->logFailure('Vulkan painting library is not available: ext-vulkan must be loaded.');

            return false;
        }

        if ($this->occupied()) {
            return true;
        }

        $named = $this->app['config']['painting.libraries.vulkan.device'] ?? null;
        $refusal = $api->open(is_string($named) ? $named : null, $this->asksForDepth());

        if (!is_null($refusal)) {
            $this->logFailure("Vulkan painting library is not available: {$refusal}.");

            return false;
        }

        return $this->occupy(true);
    }

    public function takeOffline(): bool
    {
        if (!$this->occupied()) {
            return true;
        }

        if ($this->paintersPrepared()) {
            $this->logFailure('Vulkan painting library refused to go offline: a painter still holds a target.');

            return false;
        }

        /** @var VulkanPaintingAPI $api */
        $api = $this->api;
        $api->close();
        $this->occupy(false);

        return true;
    }

    /**
     * A Vulkan device is used from any thread, and a painter records into a command pool of its own,
     * so its painters may run on a thread of their own.
     */
    public function leavesMainThread(): bool
    {
        return true;
    }

    /**
     * A window's address means nothing in another process.
     */
    public function leavesProcess(): bool
    {
        return false;
    }

    public static function paintingSideProviders(): array
    {
        return [VulkanServiceProvider::class];
    }

    protected function wireAPILibrary(): void
    {
        $this->api = new VulkanPaintingAPI();
    }

    protected function factoryPainter(string $name): ?PainterContract
    {
        /** @var VulkanPaintingAPI $api */
        $api = $this->api;
        $language = (string) ($this->app['config']['painting.libraries.vulkan.language'] ?? 'spirv');

        return new VulkanPainter($name, $this, $api, $language);
    }
}
