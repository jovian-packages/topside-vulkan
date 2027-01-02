# jovian/topside-vulkan

Render [Venusian Topside](https://github.com/VenusianPHP/topside) command buffers and custom meshes into memory or onto a window. The `vulkan` painter accepts SPIR-V shader sets and can lend the application a mapped buffer for each frame.

## Requirements

- Linux or macOS with PHP `~8.4.27 || ^8.5.12`, including PHP 8.6.
- [ext-vulkan](https://github.com/php-io-extensions/vulkan) `^0.12.0` and a Vulkan 1.3 device. Writing into caller-provided memory requires Vulkan 1.4 with host image copy support.
- On macOS, MoltenVK. Window targets also need [ext-metal](https://github.com/php-io-extensions/metal) and [ext-appkit](https://github.com/php-io-extensions/appkit).
- Application shader sets in SPIR-V or a compiler registered with Topside that can produce SPIR-V. The reference shaders in the tests are for verification only.

## Install

Match the native extension to the PHP series and thread mode that runs your application. These examples use PHP 8.4 NTS.

| Platform | Command |
|---|---|
| Debian or Ubuntu with the [APT repository](https://github.com/php-io-extensions/apt) configured | `sudo apt install php8.4-vulkan` |
| macOS with [Homebrew](https://github.com/php-io-extensions/homebrew-tap) | `brew install php-io-extensions/tap/php8.4-vulkan` |

Check the loaded module and install the Composer package once the release is available.

```bash
php --ri vulkan
composer require jovian/topside-vulkan:^0.12.0
```

Venusian discovers [VulkanServiceProvider](src/Providers/VulkanServiceProvider.php) through Composer. Set `DEFAULT_PAINTING_ENGINE=vulkan` and register your shader sets in `painting.shaders` as `whole` or `lazily`. The application selects any source compilers in `painting.compilers` and a text library in `painting.text`.

## Usage

With Topside's painting service running and your shader set registered, prepare an offscreen painter. This example uses the application's event loop and works on devices with or without host image copies.

```php
use Surface\Contracts\Drawing\SurfaceGeometry;
use Surface\Drawing\CommandBuffer;
use Surface\Painting\Painting;

$painter = Painting::painter('preview');
if (!$painter?->prepare(new SurfaceGeometry(320, 180))) {
    throw new RuntimeException('Could not prepare the Vulkan target.');
}

$frame = new CommandBuffer();
$frame->paint(0xFF112233);
$frame->fillRect(40.0, 40.0, 120.0, 80.0, 0xFFFFCC00);
$frame->finish();

$result = $loop->await($painter->submit($frame));
if ($result->ok) {
    $pixels = $painter->memory();
    // Read the frame using $pixels->pitch before the next submission.
}
```

For window output, use `prepareOn($surface)` with an attached `ShaderSurface`. The painter presents through the swapchain and returns no pixel memory.

A painter also draws with a shader of the caller's own, through `DrawsMeshes`: `mesh()`, `data()`, `indices()`, `update()`, `draw()`, `capture()`, `offscreen()`, `target()` and `into()`. It runs a caller's compute shaders too, through `Computes`: `buffer()`, `write()`, `compute()` and `reading()`. A target is of the caller's own shape: its size, as many colours as the device writes in a pass, in `BGRA_8`, `RGBA_16_FLOAT` or `R_8`, depth of its own that a later draw may read, and 1 or 4 samples. A draw may test and write depth, cull by facing and draw through indices; mesh and index data may come from memory by address, of 4 bytes or more. Depth needs `PAINTING_DEPTH=true`. On a painting thread these calls are made by a drawer the application names in `config.painting.drawers`, which a recording reaches with `drawWith()`.

## Config

`config/vulkan.php`, merged under `painting.libraries.vulkan`:

| Key | Default | Meaning |
|---|---|---|
| `language` | `spirv` (`VULKAN_SHADING_LANGUAGE`) | the name the application's shaders and compilers give SPIR-V |
| `device` | null (`VULKAN_DEVICE`) | a part of the name of the physical device to paint with. A null value takes the first that is not a CPU device, and a CPU device when there is no other |

## Behaviour

- **Memory.** Prepared with no memory, the painter lends a host-visible buffer it keeps mapped, and each frame is copied into it. Every device does this. Prepared into memory the caller gives, the frame is written to the address by a host image copy, which Vulkan 1.4 devices such as MoltenVK, NVIDIA's and llvmpipe offer. A device without it, such as V3D or RADV on some chips, refuses given memory and logs why.
- **Targets.** A frame is drawn four samples to a pixel into `B8G8R8A8_UNORM` and the device's stencil format, and resolved at each pass's end. Its bytes are ARGB8888's with no conversion.
- **Passes.** A pass's draws are kept until it ends, then its vertices and values are written into the frame's data buffer with `vkCmdUpdateBuffer` and the render pass after them. A frame's commands are submitted once, when it is shown or read.
- **Bindings.** A shader's block is at binding 0 of set 0 and each texture at the binding the draw brings it at, as a combined image sampler.
- **On a window.** A surface whose API name is null or `vulkan`, with an `X11_WINDOW`, `WAYLAND_SURFACE`, `COCOA_LAYER`, `COCOA_VIEW` or `COCOA_WINDOW` handle. On macOS the surface uses the host's Metal layer or one the painter adds beneath it. The present mode is FIFO. The package adds no frame pacing.
- **Text.** The painter makes each glyph's pixels on the graphics card. The library `config.painting.text` names sets the text and hands over the shapes of its glyphs, which are uploaded once, and its font shader; [jovian/topside-harfbuzz](https://github.com/jovian-packages/topside-harfbuzz) is one. A line that moves, turns or grows is drawn from what is there already. A library that supplies no shapes, such as `blend2d`, draws no text here, and the reason is logged.
- **Threads.** Painters may run on a painting thread. They never run in a worker process.
- **Blend modes.** NORMAL, SCREEN and ADD use native blend factors. Other modes draw as NORMAL and are logged once.
- **Refusals.** A draw whose role has no shader draws nothing and is logged once. A source that is not whole words, a device with no stencil format, and a surface the device cannot present to are refused and logged.

## Testing

Load the 0.12 releases of `ext-vulkan`, `ext-glslang` and `ext-posi`. From a disposable checkout run

```bash
composer install
php -d memory_limit=128M vendor/bin/pest --ci
```

The default suite is offscreen. The [testing runbook](.okf/runbooks/testing.md) explains the device-dependent checks, optional painting thread and separate macOS window test. See [SECURITY.md](SECURITY.md) for private reporting and [LICENSE](LICENSE) for the MIT license.
The bridge probes availability before opening a window. Set VULKAN_PREFER to cpu or gpu to rank suitable devices. VULKAN_DEVICE filters by name first.
