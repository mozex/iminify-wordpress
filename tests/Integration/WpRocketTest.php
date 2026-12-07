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

	/**
	 * The serving setting the test reads, given without saving it, since a save
	 * writes the server's rules into the test site's own `.htaccess`.
	 *
	 * @var string
	 */
	protected $delivery = Local_Settings::DELIVERY_PICTURE;

	public function set_up(): void {
		parent::set_up();
		add_filter( 'pre_option_' . Local_Settings::OPTION, array( $this, 'settings' ) );
	}

	public function tear_down(): void {
		remove_filter( 'pre_option_' . Local_Settings::OPTION, array( $this, 'settings' ) );
		parent::tear_down();
	}

	/**
	 * The plugin's local settings with the test's way of serving.
	 *
	 * @return array<string, string>
	 */
	public function settings(): array {
		return array( 'delivery' => $this->delivery );
	}

	public function test_wp_rocket_finds_no_image_to_serve_as_webp_while_the_plugin_serves_no_copies(): void {
		$types = array( 'jpg', 'jpeg', 'jpe', 'png', 'gif' );

		foreach ( array( Local_Settings::DELIVERY_PICTURE, Local_Settings::DELIVERY_PAGE, Local_Settings::DELIVERY_RULES ) as $delivery ) {
			$this->delivery = $delivery;

			$this->assertSame( $delivery, Local_Settings::get()['delivery'] );
			$this->assertSame( $types, apply_filters( 'rocket_file_extensions_for_webp', $types ), $delivery ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Rocket's own filter.
		}

		$this->delivery = Local_Settings::DELIVERY_OFF;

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
