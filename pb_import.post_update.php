<?php

/**
 * @file
 * Post-update functions for pb_import.
 */

declare(strict_types=1);

/**
 * Rebuilds caches for the import permission and the import services.
 */
function pb_import_post_update_import_permission(): void {
  // Empty on purpose: running any update clears the caches, and the import
  // services need that because their constructors changed.
}
