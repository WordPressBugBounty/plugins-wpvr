# WPVR
WP VR - 360 Panorama and virtual tour creator for WordPress is a customized panorama & virtual builder tool for WordPress websites.

## Changelog

### 9.4.2 (2026-12-10)
- **Fix:** Resolved mouse-wheel zoom not working on embedded 360° image tours.

### 9.4.0 (2026-12-04)
- **New:** Added customizable Sticky Navigation Bar for virtual tours in the New UI with top/left layouts, branding/logo controls, grouped items, modal/popup actions, and drag-and-drop ordering.
- **Security:** Upgraded bundled Video.js to `7.21.5` and disabled automatic DOM setup across frontend and admin enqueues to fix a Stored XSS vulnerability.

### 9.3.3 (2026-11-19)
- **Fix:** Enable Custom CSS toggle no longer turns off after saving a tour in the New UI.

### 9.3.2 (2026-11-10)
- **Enhancement:** Improved setup wizard onboarding flow, consent handling, and diagnostic event reliability.
- **Fix:** Prevented setup wizard completion from clearing unrelated browser `localStorage` data.
- **Fix:** Improved demo tour exclusion and draft handling during setup wizard template selection.

### 9.3.1 (2026-10-16)
- **Fix:** Resolved false-positive unsaved changes warning (`beforeunload` prompt) and prevented tour ID loss when switching a newly published tour from Classic to Modern UI.
- **Fix:** Improved admin tour list column rendering and scene thumbnail retrieval fallback logic.

### 9.3.0 (2026-10-13)
- **New:** Added external image URL support for 360° panorama scenes via CDN and cloud storage (Amazon S3, Cloudflare R2, Google Cloud Storage) across modern and classic tour editors.
- **New:** Added CDN video URL support for 360° video tours with cross-origin playback handling.
- **Enhancement:** Added real-time URL verification and WebGL CORS preflight validation before saving tour scenes.

### 9.2.0 (2026-10-08)
- **New:** Added Text Overlay feature to create customizable rich text overlays on tour scenes with WYSIWYG editing, styling, and layer controls.
- **New:** Added Sticker Hotspots with interactive templates including discount buttons, add-to-cart, action buttons, social share, and social proof.
- **Enhancement:** Added responsive scaling, container observation, and customizable styling options (dimensions, borders, typography) for sticker hotspots.
- **Enhancement:** Self-hosted Inter font files to eliminate Google Fonts CDN dependencies and improve loading performance.
- **Fix:** Optimized mobile panorama resolution with attachment metadata, local file fallbacks, device GPU limit checks, and cached attachment lookups.

### 9.1.4 (2026-10-02)
- **Fix:** Added missing alternative text (alt attribute) to the floor plan image for accessibility (WCAG) compliance.
- **Fix:** Improved floor plan pointer data handling and attribute escaping.
- **Fix:** Resolved duplicate telemetry tracker instantiation and event handling.

### 9.1.3 (2026-09-17)
- **Security Fix:** Resolved broken access control, authorization bypasses, and stored XSS vulnerabilities in the setup wizard, tour file import, and REST API endpoints.
- **Fix:** Restored Fluent Forms and WooCommerce product hotspot types in the modern tour editor.
- **Enhancement:** Added searchable dropdown with live search and request cancellation for selecting Fluent Forms and WooCommerce products in hotspot configuration.
- **Fix:** Improved Fluent Forms script handling, layout styling, and dynamic form re-initialization inside tour scenes.
- **Fix:** Resolved issue where scene numbering counter failed to reset after deleting scenes in the creation modal.
- **Fix:** Corrected typo in default scene name across translation strings.

### 9.1.2 (2026-09-15)
- **Fix:** Restored embed and social share functionality for virtual tours in the new UI (feature parity with legacy UI).
- **Fix:** Resolved embedded tour rendering issue (black screen) when tour loaded via the embed iframe.
- **Fix:** Improved tour type detection, hotspot rendering, and data validation across legacy and API services.

### 9.1.1 (2026-09-08)
- **Fix:** Resolved issue where tours created with the new UI failed to render when embedded.
- **Fix:** Improved tour type detection and state synchronization across legacy and REST API services.
- **Fix:** Prevented WordPress `wptexturize` and content filters from corrupting tour inline scripts.
- **Fix:** Resolved container ID conflicts and script errors when embedding multiple tour instances on the same page.
- **Fix:** Resolved hotspot click and modal popup display issues across different content formats.
- **Fix:** Added safe fallbacks to prevent PHP undefined key warnings in scene and hotspot data validation.

### 9.1.0 (2026-09-03)
- **New:** Added Breakdance page builder integration with dedicated WPVR block support.
- **New:** Added 360-degree video tour support with Video.js and VideoJS-VR integration in the modern tour editor and frontend.
- **Fix:** Resolved self-hosted 360-degree video dragging and touch navigation issues with robust deferred initialization.
- **Fix:** Resolved Gutenberg block inline script corruption caused by wptexturize modifying operators in the content filter.
- **Fix:** Improved video tour metadata handling, state synchronization, and toggle logic between UI modes and editor.

### 9.0.3 (2026-09-01)
- **Security Fix:** Enforced object-level authorization (BOLA) checks on tour REST API and AJAX endpoints so users can no longer read, edit, or delete tours they don't own.
- **Security Fix:** Restricted the UI mode toggle endpoint to administrators only.
- **Security Fix:** Sanitized hotspot content (including FluentForm hotspots) on both server and client sides to prevent stored XSS.

### 9.0.2 (2026-08-28)
- **Fix:** Resolved `wpvrhotspot is not defined` error when caching and JavaScript deferral plugins (such as Autoptimize, WP Rocket, LiteSpeed Cache) are active.
- **Fix:** Ensured frontend scripts and styles are reliably enqueued across Gutenberg blocks and page builder widgets.
- **Fix:** Resolved fatal error on `update.php` during plugin updates.
- **Fix:** Resolved mobile touch dragging and swipe navigation dropping or getting interrupted on mobile browsers.
- **Fix:** Ensured tour navigation controls (mouse drag, zoom, and keyboard movement) remain properly enabled by default on the Free tier.
- **Fix:** Corrected keyboard movement control setting mapping in the tour editor.

### 9.0.1 (2026-08-20)
- **Fix:** Fixed mouse drag & drop issue.
- **Fix:** Fixed unexpected variable warning.

### 9.0.0 (2026-08-20)
- **New:** Introducing the new WPVR user interface for a faster and more intuitive tour-building experience.
- **New:** Added keyboard accessibility to improve tour navigation and interaction.
- **New:** Added an imported tour indicator for easier identification of imported tours.
- **New:** Added smart warning diagnostics to help identify and resolve errors.
- **Fix:** Prevented hotspots from overlapping panorama controls.
- **Fix:** Fixed hotspot link types not opening configured destinations.
- **Fix:** Improved image-switching performance in the preview section.
- **Fix:** Fixed layout and alignment issues in the desktop tour builder.
- **Fix:** Removed unexpected warnings from WordPress admin screens.
- **Fix:** Fixed access and rendering issues for password-protected scenes.