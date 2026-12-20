=== PixAlchemy ===
Contributors: sumitsariket
Tags: image optimization, image resize, image compression, media library, performance
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Optimize and resize JPEG and PNG images locally with side-by-side visual review, non-destructive output, and safe bulk cleanup of originals.

== Description ==

PixAlchemy optimizes and resizes JPEG and PNG images directly on your server using WordPress's built-in GD or Imagick image editors, with no third-party APIs, accounts, or external data transfers.

= Why PixAlchemy =

* **Staged Before/After Visual Review:** Select up to 20 images per batch and inspect exact file size savings and side-by-side visual comparisons before committing any changes.
* **Non-Destructive Optimization:** Saving creates a new optimized Media Library attachment while preserving your original image untouched.
* **Originals Cleanup Queue with Auto-Dequeue Safety:** Review and selectively bulk delete original images from a dedicated **Originals Cleanup** tab. If an optimized copy is ever trashed or deleted anywhere in WordPress, its original is automatically dequeued from the cleanup list so you never lose the last remaining copy.
* **Private Staging Outside Webroot:** Temporary preview files are stored in the system temporary directory (`get_temp_dir()`) and streamed only to authenticated administrators, keeping staging isolated on both Apache and Nginx servers.
* **Optional Runtime Auto-Optimizer:** Optionally compress or resize new JPEG/PNG uploads automatically and control WordPress's default 2560px `big_image_size_threshold` setting from the Settings tab.
* **Built-In Safety Guardrails:** Images are never upscaled, EXIF metadata is stripped during processing, and files exceeding 8000px or 40 megapixels are skipped safely to protect server memory.

== Installation ==

1. Upload the `pixalchemy` folder to `/wp-content/plugins/` or install the ZIP via **Plugins -> Add New -> Upload Plugin**.
2. Activate **PixAlchemy** through the **Plugins** screen in WordPress.
3. Navigate to **Media -> PixAlchemy** to configure settings, run staged batch optimizations, or manage original files in the Originals Cleanup tab.

== Frequently Asked Questions ==

= Does PixAlchemy connect to any external servers or APIs? =

No. All image processing runs locally on your server using WordPress's native `WP_Image_Editor` (Imagick or GD).

= Does PixAlchemy overwrite my original images? =

No. Committing a batch saves each optimized image as a new Media Library attachment and tracks its relationship to the original. You decide when—or if—to remove original files from the **Originals Cleanup** tab.

= What happens if I delete an optimized image before cleaning up originals? =

PixAlchemy hooks into WordPress attachment deletion and trash events. The moment an optimized copy is deleted or trashed, its original is automatically removed from the **Originals Cleanup** queue.

= Which image formats are supported? =

JPEG and PNG images.

== Changelog ==

= 1.0.0 =
* Initial release of PixAlchemy.
* Added Settings tab with Runtime Auto-Optimizer, `big_image_size_threshold` toggle, and System Compatibility diagnostics.
* Added Optimization tab with 20-image staged batch processing and side-by-side visual comparison modal.
* Added non-destructive attachment saving and Originals Cleanup tab with automatic dequeue safety.
* Moved temporary preview staging to `get_temp_dir()` for Apache and Nginx isolation.

== Upgrade Notice ==

= 1.0.0 =
Initial release of PixAlchemy.
