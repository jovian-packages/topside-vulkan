<?php

namespace Jovian\Graphics\Vulkan\Providers;

use ReflectionException;
use Voyager\Contracts\Core\FrameworkCore;
use Voyager\NutsAndBolts\ServiceProvider;
use Jovian\Graphics\Vulkan\Painting\VulkanPaintingBridge;

class VulkanServiceProvider extends ServiceProvider
{
    /**
     * @throws ReflectionException
     */
    public function register(): void
    {
        $this->mergeConfigs();

        $this->app->registerSingleton(
            'painting-bridge:vulkan',
            fn(FrameworkCore $app) => new VulkanPaintingBridge($app),
        );
    }

    public function boot(): void
    {
        $this->publishConfigs();
    }

    protected function configs(): array
    {
        $dir = dirname(__DIR__, 2).'/config';

        return ['painting.libraries.vulkan' => "{$dir}/vulkan.php"];
    }

    protected function mergeConfigs(): void
    {
        foreach ($this->configs() as $key => $path) {
            $this->mergeConfigFrom($path, $key);
        }
    }

    protected function publishConfigs(): void
    {
        $published = [];
        foreach ($this->configs() as $key => $path) {
            $published[$path] = $this->app->configPath("{$key}.php");
        }

        $this->publishes($published, 'surface-config');
    }
}
