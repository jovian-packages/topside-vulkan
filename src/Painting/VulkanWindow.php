<?php

namespace Jovian\Graphics\Vulkan\Painting;

use NSView;
use CALayer;
use NSWindow;
use VkImage;
use Throwable;
use VkSemaphore;
use VkExtent2D;
use CAMetalLayer;
use VkSurfaceKHR;
use CATransaction;
use VkSwapchainKHR;
use VkPresentInfoKHR;
use CAAutoresizingMask;
use VkSemaphoreCreateInfo;
use VkSwapchainCreateInfoKHR;
use VkXlibSurfaceCreateInfoKHR;
use VkMetalSurfaceCreateInfoEXT;
use VkWaylandSurfaceCreateInfoKHR;
use Surface\Contracts\Drawing\NativeHandle;
use Surface\Contracts\Drawing\NativeHandleKind;

/**
 * A Vulkan surface on a native handle and the swapchain a painter's frames are shown through. On
 * macOS a Vulkan surface is made on a Metal layer: the handle's own layer when it is one, or one this
 * adds beneath it and takes out again.
 */
final class VulkanWindow
{
    private ?VkSurfaceKHR $surface = null;
    private ?VkSwapchainKHR $swapchain = null;

    /** @var list<VkImage> */
    private array $images = [];

    /** @var list<VkSemaphore> one for each image, raised when its frame is ready to present */
    private array $rendered = [];

    private ?VkSemaphore $acquired = null;
    private int $width = 0;
    private int $height = 0;

    /** The present mode the swapchain is made with. FIFO is the one every surface has. */
    private int $mode = VK_PRESENT_MODE_FIFO_KHR;

    /** The Metal layer this added beneath the host's, taken out at release. */
    private ?CALayer $joined = null;

    private function __construct(
        private readonly VulkanPaintingAPI $api,
        public readonly string $place,
    ) {}

    public static function placeOf(NativeHandle $handle): string
    {
        return "{$handle->kind->name}:{$handle->address}:{$handle->display}";
    }

    /**
     * A surface the device presents to on the handle; null, with $refusal saying why.
     */
    public static function onHandle(VulkanPaintingAPI $api, NativeHandle $handle, ?string &$refusal): ?self
    {
        $made = new self($api, self::placeOf($handle));
        $refusal = $made->makeSurface($handle);

        if (is_null($refusal)) {
            vkGetPhysicalDeviceSurfaceSupportKHR($api->physical(), $api->family(), $made->surface, $presents);
            $refusal = $presents ? null : "Vulkan device [{$api->deviceName()}] does not present to it";
        }

        if (is_null($refusal) && (vkCreateSemaphore($api->device(), new VkSemaphoreCreateInfo(), 0, $semaphore) === VK_SUCCESS)) {
            $made->acquired = $semaphore;
        } else {
            $refusal ??= 'Vulkan made no semaphore';
        }

        if (!is_null($refusal)) {
            $made->release();
        }

        return is_null($refusal) ? $made : null;
    }

    public function width(): int
    {
        return $this->width;
    }

    public function height(): int
    {
        return $this->height;
    }

    /**
     * The present mode the swapchain is made with.
     */
    public function presentMode(): int
    {
        return $this->mode;
    }

    /**
     * The present modes the surface lists.
     *
     * @return list<int>
     */
    public function presentModes(): array
    {
        $physical = $this->api->physical();
        vkGetPhysicalDeviceSurfacePresentModesKHR($physical, $this->surface, $count, null);
        vkGetPhysicalDeviceSurfacePresentModesKHR($physical, $this->surface, $count, $modes);

        return array_values($modes ?? []);
    }

    /**
     * Makes the swapchain again with another present mode, at the size it has; null when it did, or
     * why not. A mode the surface does not list, and a swapchain Vulkan would not make with it, leave
     * the window presenting as it did.
     */
    public function presentAs(int $mode): ?string
    {
        if ($mode === $this->mode) {
            return null;
        }

        if (!in_array($mode, $this->presentModes(), true)) {
            return "the window's Vulkan surface does not list present mode {$mode}";
        }

        $was = $this->mode;
        $this->mode = $mode;
        $refusal = $this->rebuild($this->width, $this->height);

        if (!is_null($refusal)) {
            $this->mode = $was;
            $this->rebuild($this->width, $this->height);
        }

        return $refusal;
    }

    /**
     * Makes the swapchain at the surface's size, after the device is idle; null when it did, or why
     * not. $width and $height are used where the surface has no size of its own.
     */
    public function rebuild(int $width, int $height): ?string
    {
        $device = $this->api->device();
        $physical = $this->api->physical();
        vkDeviceWaitIdle($device);
        $answered = vkGetPhysicalDeviceSurfaceCapabilitiesKHR($physical, $this->surface, $capabilities);

        // A window that was destroyed under the painter has a surface Vulkan answers nothing for.
        if (($answered !== VK_SUCCESS) || is_null($capabilities)) {
            return "Vulkan gave no capabilities for the window's surface, VkResult {$answered}: the window may be gone";
        }

        vkGetPhysicalDeviceSurfaceFormatsKHR($physical, $this->surface, $count, null);
        vkGetPhysicalDeviceSurfaceFormatsKHR($physical, $this->surface, $count, $formats);
        $format = null;

        foreach ($formats ?? [] as $offered) {
            $format ??= $offered;

            if ($offered->format === VK_FORMAT_B8G8R8A8_UNORM) {
                $format = $offered;
                break;
            }
        }

        $fixed = $capabilities->currentExtent->width !== 0xFFFFFFFF;
        $extent = new VkExtent2D();
        $extent->width = $fixed
            ? $capabilities->currentExtent->width
            : max($capabilities->minImageExtent->width, min($capabilities->maxImageExtent->width, $width));
        $extent->height = $fixed
            ? $capabilities->currentExtent->height
            : max($capabilities->minImageExtent->height, min($capabilities->maxImageExtent->height, $height));
        $refusal = match (true) {
            is_null($format) => "the window's Vulkan surface lists no format",
            ($capabilities->supportedUsageFlags & VK_IMAGE_USAGE_TRANSFER_DST_BIT) === 0 => "the window's Vulkan surface takes no blit",
            ($extent->width === 0) || ($extent->height === 0) => "the window's Vulkan surface has no size",
            default => null,
        };

        if (!is_null($refusal)) {
            return $refusal;
        }

        $alpha = $capabilities->supportedCompositeAlpha;
        $info = new VkSwapchainCreateInfoKHR();
        $info->surface = $this->surface;
        $info->minImageCount = ($capabilities->maxImageCount > 0)
            ? min($capabilities->minImageCount + 1, $capabilities->maxImageCount)
            : $capabilities->minImageCount + 1;
        $info->imageFormat = $format->format;
        $info->imageColorSpace = $format->colorSpace;
        $info->imageExtent = $extent;
        $info->imageArrayLayers = 1;
        $info->imageUsage = VK_IMAGE_USAGE_TRANSFER_DST_BIT;
        $info->preTransform = $capabilities->currentTransform;
        $info->compositeAlpha = match (true) {
            ($alpha & VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR) !== 0 => VK_COMPOSITE_ALPHA_OPAQUE_BIT_KHR,
            ($alpha & VK_COMPOSITE_ALPHA_PRE_MULTIPLIED_BIT_KHR) !== 0 => VK_COMPOSITE_ALPHA_PRE_MULTIPLIED_BIT_KHR,
            ($alpha & VK_COMPOSITE_ALPHA_POST_MULTIPLIED_BIT_KHR) !== 0 => VK_COMPOSITE_ALPHA_POST_MULTIPLIED_BIT_KHR,
            default => VK_COMPOSITE_ALPHA_INHERIT_BIT_KHR,
        };
        // FIFO, the one present mode every surface has, until the painter is asked for another.
        $info->presentMode = $this->mode;
        $info->clipped = true;
        $info->oldSwapchain = $this->swapchain;
        $made = vkCreateSwapchainKHR($device, $info, 0, $swapchain);
        $this->releaseSwapchain();

        if ($made !== VK_SUCCESS) {
            return "Vulkan made no swapchain, VkResult {$made}";
        }

        $this->swapchain = $swapchain;
        vkGetSwapchainImagesKHR($device, $swapchain, $count, null);
        vkGetSwapchainImagesKHR($device, $swapchain, $count, $images);
        $this->images = $images ?? [];
        $this->width = $extent->width;
        $this->height = $extent->height;

        foreach ($this->images as $image) {
            vkCreateSemaphore($device, new VkSemaphoreCreateInfo(), 0, $semaphore);
            $this->rendered[] = $semaphore;
        }

        return null;
    }

    /**
     * The next image to draw the frame into, with the semaphore raised when it may be written and the
     * one to raise when it is ready; null when Vulkan hands none, with $result its answer.
     *
     * @return array{0: int, 1: VkImage, 2: VkSemaphore, 3: VkSemaphore}|null
     */
    public function acquire(?int &$result): ?array
    {
        if (is_null($this->swapchain)) {
            $result = VK_ERROR_OUT_OF_DATE_KHR;

            return null;
        }

        $result = vkAcquireNextImageKHR($this->api->device(), $this->swapchain, PHP_INT_MAX, $this->acquired, null, $index);

        return in_array($result, [VK_SUCCESS, VK_SUBOPTIMAL_KHR], true)
            ? [$index, $this->images[$index], $this->acquired, $this->rendered[$index]]
            : null;
    }

    /**
     * Presents an image once its frame is ready; Vulkan's answer.
     */
    public function present(int $index): int
    {
        $present = new VkPresentInfoKHR();
        $present->waitSemaphoreCount = 1;
        $present->pWaitSemaphores = [$this->rendered[$index]];
        $present->swapchainCount = 1;
        $present->pSwapchains = [$this->swapchain];
        $present->pImageIndices = [$index];

        return vkQueuePresentKHR($this->api->queue(), $present);
    }

    public function release(): void
    {
        $device = $this->api->device();

        if (!is_null($device)) {
            vkDeviceWaitIdle($device);
            $this->releaseSwapchain();

            if (!is_null($this->acquired)) {
                vkDestroySemaphore($device, $this->acquired, 0);
            }
        }

        if (!is_null($this->surface) && !is_null($this->api->instance())) {
            vkDestroySurfaceKHR($this->api->instance(), $this->surface, 0);
        }

        if (!is_null($this->joined)) {
            CATransaction::begin();
            $this->joined->removeFromSuperlayer();
            CATransaction::commit();
        }

        $this->acquired = null;
        $this->surface = null;
        $this->joined = null;
    }

    private function releaseSwapchain(): void
    {
        $device = $this->api->device();

        foreach ($this->rendered as $semaphore) {
            vkDestroySemaphore($device, $semaphore, 0);
        }

        if (!is_null($this->swapchain)) {
            vkDestroySwapchainKHR($device, $this->swapchain, 0);
        }

        $this->rendered = [];
        $this->images = [];
        $this->swapchain = null;
    }

    private function makeSurface(NativeHandle $handle): ?string
    {
        $instance = $this->api->instance();
        $made = VK_ERROR_INITIALIZATION_FAILED;
        $surface = null;

        try {
            if ($handle->kind === NativeHandleKind::X11_WINDOW) {
                if (!function_exists('vkCreateXlibSurfaceKHR')) {
                    return 'this ext-vulkan makes no X11 surface';
                }

                $info = new VkXlibSurfaceCreateInfoKHR();
                $info->dpy = $handle->display;
                $info->window = $handle->address;
                $made = vkCreateXlibSurfaceKHR($instance, $info, 0, $surface);
            } elseif ($handle->kind === NativeHandleKind::WAYLAND_SURFACE) {
                if (!function_exists('vkCreateWaylandSurfaceKHR')) {
                    return 'this ext-vulkan makes no Wayland surface';
                }

                $info = new VkWaylandSurfaceCreateInfoKHR();
                $info->display = $handle->display;
                $info->surface = $handle->address;
                $made = vkCreateWaylandSurfaceKHR($instance, $info, 0, $surface);
            } else {
                $layer = null;
                $refusal = $this->metalLayer($handle, $layer);

                if (!is_null($refusal)) {
                    return $refusal;
                }

                $info = new VkMetalSurfaceCreateInfoEXT();
                $info->pLayer = $layer;
                $made = vkCreateMetalSurfaceEXT($instance, $info, 0, $surface);
            }
        } catch (Throwable $refused) {
            return $refused->getMessage();
        }

        $this->surface = ($made === VK_SUCCESS) ? $surface : null;

        return is_null($this->surface) ? "Vulkan made no surface on the {$handle->kind->name} handle, VkResult {$made}" : null;
    }

    /**
     * The address of the Metal layer a Cocoa handle is drawn through: the layer it leads to when that
     * is a Metal layer, or one added beneath it at its bounds and resized with it. A painting thread
     * has no run loop to commit a layer change, so each is inside a transaction of its own.
     */
    private function metalLayer(NativeHandle $handle, ?int &$layer): ?string
    {
        if (!function_exists('vkCreateMetalSurfaceEXT') || !extension_loaded('metal') || !extension_loaded('appkit')) {
            return 'a Vulkan surface on macOS is made on a Metal layer, which needs ext-metal and ext-appkit';
        }

        $host = match ($handle->kind) {
            NativeHandleKind::COCOA_LAYER => CALayer::fromPointer($handle->address),
            NativeHandleKind::COCOA_VIEW => NSView::fromPointer($handle->address)?->layer(),
            NativeHandleKind::COCOA_WINDOW => NSWindow::fromPointer($handle->address)?->contentView()?->layer(),
            default => null,
        };

        if (is_null($host)) {
            return "the {$handle->kind->name} handle's view has no layer";
        }

        if ($host->isKindOfClass('CAMetalLayer')) {
            $layer = $host->pointer();

            return null;
        }

        $own = CALayer::fromPointer(CAMetalLayer::layer()->pointer());
        CATransaction::begin();
        $own->setFrame($host->bounds());
        // The host's scale, so the surface Vulkan sees is in the pixels the host is drawn in.
        $own->setContentsScale($host->contentsScale());
        $own->setAutoresizingMask(CAAutoresizingMask::WIDTH_SIZABLE->value | CAAutoresizingMask::HEIGHT_SIZABLE->value);
        $host->addSublayer($own);
        CATransaction::commit();
        $this->joined = $own;
        $layer = $own->pointer();

        return null;
    }
}
