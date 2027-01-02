<?php

namespace Jovian\Graphics\Vulkan\Painting;

use Closure;
use VkFence;
use VkBuffer;
use VkCommandPool;
use VkDeviceMemory;
use VkCommandBuffer;
use VkCommandBufferAllocateInfo;

/**
 * One painter's commands: the buffer a frame is recorded into, a second for what must be there before
 * any of it, such as an upload, and the data buffers a frame's vertices and values are written into
 * before the pass that reads them. A frame goes to the device once, with both.
 */
final class VulkanFrame
{
    private ?VkCommandPool $pool = null;
    private ?VkCommandBuffer $commands = null;
    private ?VkCommandBuffer $setup = null;
    private bool $recording = false;

    /** Whether the second buffer holds what the device was not handed yet. */
    private bool $preparing = false;

    /** Raised once the device has run what start() handed it; null when nothing is out. */
    private ?VkFence $running = null;

    private int $started = 0;

    /** @var array<int, int> Vulkan's answer for each start nobody has asked about yet, by its number */
    private array $outcomes = [];

    /** @var list<array{0: VkBuffer, 1: VkDeviceMemory, 2: int}> with their sizes, each at least twice the one before */
    private array $data = [];
    private int $data_index = 0;
    private int $data_at = 0;

    public function __construct(
        private readonly VulkanPaintingAPI $api,
        private readonly Closure $ran,
    ) {}

    /**
     * The command pool and its two buffers, made when first needed; false when the device made none.
     */
    public function ready(): bool
    {
        if (is_null($this->api->device())) {
            return false;
        }

        if (!is_null($this->pool)) {
            return true;
        }

        $made = $this->api->commandBuffer();

        if (is_null($made)) {
            return false;
        }

        $allocate = new VkCommandBufferAllocateInfo();
        $allocate->commandPool = $made[0];
        $allocate->level = VK_COMMAND_BUFFER_LEVEL_PRIMARY;
        $allocate->commandBufferCount = 1;

        if (vkAllocateCommandBuffers($this->api->device(), $allocate, $buffers) !== VK_SUCCESS) {
            vkDestroyCommandPool($this->api->device(), $made[0], 0);

            return false;
        }

        [$this->pool, $this->commands] = $made;
        $this->setup = $buffers[0];

        return true;
    }

    /**
     * The frame's command buffer, begun when the frame first records.
     */
    public function commands(): ?VkCommandBuffer
    {
        if (!$this->ready()) {
            return null;
        }

        if (!$this->recording) {
            // The one buffer is recorded again only once the device is through with it.
            $this->look(true);

            if (!$this->api->begin($this->commands)) {
                return null;
            }

            $this->recording = true;
            $this->data_index = 0;
            $this->data_at = 0;
        }

        return $this->commands;
    }

    /**
     * Submits what goes before the frame and the frame's commands and waits for the device to run them,
     * then lets go every data buffer but the largest; Vulkan's answer, VK_SUCCESS when nothing was
     * recorded.
     */
    public function finish(array $wait = [], array $signal = []): int
    {
        if (!$this->recording()) {
            $this->look(true);

            return VK_SUCCESS;
        }

        $results = $this->api->run($this->takeRecorded(), $wait, $signal);
        $this->trim();

        return $results;
    }

    /**
     * Whether commands are recorded that the device was not handed yet.
     */
    public function recording(): bool
    {
        return $this->recording || $this->preparing;
    }

    /**
     * The buffers that hold something, in the order the device is to run them, which are then no longer
     * recorded into.
     *
     * @return list<VkCommandBuffer>
     */
    private function takeRecorded(): array
    {
        $results = [...($this->preparing ? [$this->setup] : []), ...($this->recording ? [$this->commands] : [])];
        $this->preparing = false;
        $this->recording = false;

        return $results;
    }

    /**
     * Hands the device what is recorded and waits for none of it: a number to ask outcome() by, or
     * null when nothing is recorded or Vulkan did not take it.
     */
    public function start(): ?int
    {
        if (!$this->recording()) {
            return null;
        }

        $this->running = $this->api->start($this->takeRecorded());

        return is_null($this->running) ? null : ++$this->started;
    }

    /**
     * Vulkan's answer for a start(), asked for once; null while the device is still running it, which
     * it never is with $waits.
     */
    public function outcome(int $start, bool $waits): ?int
    {
        if ($start === $this->started) {
            $this->look($waits);
        }

        $results = $this->outcomes[$start] ?? null;
        unset($this->outcomes[$start]);

        return $results;
    }

    /**
     * Whether the device has run what start() handed it: what it used is given back then, once.
     */
    private function look(bool $waits): void
    {
        if (is_null($this->running)) {
            return;
        }

        $answer = $waits
            ? vkWaitForFences($this->api->device(), 1, [$this->running], true, PHP_INT_MAX)
            : vkGetFenceStatus($this->api->device(), $this->running);

        if ($answer !== VK_NOT_READY) {
            vkDestroyFence($this->api->device(), $this->running, 0);
            $this->running = null;
            $this->outcomes[$this->started] = $answer;
            $this->trim();
            ($this->ran)();
        }
    }

    /**
     * Lets go every data buffer but the largest, once the device has read them.
     */
    private function trim(): void
    {
        while (count($this->data) > 1) {
            [$buffer, $memory] = array_shift($this->data);
            vkDestroyBuffer($this->api->device(), $buffer, 0);
            vkFreeMemory($this->api->device(), $memory, 0);
        }
    }

    /**
     * Records what must be there before anything the frame does: an upload, or a new target's first
     * clear. For a frame it waits in the second buffer and goes to the device ahead of the frame's
     * commands, in the same submission. With $alone it is submitted now and waited for. Vulkan's answer,
     * which for a frame is only that it is recorded.
     *
     * @param callable(VkCommandBuffer): void $record
     */
    public function beforehand(callable $record, bool $alone): int
    {
        if (!$this->ready()) {
            return VK_ERROR_INITIALIZATION_FAILED;
        }

        if (!$this->preparing) {
            // The device may still be running what it was handed without waiting, this buffer among it.
            $this->look(true);

            if (!$this->api->begin($this->setup)) {
                return VK_ERROR_INITIALIZATION_FAILED;
            }

            $this->preparing = true;
        }

        $record($this->setup);

        if (!$alone) {
            return VK_SUCCESS;
        }

        $this->preparing = false;

        return $this->api->run([$this->setup]);
    }

    /**
     * Writes bytes into the frame's data buffer at the next offset that is a multiple of $alignment,
     * in a larger buffer when the one in use is full; the buffer and the offset, or null when the
     * device made no buffer. The bytes' length is a multiple of 4.
     *
     * @return array{0: VkBuffer, 1: int}|null
     */
    public function place(string $bytes, int $alignment): ?array
    {
        $commands = $this->commands();

        if (is_null($commands)) {
            return null;
        }

        $length = strlen($bytes);
        $at = intdiv($this->data_at + $alignment - 1, $alignment) * $alignment;

        if (!isset($this->data[$this->data_index]) || (($at + $length) > $this->data[$this->data_index][2])) {
            $before = $this->data[$this->data_index][2] ?? 0;
            $size = max(1 << 20, 2 * $before, 2 * $length);
            $usage = VK_BUFFER_USAGE_UNIFORM_BUFFER_BIT | VK_BUFFER_USAGE_VERTEX_BUFFER_BIT | VK_BUFFER_USAGE_TRANSFER_DST_BIT;
            $made = $this->api->buffer($size, $usage, VK_MEMORY_PROPERTY_DEVICE_LOCAL_BIT) ?? $this->api->buffer($size, $usage, 0);

            if (is_null($made)) {
                return null;
            }

            $this->data[] = [$made[0], $made[1], $size];
            $this->data_index = count($this->data) - 1;
            $at = 0;
        }

        $buffer = $this->data[$this->data_index][0];
        $this->api->update($commands, $buffer, $at, $bytes, $length);
        $this->data_at = $at + $length;

        return [$buffer, $at];
    }

    /**
     * The data buffer in use, for a draw that brings no values and still binds one; made when there
     * is none yet.
     */
    public function anyData(): ?VkBuffer
    {
        return $this->data[$this->data_index][0] ?? ($this->place(str_repeat("\0", 16), 4)[0] ?? null);
    }

    public function release(): void
    {
        $device = $this->api->device();

        if (!is_null($device)) {
            $this->look(true);

            foreach ($this->data as [$buffer, $memory]) {
                vkDestroyBuffer($device, $buffer, 0);
                vkFreeMemory($device, $memory, 0);
            }

            if (!is_null($this->pool)) {
                vkDestroyCommandPool($device, $this->pool, 0);
            }
        }

        $this->data = [];
        $this->pool = null;
        $this->commands = null;
        $this->setup = null;
        $this->recording = false;
        $this->preparing = false;
        $this->outcomes = [];
    }
}
