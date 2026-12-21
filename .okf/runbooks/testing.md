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
| All devices | Render into memory lent by the painter and verify its pixels. |
| Host image copies | Run shared scenes, text and an instanced custom shader with textures and a capture in caller-owned memory. |
| Host image copies plus ZTS and parallel | Repeat scenes and text on a painting thread, including compilation there. |
| No host image copies | Verify refusal of caller-owned memory and the logged explanation. |

# One macOS window

With Angel's approval, run `php -d memory_limit=128M vendor/bin/pest tests/Feature/VulkanOnWindowTest.php` alone in the workbench with MoltenVK, ext-appkit and ext-metal. The native window supplies a Cocoa layer at its measured scale. The test submits two different frames and checks the original sublayer order after release. Discard the workbench after testing.

# CI

Three Ubuntu 24.04 NTS jobs cover PHP 8.4, 8.5 and 8.6. Each extracts the published modules from signed APT packages, checks all four versions before Composer, and requires host image copies on llvmpipe before running Pest. The default suite opens no window.

A push to main reuses the latest default-branch push for the same workflow and exact commit only when it completed successfully. Any uncertainty triggers fresh testing. Pull requests and manual dispatches run all jobs. Superseded runs cancel per event and ref. Tags skip this workflow.
