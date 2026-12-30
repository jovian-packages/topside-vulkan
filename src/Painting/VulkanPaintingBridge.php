<?php

namespace Jovian\Graphics\Vulkan\Painting;

use Surface\Contracts\Painting\OffersCompute;
use Surface\Painting\PaintingLibraryConnectionBridge;
use Surface\Contracts\Painting\Painter as PainterContract;
use Jovian\Graphics\Vulkan\Providers\VulkanServiceProvider;

class VulkanPaintingBridge extends PaintingLibraryConnectionBridge implements \Surface\Contracts\Painting\StatesItsNeeds, OffersCompute
{
    public function needs(): array
    {
        return ['ext-vulkan', 'Vulkan loader', 'graphics queue and driver API >= '.$this->minimum()];
    }

    private function minimum(): int
    {
        return (int) ($this->app['config']['painting.libraries.vulkan.minimum'] ?? 4198400);
    }

    private function start(VulkanPaintingAPI $api): ?string
    {
        $named = $this->app['config']['painting.libraries.vulkan.device'] ?? null;
        $prefer = $this->app['config']['painting.libraries.vulkan.prefer'] ?? null;
        return $api->open(is_string($named) ? $named : null, $this->asksForDepth(), $prefer, $this->minimum());
    }

    private function hasLoader(): bool
    {
        try {
            return vkGetInstanceProcAddr(null, 'vkCreateInstance') !== 0;
        } catch (\Error) {
            return false;
        }
    }

    public function unmet(): ?string
    {
        if (!$this->api->available()) {
            return 'Install ext-vulkan. The extension is missing.';
        }
        if (!$this->hasLoader()) {
            return 'Install a Vulkan loader. No compatible library was found.';
        }
        if ($this->occupied()) {
            return null;
        }
        $probe = new VulkanPaintingAPI();
        try {
            return $this->start($probe);
        } finally {
            $probe->close();
        }
    }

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

        $refusal = !$this->hasLoader()
            ? 'Vulkan loader missing or incomplete' : $this->start($api);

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
