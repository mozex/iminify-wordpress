<?php
/**
 * Sends held while Iminify's queue for the account is full.
 *
 * @package Iminify\WordPress
 */

namespace Iminify\WordPress\Media;

use Iminify\WordPress\Folders\Optimizer as Folder_Optimizer;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * When the service turns a new group away for the work already waiting on it
 * (`rate_limited`), every other image or file waiting to be sent would be turned
 * away too until it has finished some, since its limit counts the whole account.
 * So the refusal holds the site's sends until the wait the service asked: the
 * plugin's own runners (the bulk page, the shell, `Runner`) leave the send steps
 * unclaimed meanwhile and collect finished groups instead, and a send Action
 * Scheduler starts during the hold waits for its end without calling the service.
 * It holds no image's group and no other step, and nothing reads it as a spent
 * day (`Pause`).
 */
class Send_Hold {

	const OPTION = 'iminify_send_hold';

	/**
	 * The steps that open a group, the only ones held.
	 */
	const HOOKS = array( Optimizer::OPTIMIZE_HOOK, Folder_Optimizer::OPTIMIZE_HOOK );

	/**
	 * Holds the sends for at least this long, never shortening a longer hold.
	 *
	 * @param int $seconds The wait the service asked for.
	 */
	public static function extend( int $seconds ): void {
		global $wpdb;

		$until = time() + max( 1, $seconds );

		/* Read past this request's cache, which can hold an end another request has since moved later. */
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one small row, read as it stands right before it is written.
		$stored = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) );

		if ( $until > $stored ) {
			update_option( self::OPTION, $until, false );

			return;
		}

		/* The longer hold another request set is this request's too from now, or its next send would ask the service again. */
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
	}

	/**
	 * When the hold ends, or null when sends go now.
	 */
	public static function until(): ?int {
		$until = self::stored();

		return $until > time() ? $until : null;
	}

	/**
	 * The send steps a runner may claim now: none while the hold lasts.
	 *
	 * @param list<string> $hooks The steps the runner takes.
	 * @return list<string>
	 */
	public static function claimable( array $hooks ): array {
		return null === self::until() ? $hooks : array_values( array_diff( $hooks, self::HOOKS ) );
	}

	/**
	 * Ends the hold.
	 */
	public static function forget(): void {
		delete_option( self::OPTION );
	}

	/**
	 * The stored end, as a timestamp, or 0 for none.
	 */
	protected static function stored(): int {
		return (int) get_option( self::OPTION, 0 );
	}
}
