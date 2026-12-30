<?php

return [
    // The name the application's shader compilers know SPIR-V by.
    'language' => env('VULKAN_SHADING_LANGUAGE', 'spirv'),

    // A part of the name of the physical device to paint with. Null takes the first that is not a
    // CPU device, and a CPU device when there is no other.
    'minimum' => 4198400, // Vulkan 1.1
    'prefer' => env('VULKAN_PREFER'),
    'device' => env('VULKAN_DEVICE'),
];
