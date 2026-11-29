<?php
/**
 * PHPStan stubs for WordPress 7.2 functions the plugin uses where available.
 *
 * The WordPress stubs package has no 7.2 release yet. The plugin only calls
 * these behind `function_exists()`, since it still supports 7.1, but without
 * a declaration PHPStan cannot know what they return. Signatures are copied
 * from WordPress 7.2. Drop this file once php-stubs/wordpress-stubs ships 7.2.
 *
 * @package UploadFromPhone
 */

declare(strict_types = 1);

/**
 * Determines whether the current request's browser honors the
 * Document-Isolation-Policy header.
 *
 * @since 7.2.0
 *
 * @return bool True when the browser is Chromium 137 or newer.
 */
function wp_is_document_isolation_policy_supported(): bool {
	return false;
}

/**
 * Sends the Document-Isolation-Policy header for cross-origin isolation.
 *
 * @since 7.2.0
 *
 * @return bool Whether the header was sent.
 */
function wp_send_document_isolation_policy_header(): bool {
	return false;
}
