<?php
/**
 * The plugin's own runner for its background steps.
 *
 * @package Iminify\WordPress
 */

namespace Iminify\WordPress\Media;

use Iminify\WordPress\Api\Client;
use Iminify\WordPress\Loopback;
use Iminify\WordPress\Option_Lock;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Action Scheduler runs every plugin's actions from one queue, oldest first
 * within a priority, as much as a cron tick allows: once a minute on most
 * sites. Another plugin's long queue (a cache's preload, thousands of pages at a
 * few seconds each) then fills each tick, and the images the service has
 * finished wait uncollected while it turns new ones away. So whenever Action
 * Scheduler's queue has run and the plugin's own steps are due, the site posts
 * to itself once (`admin-ajax.php`, without waiting for the answer), and that
 * request runs only the plugin's steps for a while (`Bulk::drain()`), collecting
 * first (`Optimizer::PRIORITY_COLLECT`), then posts again while it found work
 * and more is due. Nothing is scheduled for it, so it ends by itself.
 *
 * One runs at a time (`Option_Lock`), and while one runs Action Scheduler may
 * run one batch more, so the runner never takes the only one other plugins
 * have. The request carries a token used once, kept as its hash in a row of its
 * own and spent in one statement, so a replayed or forged request does nothing
 * but boot WordPress; it carries the site's basic-auth password as WP-Cron's
 * spawn does (`Loopback`), and no cookies. Where the site can't reach itself,
 * the lock expires, and Action Scheduler's own runner goes on as before.
 */
class Runner {

	/**
	 * The `admin-ajax.php` action the request names.
	 */
	const ACTION = 'iminify_run_queue';

	const LOCK_OPTION = 'iminify_runner_lock';

	const TOKEN_OPTION = 'iminify_runner_token';

	/**
	 * Seconds of work one request does: within the 30 most hosts allow a request.
	 */
	const BUDGET = 20;

	/**
	 * How long the lock is held at most: a request that never arrives frees it
	 * then, and one that runs keeps it through its budget and a last step begun
	 * just before the budget ran out, which can wait on a transfer to or from
	 * the service for as long as the client allows one.
	 */
	const LOCK_SECONDS = self::BUDGET + Client::TRANSFER_TIMEOUT + MINUTE_IN_SECONDS;

	/**
	 * How soon a step must be due for a finished turn to start the next runner,
	 * which waits for it. Short on purpose: the runner holds one of the site's
	 * PHP workers while it waits, so it chains only while looks come seconds
	 * apart, and a run whose steps are spread out (a busy service, a hold) falls
	 * back to the next cron run.
	 */
	const WAIT = 10;

	/**
	 * Hooks the runner in.
	 */
	public static function register(): void {
		add_action( 'action_scheduler_after_process_queue', array( self::class, 'dispatch' ) );
		add_action( 'wp_ajax_nopriv_' . self::ACTION, array( self::class, 'handle' ) );
		add_action( 'wp_ajax_' . self::ACTION, array( self::class, 'handle' ) );
		add_filter( 'action_scheduler_queue_runner_concurrent_batches', array( self::class, 'batches' ) );
	}

	/**
	 * Starts a runner when one of the plugin's steps is due and none runs. Action
	 * Scheduler's hook calls it with no argument, which WordPress passes on as an
	 * empty string, so the lookahead lives in `start()`.
	 */
	public static function dispatch(): void {
		self::start( 0 );
	}

	/**
	 * Starts a runner when one of the plugin's steps it may take is due within
	 * these seconds and none runs.
	 *
	 * @param int $within Seconds ahead a step may be due.
	 */
	protected static function start( int $within ): void {
		if ( ! self::due( $within ) || ! Option_Lock::take( self::LOCK_OPTION, self::LOCK_SECONDS ) ) {
			return;
		}

		$token = wp_generate_password( 32, false );

		self::keep( hash( 'sha256', $token ) );

		$sent = wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			Loopback::async(
				array(
					'timeout'   => 0.01,
					'blocking'  => false,
					/** This filter is documented in wp-includes/class-wp-http-streams.php */
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core's own filter for a request to the site itself, read as WP-Cron's spawn reads it.
					'body'      => array(
						'action' => self::ACTION,
						'token'  => $token,
					),
				)
			)
		);

		/* A request that couldn't even leave frees the lock at once. */
		if ( is_wp_error( $sent ) ) {
			self::forget();
		}
	}

	/**
	 * The request: spends its token, runs the plugin's due steps for the budget,
	 * and starts the next runner while there was work and more is due.
	 */
	public static function handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the request comes from the site itself, with no session; the one-time token below is its proof.
		$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? sanitize_text_field( wp_unslash( $_POST['token'] ) ) : '';

		if ( '' === $token || ! self::spend( hash( 'sha256', $token ) ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		/* The lock as the dispatch took it: freed below only while it is still this run's, never a later runner's that took over an expired one. */
		$held = Option_Lock::held( self::LOCK_OPTION );

		/* The request was sent without waiting for its answer, so it goes on after the sender hangs up, for as long as its lock. */
		ignore_user_abort( true );

		if ( class_exists( 'ActionScheduler_Compatibility' ) ) {
			\ActionScheduler_Compatibility::raise_time_limit( self::LOCK_SECONDS );
		}

		/*
		 * An admin-ajax.php request has Action Scheduler start its own async runner
		 * for every plugin's queue at its end; this one runs only the plugin's steps,
		 * and starting another plugin's work from here would run it nearly without
		 * a break for as long as the plugin's steps are due.
		 */
		if ( class_exists( 'ActionScheduler_QueueRunner' ) ) {
			\ActionScheduler_QueueRunner::instance()->unhook_dispatch_async_request();
		}

		$ran = 0;

		try {
			$ran = Bulk::drain( microtime( true ) + self::BUDGET );
		} finally {
			if ( null !== $held ) {
				Option_Lock::release( self::LOCK_OPTION, $held );
			}
		}

		/* A turn that ran something hands on while a step is due within WAIT, so a run whose looks are seconds apart never falls back to the next cron run between them. */
		if ( $ran > 0 ) {
			self::start( self::WAIT );
		}

		wp_die( '', '', array( 'response' => 200 ) );
	}

	/**
	 * The `action_scheduler_queue_runner_concurrent_batches` filter: one batch
	 * more while the runner holds a claim, which Action Scheduler counts as one.
	 *
	 * @param mixed $batches The batches allowed at once.
	 * @return mixed
	 */
	public static function batches( $batches ) {
		return is_numeric( $batches ) && self::running() ? (int) $batches + 1 : $batches;
	}

	/**
	 * Whether a step the runner may take is due, now or within these seconds:
	 * held by no runner, and not a send the service's full queue holds back.
	 *
	 * @param int $within Seconds ahead a step may be due.
	 */
	public static function due( int $within = 0 ): bool {
		$next = Bulk::next_runnable();

		return null !== $next && $next <= time() + $within;
	}

	/**
	 * Whether a runner holds the lock now.
	 */
	public static function running(): bool {
		$until = Option_Lock::held( self::LOCK_OPTION );

		return is_numeric( $until ) && (int) $until > time();
	}

	/**
	 * Frees the lock and drops a token not spent: the plugin turned off, or a request that never left.
	 */
	public static function forget(): void {
		global $wpdb;

		Option_Lock::release( self::LOCK_OPTION );
		$wpdb->delete( $wpdb->options, array( 'option_name' => self::TOKEN_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the token row is never read through the options API.
	}

	/**
	 * Keeps the token's hash for the request to spend, over any left unspent.
	 *
	 * @param string $hash The token's hash.
	 */
	protected static function keep( string $hash ): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- one statement whatever was there, never read through the options API.
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = VALUES(option_value)", self::TOKEN_OPTION, $hash ) );
	}

	/**
	 * Spends a token: true only for the request that deletes its row, so a
	 * second request with the same token, or a forged one, gets nothing.
	 *
	 * @param string $hash The token's hash.
	 */
	protected static function spend( string $hash ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a conditional delete is the one-time check.
		return 1 === $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::TOKEN_OPTION, $hash ) );
	}
}
