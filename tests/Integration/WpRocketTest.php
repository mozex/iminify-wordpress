<?php
/**
 * WP Rocket's WebP compatibility while the plugin serves no copies.
 *
 * @package Iminify\WordPress
 */

namespace Iminify\WordPress\Tests\Integration;

use Iminify\WordPress\Local_Settings;
use WP_UnitTestCase;

/**
 * WP Rocket's WebP compatibility rewrites an image's address to any WebP file
 * beside it, the plugin's copies included, through the file types its filter
 * answers. With the plugin's serving Off it answers none, so no page names a
 * copy; with any other way of serving it keeps the types WP Rocket asked about.
 */
class WpRocketTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( Local_Settings::OPTION );
		parent::tear_down();
	}

	public function test_wp_rocket_finds_no_image_to_serve_as_webp_while_the_plugin_serves_no_copies(): void {
		$types = array( 'jpg', 'jpeg', 'jpe', 'png', 'gif' );

		foreach ( array( Local_Settings::DELIVERY_PICTURE, Local_Settings::DELIVERY_PAGE, Local_Settings::DELIVERY_RULES ) as $delivery ) {
			Local_Settings::update( array( 'delivery' => $delivery ) );

			$this->assertSame( $types, apply_filters( 'rocket_file_extensions_for_webp', $types ), $delivery ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket's own filter.
		}

		Local_Settings::update( array( 'delivery' => Local_Settings::DELIVERY_OFF ) );

		/* Whatever another filter added before it, since the plugin's runs last. */
		add_filter( 'rocket_file_extensions_for_webp', array( $this, 'add_webp_source' ), 100 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket's own filter.

		$this->assertSame( array(), apply_filters( 'rocket_file_extensions_for_webp', $types ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket's own filter.

		remove_filter( 'rocket_file_extensions_for_webp', array( $this, 'add_webp_source' ), 100 );
	}

	/**
	 * Another plugin's filter adding a file type.
	 *
	 * @param mixed $types The file types.
	 * @return array<int, string>
	 */
	public function add_webp_source( $types ): array {
		return array_merge( (array) $types, array( 'bmp' ) );
	}
}
