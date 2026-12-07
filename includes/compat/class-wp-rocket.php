<?php
/**
 * Keeps WP Rocket's WebP compatibility from serving copies while the plugin serves none.
 *
 * @package Iminify\WordPress
 */

namespace Iminify\WordPress\Compat;

use Iminify\WordPress\Local_Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WP Rocket's WebP compatibility rewrites an image's address in a cached page
 * to a WebP file beside it whoever made it (from its 3.24.3, one smaller than
 * the image), so with it on
 * the plugin's copies reach the pages even when the person chose to serve them
 * nowhere. While the plugin's serving is Off, WP Rocket's documented filter of
 * the file types that may have a WebP answers none: its rewrite then finds no
 * image and keeps the page as one without WebP, and its settings, its
 * configuration and its own switch stay as the person set them. With any other
 * way of serving, WP Rocket is left to reach what the picture tags don't (an
 * image a widget prints, a link). Turning the serving setting to Off or back
 * empties the page caches already (`Rules::setting_changed()`), since WP Rocket
 * serves a WebP page it already keeps before it reads anything here.
 *
 * The plugin never declares itself to WP Rocket as a WebP plugin, which would
 * take an object of WP Rocket's own interface class and switch the person's
 * option off for good.
 */
class Wp_Rocket {

	/**
	 * Hooks the filter in, last, so no other filter puts a file type back.
	 */
	public static function register(): void {
		add_filter( 'rocket_file_extensions_for_webp', array( self::class, 'webp_sources' ), PHP_INT_MAX ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket's own filter.
	}

	/**
	 * The file types WP Rocket may serve a WebP in place of: none while the
	 * plugin's serving is Off, else the types it asked about.
	 *
	 * @param mixed $types The file types, as WP Rocket and other filters gave them.
	 * @return mixed
	 */
	public static function webp_sources( $types ) {
		return Local_Settings::DELIVERY_OFF === Local_Settings::get()['delivery'] ? array() : $types;
	}
}
