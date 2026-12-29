# Security Policy

## Supported versions

Venusian is pre-1.0. No 0.x release receives security fixes or advisories. Fixes land in the
next release line. Security support starts with 1.0.

| Version | Security fixes |
|---------|----------------|
| < 1.0   | No             |

## Reporting a vulnerability

Please don't open a public issue for a security problem.

Use **Report a vulnerability** on this repository's
**Security** tab to report it privately. If that isn't available, email **info@projectsaturnstudios.com**.

Include what you found, the affected version, and steps to reproduce. Reports are read and
weighed for the release line in development. Before 1.0 there is no response-time commitment.

## Security model

- **SPIR-V.** Treat shader sets and compiler configuration as trusted application inputs. The painter checks that the byte length is a multiple of four. This check alone cannot establish that a module is valid or safe to run.
- **Images and frames.** Validate dimensions, pitch and backing allocation before handing over pixel addresses. Keep borrowed memory alive until the target is released. A mapped buffer lent by the painter remains valid until re-preparation or release. Wait for rendering to finish before reading it.
- **Native handles.** Only use handles owned by the current process. Keep the window, view, layer or surface alive until the painter releases its swapchain. On macOS a painter-created Metal layer is removed at release.
- **Mesh memory.** A mesh or index set given as a span is read from the address and for the length the caller supplies, as the upload is recorded, and no byte past it. Keep that memory valid until the call returns, and take addresses only from this process.
- **Mesh data.** Topside checks strides and whole records. The application must match vertex layouts, uniform sizes and descriptor bindings to the shader.
- **Reports.** Include the OS, driver, Vulkan device, PHP and extension versions, painting route and target type. Use a minimal shader and synthetic pixels in place of confidential assets.
