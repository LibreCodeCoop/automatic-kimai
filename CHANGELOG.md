# Changelog

## Unreleased

- New **Clientes e programas** screen: rules send recognized work to the Kimai
  project of each client, by name, site or GitHub repository. A session is cut
  where the client changes; sessions that mix clients go to review, and
  running sessions wait until their client is settled.
- Editors and terminals can count as work context, and the new optional source
  **AI desktop apps** (disabled by default) recognizes the Claude and ChatGPT
  desktop apps when the window shows an approved name.
- The overview now warns about recognized work missing from Kimai, activity
  that was not recognized, and why each session was withheld.
- New optional sources **Claude Code** and **Gemini CLI** (disabled by
  default): read the assistants' local session logs and keep only the times
  of typed prompts and of agent execution. Prompts act as review anchors for
  observed gaps; agent execution never counts as human work and sends
  overlapping windows to human review. Automated sessions are ignored.
- ActivityWatch now recognizes **Gemini in the browser**
  (`gemini.google.com`) as an AI chat category, like ChatGPT and Claude.

## 0.4.1 — Assisted desktop updates (November 2026)

- Check official stable GitHub releases at startup and periodically in the
  installed desktop app; notify users when an update is available.
- Download a platform-compatible update only after an explicit click, show
  verified download progress, and offer a separate “Restart and update” action.
- Publish SHA-512-verified Windows NSIS and Linux AppImage update manifests
  alongside the latest installer assets.
- macOS update manifests are published only when both builds have valid
  Developer ID signatures and pass Gatekeeper verification; unsigned users
  are directed to the official GitHub download instead.
- The current v0.4.0 app requires one manual upgrade to a version that
  includes these controls. Existing local settings must remain on the device.


## 0.4.0 — Public desktop release (November 2026)

- Public release with AppImage, NSIS .exe and macOS Intel/Apple Silicon DMG.
- Fixed the minimatch dependency advisory in the build toolchain while
  retaining the compatibility required by legacy glob consumers.
- Distribution notes explicitly disclose unsigned installer status, disabled
  automatic updates and the need for physical-device acceptance testing.


## 0.4.0-alpha.2 — Release signing configuration (November 2026)

- Fixed an empty-certificate release-only failure in the macOS builder:
  unsigned previews no longer interpret an empty certificate URL as a file.
- Added CI coverage for missing signing credentials and preserved normal
  certificate-based signing when secrets are configured.


## 0.4.0-alpha.1 — Desktop packaging (November 2026)

- NativePHP installer pipelines for Linux AppImage, Windows NSIS and macOS
  Intel/Apple Silicon DMG, with embedded PHP and release checksums.
- A separate, persistent encryption key per OS user profile; no install-wide
  encryption key or source credentials inside downloadable packages.
- Product-focused download and integration information in the README.
- Prepared public GitHub release distribution. Unsigned packages and update
  behavior require validation before promotion to a stable signed release.


## [0.3.0a1] — source-release candidate (2026-11)

- Separated the portable ActivityWatch implementation from the earlier local pilot importer.
- Removed organization-specific identifiers from the public application and example fixtures.
- Documented first-run configuration, privacy/security, contributing guidelines and release criteria.
- Added regression tests for the portable collector choice and retained previous midnight, gap and reconciliation tests.
- Prepared a GPL-3.0-or-later licensing **proposal** pending confirmation of copyright holders.
- Added source-quality CI and publication checks; desktop installers remain experimental and unsigned.

Earlier internal pilot changes were not public releases and are not described as published versions.
