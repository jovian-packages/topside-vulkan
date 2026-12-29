---
type: Runbook
title: Testing
description: Verify Vulkan rendering, mapped and caller-owned memory, painting threads and native window presentation.
resource: tests/
tags: [vulkan, pest]
status: draft
generated: { by: codex, at: 2026-12-21T21:20:04+00:00 }
sources:
  - id: test
    resource: tests/Unit/VulkanPainterTest.php
    title: VulkanPainterTest
  - id: fixtures
    resource: tests/Fixtures/
    title: scene-check.php, routed-scenes.php, shaders/
  - id: ci
    resource: .github/workflows/tests.yml
    title: tests.yml
---
# Offscreen suite

Load vulkan, glslang, blend2d and posi 0.12.x in the CLI configuration inherited by child processes. Use DejaVu Sans on Linux and the system Helvetica collection on macOS. From the package root make a fresh copy for testing.

```bash
workbench="$(mktemp -d)"
cp -R composer.json phpunit.xml config src tests "$workbench/"
cd "$workbench"
composer update --prefer-stable --no-interaction --no-progress
php -d memory_limit=128M vendor/bin/pest --ci
```

The fixtures compile Topside's GLSL 450 reference shaders to SPIR-V with glslang. Blend2D shapes a line and renders the independent reference frame. The masked Vulkan output must agree within one level per channel. POSI copies rows from mapped memory using the reported pitch.

# Device coverage

Set `VULKAN_DEVICE` to a substring of the physical device name. On the fnk Pi run the suite once with `VULKAN_DEVICE=llvmpipe` and once with `VULKAN_DEVICE=V3D`. A failed device startup fails the suite.

| Device capabilities | Tests exercised |
|---|---|
| All devices | Render into memory lent by the painter and verify its pixels. Depth tested and written, culling by facing, indexed draws, a mesh and index data from memory and written over, a texture read hard-edged and smooth, and targets of a caller's own shape, all in lent memory. |
| All devices plus ZTS and parallel | Shaders taken by promise, a package's drawer drawing a mesh, and a drawer's own target shown at twice its size, on a painting thread, in lent memory. |
| Host image copies | Run shared scenes, with and without depth asked for, text and an instanced custom shader with textures and a capture in caller-owned memory. |
| Host image copies plus ZTS and parallel | Repeat scenes and text on a painting thread, including compilation there. |
| No host image copies | Verify refusal of caller-owned memory and the logged explanation. |

# One macOS window

With Angel's approval, run `php -d memory_limit=128M vendor/bin/pest tests/Feature/VulkanOnWindowTest.php` alone in the workbench with MoltenVK, ext-appkit and ext-metal. The native window supplies a Cocoa layer at its measured scale. The test submits two different frames and checks the original sublayer order after release. Discard the workbench after testing.

# CI

[tests.yml](../../.github/workflows/tests.yml) runs three jobs: Sequoia, Noble Arm64 and Noble x86. Each runs PHP 8.4, 8.5 and 8.6, NTS and ZTS, through `.github/scripts/cells.sh` on macOS and `.github/scripts/linux-cells.sh` in an `ubuntu:noble` container. Sequoia runs on the runner the variable `RUNNER_MACOS_15` names. Pull requests, and every run while the variable is unset, use GitHub's own. The extensions come from php-io-extensions/tap on macOS and from the php-io-extensions apt repository on Noble. Vulkan is Lavapipe on both: Mesa's from Homebrew on macOS, selected through `VK_DRIVER_FILES` as in ext-vulkan's own CI, and llvmpipe on Noble. MoltenVK is not used in CI: PHP crashed in the suite on it in the runner's virtual machine. A device without host image copies fails the job, as the shared scenes would skip. ZTS PHPs load parallel, so the painting-thread test runs there. The default suite opens no window. Every PHP runs even after one fails.

A push to main reuses the latest default-branch push result only when that run succeeded at the exact commit. Pull requests and manual dispatches always run fresh tests. Superseded runs are cancelled by event and ref. Tags do not trigger this workflow.
