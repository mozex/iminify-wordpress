<?php
/**
 * The plugin's own runner, collecting before sending, and the sends held while the service's queue is full.
 *
 * @package Iminify\WordPress
 */

namespace Iminify\WordPress\Tests\Integration;

use ActionScheduler;
use ActionScheduler_QueueRunner;
use Iminify\WordPress\Lifecycle;
use Iminify\WordPress\Media\Bulk;
use Iminify\WordPress\Media\Optimizer;
use Iminify\WordPress\Media\Queue;
use Iminify\WordPress\Media\Records;
use Iminify\WordPress\Media\Runner;
use Iminify\WordPress\Media\Send_Hold;
use Iminify\WordPress\Option_Lock;
use Iminify\WordPress\Plugin;
use Iminify\WordPress\Site_Record;
use Iminify\WordPress\Tests\Support\Api_Stub;
use ReflectionMethod;
use WPDieException;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers the priority of every step that collects a group, the hold a full
 * queue puts on every send and what the runners claim meanwhile, and the
 * runner's request: when it is sent, its token, its lock, and the batch it
 * leaves Action Scheduler.
 */
class RunnerTest extends WP_UnitTestCase {

	const KEY = '41|Zx9vQe3LwR7tYp2mKd8sNf5hJc1bGa6uVo4iEy0r';

	const GROUP = '9d3c5c02-4e1f-4a6b-8d2c-3f5a7b9c1e24';

	/**
	 * The stand-in API.
	 *
	 * @var Api_Stub
	 */
	protected $api;

	/**
	 * The requests the site sent to its own admin-ajax.php, each with its arguments.
	 *
	 * @var list<array<string, mixed>>
	 */
	protected $posts = array();

	/**
	 * Whether Action Scheduler's async runner was hooked when the test began, to put back what a request unhooked.
	 *
	 * @var bool
	 */
	protected $async_hooked = false;

	public function set_up(): void {
		parent::set_up();
		$this->api = ( new Api_Stub() )->start();
		Plugin::keys()->save( self::KEY );
		Site_Record::forget();
		delete_option( Bulk::OPTION );
		Send_Hold::forget();
		Runner::forget();
		$site = Api_Stub::fixture( 'site' );

		$site['data']['settings']['optimize_on_upload'] = false;
		$this->api->on( 'GET', 'site', 200, $site );
		$this->api->on( 'POST', 'groups', 201, Api_Stub::fixture( 'group-open' ) );
		$this->api->on( 'POST', 'groups/' . self::GROUP . '/source', 202, Api_Stub::fixture( 'group-open' ) );
		as_unschedule_all_actions( '', array(), Optimizer::GROUP );
		$this->posts        = array();
		$this->async_hooked = false !== $this->dispatches_async();
		add_filter( 'pre_http_request', array( $this, 'capture' ), 5, 3 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'capture' ), 5 );

		if ( $this->async_hooked ) {
			ActionScheduler_QueueRunner::instance()->hook_dispatch_async_request();
		}
		$this->api->stop();
		Send_Hold::forget();
		Runner::forget();
		delete_option( Bulk::OPTION );
		as_unschedule_all_actions( '', array(), Optimizer::GROUP );
		Plugin::keys()->forget();
		Site_Record::forget();
		unset( $_POST['token'] );
		parent::tear_down();
	}

	public function test_every_step_that_collects_a_group_and_the_feeder_go_ahead_of_every_send(): void {
		$id = $this->fresh();

		Optimizer::queue( $id, Optimizer::BULK, 0 );
		$this->assertSame( Optimizer::PRIORITY_LATER, $this->priority( Optimizer::OPTIMIZE_HOOK, array( $id, Optimizer::BULK ) ) );

		/* The group opens and its source goes: its check waits at the collecting priority. */
		Optimizer::optimize( $id, Optimizer::BULK );
		$this->assertSame( Optimizer::PRIORITY_COLLECT, $this->priority( Optimizer::CHECK_HOOK, array( $id ) ) );

		/* Dropping the group deletes it from the service at the same priority. */
		Optimizer::cancel( $id );
		$this->assertSame( Optimizer::PRIORITY_COLLECT, $this->priority( Optimizer::DELETE_GROUP_HOOK, array( self::GROUP, 0 ) ) );

		/* A delete the service couldn't take yet tries again at the same priority. */
		as_unschedule_all_actions( '', array(), Optimizer::GROUP );
		$this->api->on( 'DELETE', 'groups/' . self::GROUP, 500, array( 'message' => 'Down.' ) );
		Optimizer::delete_group( self::GROUP, 0 );
		$this->assertSame( Optimizer::PRIORITY_COLLECT, $this->priority( Optimizer::DELETE_GROUP_HOOK, array( self::GROUP, 1 ) ) );

		/* A background run's next look too, so it feeds while another plugin's queue is long, whether it is the run's own or one brought forward. */
		as_unschedule_all_actions( '', array(), Optimizer::GROUP );
		$this->fresh();
		Bulk::start( Bulk::OPTIMIZE, Bulk::BACKGROUND );
		$this->assertSame( Optimizer::PRIORITY_COLLECT, $this->priority( Bulk::FEED_HOOK, array() ) );
		Bulk::wake();
		$this->assertSame( Optimizer::PRIORITY_COLLECT, $this->priority( Bulk::FEED_HOOK, array() ) );

		/* Claimed by hook, a due check goes before a send due longer: Action Scheduler takes the priority first. */
		as_unschedule_all_actions( '', array(), Optimizer::GROUP );
		as_schedule_single_action( time() - 600, Optimizer::OPTIMIZE_HOOK, array( $id, Optimizer::BULK ), Optimizer::GROUP, false, Optimizer::PRIORITY_UPLOAD );
		$check = as_schedule_single_action( time() - 5, Optimizer::CHECK_HOOK, array( $id ), Optimizer::GROUP, false, Optimizer::PRIORITY_COLLECT );
		$claim = ActionScheduler::store()->stake_claim( 1, null, Bulk::runner_hooks() );

		$this->assertSame( array( (string) $check ), array_map( 'strval', $claim->get_actions() ) );
		ActionScheduler::store()->release_claim( $claim );
	}

	public function test_a_send_turned_away_for_a_full_queue_holds_every_send_and_no_runner_spends_its_time_on_them(): void {
		$first  = $this->fresh();
		$second = $this->fresh();
		$this->api->on( 'POST', 'groups', 429, array( 'code' => 'rate_limited', 'message' => 'Too many images are waiting for your account.' ), array( 'Retry-After' => '30' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- a test's answer.

		Optimizer::optimize( $first, Optimizer::MANUAL );

		$until = Send_Hold::until();
		$this->assertNotNull( $until );
		$this->assertEqualsWithDelta( time() + 30, $until, 2 );
		$this->assertCount( 1, $this->api->calls( 'POST', 'groups' ) );

		/* An image queued while it holds is scheduled for its end, never run only to wait for it. */
		Optimizer::queue( $second, Optimizer::MANUAL, 0 );
		$this->assertEqualsWithDelta( $until, $this->scheduled( Optimizer::OPTIMIZE_HOOK, array( $second, Optimizer::MANUAL ) ), 1 );

		/* A held send reads nothing and writes nothing first: an image that stopped being one to send is set aside only once the hold ends. */
		$gone = $this->fresh();
		Optimizer::queue( $gone, Optimizer::MANUAL, 0 );
		as_unschedule_all_actions( Optimizer::OPTIMIZE_HOOK, array( $gone, Optimizer::MANUAL ), Optimizer::GROUP );
		wp_delete_file( (string) get_attached_file( $gone ) );
		Optimizer::optimize( $gone, Optimizer::MANUAL );

		$this->assertSame( Records::QUEUED, Records::get( $gone )['status'] );
		$this->assertEqualsWithDelta( $until, $this->scheduled( Optimizer::OPTIMIZE_HOOK, array( $gone, Optimizer::MANUAL ) ), 1 );
		as_unschedule_all_actions( Optimizer::OPTIMIZE_HOOK, array( $gone, Optimizer::MANUAL ), Optimizer::GROUP );

		/* An image whose group is already open is collected now, queued or run, since the hold stops only new groups. */
		$open = $this->fresh();
		Records::update(
			$open,
			array(
				'status' => Records::WAITING,
				'group'  => array(
					'id'         => 'open-group',
					'generation' => Records::get( $open )['generation'],
				),
			)
		);
		Optimizer::queue( $open, Optimizer::MANUAL, 0 );
		$at = $this->scheduled( Optimizer::OPTIMIZE_HOOK, array( $open, Optimizer::MANUAL ) );
		$this->assertGreaterThan( 0, $at );
		$this->assertLessThanOrEqual( time() + 1, $at );
		as_unschedule_all_actions( Optimizer::OPTIMIZE_HOOK, array( $open, Optimizer::MANUAL ), Optimizer::GROUP );

		Optimizer::optimize( $open, Optimizer::MANUAL );

		$at = $this->scheduled( Optimizer::CHECK_HOOK, array( $open ) );
		$this->assertGreaterThan( 0, $at );
		$this->assertLessThanOrEqual( time() + 1, $at );
		$this->assertFalse( Optimizer::pending( Optimizer::OPTIMIZE_HOOK, array( $open, Optimizer::MANUAL ) ) );
		as_unschedule_all_actions( Optimizer::CHECK_HOOK, array( $open ), Optimizer::GROUP );

		/* Another image's send asks the service nothing while it holds, and waits for its end as its own. */
		as_unschedule_all_actions( Optimizer::OPTIMIZE_HOOK, array( $second, Optimizer::MANUAL ), Optimizer::GROUP );
		Optimizer::optimize( $second, Optimizer::MANUAL );

		$this->assertCount( 1, $this->api->calls( 'POST', 'groups' ) );
		$this->assertSame( Records::QUEUED, Records::get( $second )['status'] );
		$this->assertSame( 0, Records::get( $second )['attempts'] );
		$this->assertEqualsWithDelta( $until, $this->scheduled( Optimizer::OPTIMIZE_HOOK, array( $second, Optimizer::MANUAL ) ), 1 );

		/* While it holds, a runner claims the steps that collect, never the sends, and finds nothing more to do. */
		as_unschedule_all_actions( '', array(), Optimizer::GROUP );
		$send   = as_schedule_single_action( time() - 60, Optimizer::OPTIMIZE_HOOK, array( $second, Optimizer::MANUAL ), Optimizer::GROUP, false, Optimizer::PRIORITY_UPLOAD );
		$resume = as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP, false, Optimizer::PRIORITY_COLLECT );

		$this->assertTrue( Runner::due() );
		$this->assertSame( 1, Bulk::drain( microtime( true ) + 5 ) );
		$this->assertSame( 'complete', ActionScheduler::store()->get_status( $resume ) );
		$this->assertSame( 'pending', ActionScheduler::store()->get_status( $send ) );
		$this->assertFalse( Runner::due() );
		$this->assertCount( 1, $this->api->calls( 'POST', 'groups' ) );

		/* The bulk page and the shell wait for the hold's end, not a second at a time on sends they may not take. */
		$wait = new ReflectionMethod( Bulk::class, 'until_due' );

		/* PHP before 8.1 calls a protected method only once allowed to; 8.5 deprecates asking. */
		if ( PHP_VERSION_ID < 80100 ) {
			$wait->setAccessible( true );
		}
		$this->assertEqualsWithDelta( $until - time(), $wait->invoke( null, null ), 1 );

		/* Once it ends, the send is due for every runner again. */
		Send_Hold::forget();
		$this->assertTrue( Runner::due() );
		$this->assertSame( 1, $wait->invoke( null, null ) );
	}

	public function test_a_shorter_hold_never_cuts_a_longer_one_another_request_set(): void {
		global $wpdb;

		/* This request read no hold; another then holds for a minute. */
		$this->assertNull( Send_Hold::until() );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'off')", Send_Hold::OPTION, (string) ( time() + 60 ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- another request's write, past this one's cache.

		/* Nor does this request go on reading the hold it had cached, which would send again within the longer one. */
		Send_Hold::extend( 30 );

		$this->assertEqualsWithDelta( time() + 60, Send_Hold::until(), 1 );
	}

	public function test_the_runner_is_sent_once_while_the_plugins_steps_are_due_with_a_token_and_no_cookies(): void {
		$_COOKIE['wordpress_logged_in_test'] = 'someone';

		/* Nothing due: no request. */
		Runner::dispatch();
		$this->assertSame( array(), $this->posts );

		as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		Runner::dispatch();

		$this->assertCount( 1, $this->posts );
		$post = $this->posts[0];
		$this->assertSame( admin_url( 'admin-ajax.php' ), $post['url'] );
		$this->assertFalse( $post['args']['blocking'] );
		$this->assertSame( Runner::ACTION, $post['args']['body']['action'] );
		$this->assertSame( 32, strlen( $post['args']['body']['token'] ) );
		$this->assertEmpty( $post['args']['cookies'] ?? array() );
		$this->assertTrue( Runner::running() );

		/* One at a time: a second dispatch while the first holds the lock sends nothing. */
		Runner::dispatch();
		$this->assertCount( 1, $this->posts );

		/* Action Scheduler may run one batch more meanwhile, so other plugins keep theirs. */
		$this->assertSame( 2, apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 1 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own filter, read as it reads it.

		unset( $_COOKIE['wordpress_logged_in_test'] );
	}

	public function test_the_runners_request_runs_the_due_steps_once_for_its_own_token_and_frees_the_lock(): void {
		$resume = as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		Runner::dispatch();
		$token = $this->posts[0]['args']['body']['token'];

		/* A forged token runs nothing and keeps the lock for the real request. */
		$_POST['token'] = str_repeat( 'a', 32 );
		$this->handle();
		$this->assertSame( 'pending', ActionScheduler::store()->get_status( $resume ) );
		$this->assertTrue( Runner::running() );
		$this->assertNotFalse( $this->dispatches_async() );

		$_POST['token'] = $token;
		$this->handle();
		$this->assertSame( 'complete', ActionScheduler::store()->get_status( $resume ) );

		/* Its end starts no run of every plugin's queue, as an admin-ajax.php request otherwise would. */
		$this->assertFalse( $this->dispatches_async() );
		$this->assertSame( 'Iminify runner', $this->last_context( $resume ) );
		$this->assertFalse( Runner::running() );
		$this->assertSame( 1, apply_filters( 'action_scheduler_queue_runner_concurrent_batches', 1 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Action Scheduler's own filter, read as it reads it.

		/* Nothing more due: it sends no other request. */
		$this->assertCount( 1, $this->posts );

		/* The same token again does nothing: it was spent. */
		$again = as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 7 ), Optimizer::GROUP );
		$this->handle();
		$this->assertSame( 'pending', ActionScheduler::store()->get_status( $again ) );
	}

	public function test_the_runner_waits_for_a_step_due_within_its_turn_and_hands_on_to_the_next_for_one_due_soon_after_it(): void {
		$now   = as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		$soon  = as_schedule_single_action( time() + Runner::BUDGET - Runner::WAIT + 1, Queue::RESUME_HOOK, array( 1 ), Optimizer::GROUP );
		$after = as_schedule_single_action( time() + Runner::BUDGET + 1, Queue::RESUME_HOOK, array( 2 ), Optimizer::GROUP );
		Runner::dispatch();
		$_POST['token'] = $this->posts[0]['args']['body']['token'];

		$this->handle();

		/* A group's next look a few seconds away is run in this turn, not left to the next cron run. */
		$this->assertSame( 'complete', ActionScheduler::store()->get_status( $now ) );
		$this->assertSame( 'complete', ActionScheduler::store()->get_status( $soon ) );

		/* One due within a few seconds of the turn's end starts the next runner, which waits for it. */
		$this->assertSame( 'pending', ActionScheduler::store()->get_status( $after ) );
		$this->assertCount( 2, $this->posts );
		$this->assertFalse( Runner::due() );
		$this->assertTrue( Runner::due( Runner::WAIT ) );
	}

	public function test_a_send_held_for_a_full_queue_is_due_for_the_runner_when_the_hold_ends(): void {
		as_schedule_single_action( time() - 5, Optimizer::OPTIMIZE_HOOK, array( $this->fresh(), Optimizer::BULK ), Optimizer::GROUP );
		Send_Hold::extend( 3 );

		$this->assertFalse( Runner::due() );
		$this->assertTrue( Runner::due( 4 ) );
		$this->assertSame( Send_Hold::until(), Bulk::next_runnable() );

		/* With no send waiting, the hold's end is nothing to wake for. */
		as_unschedule_all_actions( Optimizer::OPTIMIZE_HOOK );

		$this->assertNull( Bulk::next_runnable() );
	}

	public function test_a_request_that_found_only_held_sends_sends_no_other(): void {
		as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		Runner::dispatch();
		$_POST['token'] = $this->posts[0]['args']['body']['token'];

		/* Sends due behind a hold are no work for the runner, so it never loops on them. */
		Send_Hold::extend( 30 );
		as_schedule_single_action( time() - 5, Optimizer::OPTIMIZE_HOOK, array( $this->fresh(), Optimizer::BULK ), Optimizer::GROUP );
		$this->handle();

		$this->assertCount( 1, $this->posts );
		$this->assertFalse( Runner::running() );
	}

	public function test_a_request_that_ran_nothing_sends_no_other_even_when_a_step_is_due_by_its_end(): void {
		as_schedule_single_action( time() - 5, Optimizer::OPTIMIZE_HOOK, array( $this->fresh(), Optimizer::BULK ), Optimizer::GROUP );
		Runner::dispatch();
		$_POST['token'] = $this->posts[0]['args']['body']['token'];

		/* The hold ends while the request looks: it finds nothing it may take, and leaves the send to the next queue run. */
		$reads = 0;
		$ends  = static function () use ( &$reads ) {
			++$reads;

			return 1 === $reads ? time() + 30 : 0;
		};
		add_filter( 'pre_option_' . Send_Hold::OPTION, $ends );
		$this->handle();
		remove_filter( 'pre_option_' . Send_Hold::OPTION, $ends );

		$this->assertTrue( Runner::due() );
		$this->assertCount( 1, $this->posts );
	}

	public function test_a_runner_whose_lock_ran_out_never_frees_the_one_that_took_it_over(): void {
		as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 7 ), Optimizer::GROUP );
		Runner::dispatch();
		$_POST['token'] = $this->posts[0]['args']['body']['token'];

		/* While it runs, its lock runs out and another runner takes it over. */
		$taken     = null;
		$take_over = static function () use ( &$taken ): void {
			global $wpdb;

			if ( null !== $taken ) {
				return;
			}

			$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( time() - 1 ) ), array( 'option_name' => Runner::LOCK_OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- a test lets the lock run out.

			/* Taken a lock's length later than the first, as a takeover always is, so its end differs. */
			Option_Lock::take( Runner::LOCK_OPTION, 2 * Runner::LOCK_SECONDS );
			$taken = Option_Lock::held( Runner::LOCK_OPTION );
		};
		add_action( 'action_scheduler_before_execute', $take_over );
		$this->handle();
		remove_action( 'action_scheduler_before_execute', $take_over );

		$this->assertNotNull( $taken );
		$this->assertSame( $taken, Option_Lock::held( Runner::LOCK_OPTION ), 'The other runner keeps its lock.' );
		$this->assertTrue( Runner::running() );
	}

	public function test_a_request_that_could_not_leave_frees_the_lock(): void {
		as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		$refuse = static function ( $preempt, array $args, string $url ) {
			unset( $args );

			return admin_url( 'admin-ajax.php' ) === $url ? new WP_Error( 'http_request_failed', 'No route.' ) : $preempt;
		};
		add_filter( 'pre_http_request', $refuse, 1, 3 );
		Runner::dispatch();
		remove_filter( 'pre_http_request', $refuse, 1 );

		$this->assertFalse( Runner::running() );
		$this->assertNull( Option_Lock::held( Runner::TOKEN_OPTION ) );
	}

	public function test_turning_the_plugin_off_frees_the_runner_and_ends_the_hold(): void {
		as_schedule_single_action( time() - 5, Queue::RESUME_HOOK, array( 0 ), Optimizer::GROUP );
		Runner::dispatch();
		Send_Hold::extend( 30 );

		Lifecycle::deactivate();

		$this->assertFalse( Runner::running() );
		$this->assertNull( Send_Hold::until() );
		$this->assertFalse( get_option( Runner::TOKEN_OPTION ) );
	}

	/**
	 * The `pre_http_request` filter: keeps the site's requests to its own admin-ajax.php.
	 *
	 * @param mixed                $preempt What answers it.
	 * @param array<string, mixed> $args    The request's arguments.
	 * @param string               $url     Its address.
	 * @return mixed
	 */
	public function capture( $preempt, array $args, string $url ) {
		if ( false !== $preempt || admin_url( 'admin-ajax.php' ) !== $url ) {
			return $preempt;
		}

		$this->posts[] = array(
			'url'  => $url,
			'args' => $args,
		);

		return array(
			'headers'  => array(),
			'body'     => '',
			'response' => array(
				'code'    => 200,
				'message' => 'OK',
			),
			'cookies'  => array(),
		);
	}

	/**
	 * Whether Action Scheduler starts its async runner when this request ends: `has_action()`'s answer.
	 *
	 * @return int|false
	 */
	protected function dispatches_async() {
		return has_action( 'shutdown', array( ActionScheduler_QueueRunner::instance(), 'maybe_dispatch_async_request' ) );
	}

	/**
	 * Runs the runner's request, which ends with `wp_die()`.
	 */
	protected function handle(): void {
		try {
			Runner::handle();
		} catch ( WPDieException $e ) {
			unset( $e );
		}
	}

	/**
	 * An image no run has touched.
	 */
	protected function fresh(): int {
		$id = (int) self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );

		Optimizer::cancel( $id );

		foreach ( Records::ALL_META as $key ) {
			delete_post_meta( $id, $key );
		}

		return $id;
	}

	/**
	 * The priority of the pending action with this hook and these arguments.
	 *
	 * @param string      $hook The hook.
	 * @param list<mixed> $args Its arguments.
	 */
	protected function priority( string $hook, array $args ): int {
		$ids = as_get_scheduled_actions(
			array(
				'hook'   => $hook,
				'args'   => $args,
				'status' => 'pending',
			),
			'ids'
		);

		$this->assertCount( 1, $ids );

		return ActionScheduler::store()->fetch_action( (string) $ids[0] )->get_priority();
	}

	/**
	 * When the pending action with this hook and these arguments is due.
	 *
	 * @param string      $hook The hook.
	 * @param list<mixed> $args Its arguments.
	 */
	protected function scheduled( string $hook, array $args ): int {
		$next = as_next_scheduled_action( $hook, $args, Optimizer::GROUP );

		return is_int( $next ) ? $next : 0;
	}

	/**
	 * Who ran an action last, as Action Scheduler's log names it.
	 *
	 * @param int $action The action's id.
	 */
	protected function last_context( int $action ): string {
		$logs = ActionScheduler::logger()->get_logs( (string) $action );
		$last = '';

		foreach ( $logs as $log ) {
			if ( preg_match( '/^action complete via (.+)$/', $log->get_message(), $match ) ) {
				$last = $match[1];
			}
		}

		return $last;
	}
}
