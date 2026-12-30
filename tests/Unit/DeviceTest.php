<?php

use Jovian\Graphics\Vulkan\Painting\VulkanPaintingAPI;

it('requires a suitable graphics queue and ranks devices by the requested kind', function () {
    $device = fn ($name, $type, $version, $queue = 0) => [$name, $queue, (object) [
        'deviceName' => $name, 'deviceType' => $type, 'apiVersion' => $version,
    ]];
    $cpu = $device('software', VK_PHYSICAL_DEVICE_TYPE_CPU, VK_API_VERSION_1_1);
    $gpu = $device('card', VK_PHYSICAL_DEVICE_TYPE_DISCRETE_GPU, VK_API_VERSION_1_3);
    $old = $device('old', VK_PHYSICAL_DEVICE_TYPE_DISCRETE_GPU, 4194304);
    $compute = $device('compute', VK_PHYSICAL_DEVICE_TYPE_CPU, VK_API_VERSION_1_3, null);
    $choose = fn ($list, $prefer = null, $name = null) =>
        VulkanPaintingAPI::selectDevice($list, $name, $prefer, VK_API_VERSION_1_1);
    expect($choose([]))->toContain('none')
        ->and($choose([$old, $compute]))->toContain('old API 4194304')
        ->and($choose([$cpu]))->toBe($cpu)
        ->and($choose([$cpu, $gpu], 'gpu'))->toBe($gpu)
        ->and($choose([$gpu, $cpu], 'cpu'))->toBe($cpu)
        ->and($choose([$gpu, $cpu], 'cpu', 'card'))->toBe($gpu);
});
