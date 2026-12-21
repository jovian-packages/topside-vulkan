<?php

namespace Jovian\Graphics\Vulkan\Painting;

use VkRect2D;
use VkOffset3D;
use VkImageCopy;
use Surface\Contracts\Drawing\Commands\Rect;

/**
 * The small values a painter hands Vulkan: areas cut to a target, and the structs made from them.
 */
final class VulkanShapes
{
    /**
     * An area in whole pixels, cut to a target of this size, as x, y, width and height; null when
     * nothing of it is inside.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}|null
     */
    public static function region(Rect $area, int $width, int $height): ?array
    {
        $left = max(0, (int) floor($area->x));
        $top = max(0, (int) floor($area->y));
        $right = min($width, (int) ceil($area->x + $area->width));
        $bottom = min($height, (int) ceil($area->y + $area->height));

        return (($right > $left) && ($bottom > $top)) ? [$left, $top, $right - $left, $bottom - $top] : null;
    }

    /**
     * Whether any of the areas covers a whole target of this size.
     *
     * @param list<Rect> $areas
     */
    public static function covers(array $areas, int $width, int $height): bool
    {
        return array_any($areas, fn (Rect $rect) => ($rect->x <= 0) && ($rect->y <= 0)
            && (($rect->x + $rect->width) >= $width) && (($rect->y + $rect->height) >= $height));
    }

    /**
     * @param array{0: int, 1: int, 2: int, 3: int} $region
     */
    public static function rect(array $region): VkRect2D
    {
        $results = new VkRect2D();
        [$results->offset->x, $results->offset->y] = [$region[0], $region[1]];
        [$results->extent->width, $results->extent->height] = [$region[2], $region[3]];

        return $results;
    }

    /**
     * One colour image's region copied to the same place in another.
     *
     * @param array{0: int, 1: int, 2: int, 3: int} $region
     */
    public static function imageCopy(array $region): VkImageCopy
    {
        $results = new VkImageCopy();
        $results->srcSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $results->srcSubresource->layerCount = 1;
        $results->dstSubresource->aspectMask = VK_IMAGE_ASPECT_COLOR_BIT;
        $results->dstSubresource->layerCount = 1;
        [$results->srcOffset->x, $results->srcOffset->y] = [$region[0], $region[1]];
        [$results->dstOffset->x, $results->dstOffset->y] = [$region[0], $region[1]];
        [$results->extent->width, $results->extent->height, $results->extent->depth] = [$region[2], $region[3], 1];

        return $results;
    }

    public static function offset(int $x, int $y, int $z): VkOffset3D
    {
        $results = new VkOffset3D();
        [$results->x, $results->y, $results->z] = [$x, $y, $z];

        return $results;
    }

    /**
     * The bytes, with zeros added up to a multiple of 4, as vkCmdUpdateBuffer rules its size.
     */
    public static function padded(string $bytes): string
    {
        $over = strlen($bytes) % 4;

        return ($over === 0) ? $bytes : $bytes.str_repeat("\0", 4 - $over);
    }
}
