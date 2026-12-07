<?php
/**
 * Optimizes one attachment through an upload group, in the background.
 *
 * @package Iminify\WordPress
 */

namespace Iminify\WordPress\Media;

use Iminify\WordPress\Admin\State;
use Iminify\WordPress\Api\Client;
use Iminify\WordPress\Api\Upload;
use Iminify\WordPress\Compat\Offload_Media;
use Iminify\WordPress\Folders\Optimizer as Folders_Optimizer;
use Iminify\WordPress\Local_Settings;
use Iminify\WordPress\Plugin;
use Iminify\WordPress\Reasons;
use Iminify\WordPress\Site_Record;
use Iminify\WordPress\Switching\Others;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Two Action Scheduler actions per attachment, neither of which ever waits:
 * the first opens a group for the attachment's original and sends it, the
 * second reads the group and, once it has finished, writes its files and
 * deletes it from Iminify. A wait the service asks for (`Retry-After`), a
 * group still being made or the service out of reach becomes the next run's
 * time. An upload itself never waits on any of it.
 *
 * Opening a group counts an image, so a group is opened again only when the
 * one open can no longer finish (it expired, it was lost, or the files it was
 * made for changed), never on an answer that went missing on the way: the
 * group is read first, and only a group still waiting for its source gets it.
 *
 * While the account's day is spent (Pause) no group opens and the attachment
 * reads `paused`; while the site has no working key it reads `parked`, keeping
 * any group it has open. Neither keeps a run scheduled: Queue sends them on.
 */
class Optimizer {

	const OPTIMIZE_HOOK = 'iminify_optimize_attachment';

	const CHECK_HOOK = 'iminify_check_group';

	const DELETE_GROUP_HOOK = 'iminify_delete_group';

	const GROUP = 'iminify';

	/**
	 * The service's refusal for a spent day, whichever count it was: images, or more files than are left.
	 */
	const DAILY_LIMIT = 'daily_limit_reached';

	/**
	 * Sent by an upload, an edit or regenerated sizes, which only runs while the site optimizes uploads.
	 */
	const AUTOMATIC = 'auto';

	/**
	 * Asked for by a person, which runs whatever that setting says.
	 */
	const MANUAL = 'manual';

	/**
	 * Sent by the bulk run (Bulk), which runs whatever that setting says and always takes the slower lane.
	 */
	const BULK = 'bulk';

	/**
	 * Every trigger, each a run's argument of its own.
	 */
	const TRIGGERS = array( self::AUTOMATIC, self::MANUAL, self::BULK );

	/**
	 * Action Scheduler's priorities: lower runs first, so a new upload goes before older work.
	 */
	const PRIORITY_UPLOAD = 5;

	const PRIORITY_LATER = 15;

	/**
	 * The priority of every step that collects or cleans up after a group (its
	 * check, its delete, an alt text's check) and of the bulk run's feeder: ahead
	 * of every send, in both lanes and ahead of other plugins' work at Action
	 * Scheduler's default of 10, so a group the service has finished is written
	 * back before anything new goes out. Its image is already counted, its files
	 * are waiting, and while they wait the service turns new groups away.
	 */
	const PRIORITY_COLLECT = 3;

	/**
	 * Seconds from a group's source arriving to its first check. Iminify makes
	 * a library image's files in seconds, and a finished group not yet checked
	 * still holds its place in a bulk run's window while the service waits for
	 * the next image, so the first look comes soon.
	 */
	const FIRST_CHECK = 5;

	/**
	 * Seconds until the next look at a library image's group still being made.
	 * While Iminify is making its files (some ended, the rest queued or being
	 * made), the next look comes in `Runner::WAIT` (10 s, more on a small
	 * allowance through `look_every()`): Iminify makes a group's files a few at a
	 * time over half a minute or so on a big plan, and a look every 5 s saw a
	 * group part made five times where every 10 s sees it three or four, while a
	 * longer wait would end the site's own runner's chain and leave the look to
	 * the next run of the scheduled tasks. Otherwise (none made yet while Iminify
	 * works on others, or a status this version doesn't know) the looks ease from
	 * 10 s to a minute as the group waits, as they always did, each a request the
	 * account's requests a minute count. The pace isn't read from the time since
	 * the group opened, which holds its wait in Iminify's queue.
	 *
	 * @param int                  $opened When the group opened.
	 * @param array<string, mixed> $answer The group as the service answered it.
	 */
	public static function next_check( int $opened, array $answer ): int {
		$outputs = isset( $answer['outputs'] ) && is_array( $answer['outputs'] ) ? $answer['outputs'] : array();
		$ended   = 0;
		$going   = 0;

		foreach ( $outputs as $output ) {
			$status = is_array( $output ) ? (string) ( $output['status'] ?? '' ) : '';

			if ( in_array( $status, array( 'completed', 'failed', 'already-optimized', 'cancelled' ), true ) ) {
				++$ended;
			} elseif ( in_array( $status, array( 'queued', 'optimizing' ), true ) ) {
				++$going;
			}
		}

		$every = self::look_every();

		if ( $ended > 0 && $going > 0 && count( $outputs ) === $ended + $going ) {
			return max( $every, Runner::WAIT );
		}

		return max( $every, (int) min( MINUTE_IN_SECONDS, 10 + max( 0, time() - $opened ) / 6 ) );
	}

	/**
	 * The fewest seconds between looks at a library group: `FIRST_CHECK`, or more
	 * when the library's groups being looked at would otherwise spend over half
	 * the requests a minute the account allows (Iminify's own figure, kept from
	 * its answers), since Iminify makes the files of every group on its way in
	 * turn and a group can read part made for most of its stay. The opens and
	 * sends keep the other half. The groups are counted by their pending or
	 * running checks in Action Scheduler's own table, whose index makes it cost
	 * what the groups on their way do, never a read of every image's post meta
	 * by value, and leaves out a record no check is coming for.
	 *
	 * A folder file's looks (`$folders`) count both pipelines' groups, so a
	 * folders run and the uploads beside it spend no more than that half between
	 * them; the library's count its own alone, so an upload during a folders run
	 * keeps its looks seconds apart. A library run and a folders run never go
	 * together, so the uploads' few looks are all a folders run adds to it.
	 *
	 * @param bool $folders Whether the look is at a folder file's group.
	 */
	public static function look_every( bool $folders = false ): int {
		global $wpdb;

		$limit = Client::request_limit();

		if ( null === $limit ) {
			return self::FIRST_CHECK;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Action Scheduler's own table, counted by its hook and status index on every look, which no cache would keep current.
		$groups = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions WHERE hook IN (%s, %s) AND status IN (%s, %s)", self::CHECK_HOOK, $folders ? Folders_Optimizer::CHECK_HOOK : self::CHECK_HOOK, 'pending', 'in-progress' ) );

		return max( self::FIRST_CHECK, (int) ceil( MINUTE_IN_SECONDS * $groups / max( 1, $limit / 2 ) ) );
	}

	/**
	 * Tries for a call that failed on the way (the service out of reach, or a 5xx) before the attachment shows the error.
	 */
	const MAX_ATTEMPTS = 6;

	/**
	 * Groups opened again for one change of the attachment's files before it shows an error, so nothing loops on the service's count.
	 */
	const MAX_REOPENS = 3;

	/**
	 * Tries to delete a group the service is still making, five minutes apart; its own prune deletes what is left.
	 */
	const MAX_DELETE_TRIES = 12;

	/**
	 * How long a client-side upload (WordPress 7.1's browser processing) is waited on for its sizes.
	 */
	const CLIENT_SIDE_WAIT = 600;

	/**
	 * Queues an attachment, once: a run already waiting for it covers this one.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param string $trigger    What asked for it: AUTOMATIC, MANUAL or BULK.
	 * @param int    $delay      Seconds before it runs.
	 */
	public static function queue( int $attachment, string $trigger = self::AUTOMATIC, int $delay = 10 ): void {
		$trigger = self::trigger( $trigger );
		$args    = array( $attachment, $trigger );

		/* The bulk run never takes the place of a run already waiting for the image, whatever asked for it. */
		if ( self::BULK === $trigger && self::has_run( $attachment ) ) {
			return;
		}

		/* Decided once, so an upload that waited for a batch doesn't come back behind older work for having waited. */
		$kept     = Records::get( $attachment )['priority'];
		$posted   = get_post_time( 'U', true, $attachment );
		$recent   = is_int( $posted ) && time() - $posted <= Declaration::RECENT_SECONDS;
		$priority = self::MANUAL === $trigger ? self::PRIORITY_UPLOAD : ( self::BULK === $trigger ? self::PRIORITY_LATER : ( $kept ?? ( $recent ? self::PRIORITY_UPLOAD : self::PRIORITY_LATER ) ) );

		if ( self::pending( self::OPTIMIZE_HOOK, $args ) ) {
			/* An upload's second event (the sizes a browser made) clears its place while its first run still waits. */
			if ( null === $kept ) {
				Records::update( $attachment, array( 'priority' => $priority ) );
			}

			return;
		}

		Records::update(
			$attachment,
			array(
				'status'   => Records::QUEUED,
				'trigger'  => $trigger,
				'priority' => $priority,
				'error'    => null,
			)
		);

		/* While the service's queue is full a new send would only wait for the hold's end once it runs, a row of its own each time; a group already open is collected at once. */
		$at = time() + $delay;

		if ( null === Records::get( $attachment )['group'] ) {
			$at = max( $at, (int) Send_Hold::until() );
		}

		as_schedule_single_action( $at, self::OPTIMIZE_HOOK, $args, self::GROUP, false, $priority );
	}

	/**
	 * Someone asked for an attachment to be optimized, here and now and at any
	 * level. An image the plugin already wrote goes back to its original first, so
	 * it comes out as a fresh upload at that level would: the service only replaces
	 * a file with a smaller one, and the plugin's last output would stand against a
	 * gentler level. Nothing changes when the service can't take it now.
	 *
	 * An image another optimizer compressed goes back the same way, from the
	 * original that plugin kept (`Restorer`), so it is an ordinary image by
	 * the time it is sent: its files are no longer that plugin's output, and no
	 * guard is passed by. Every refusal that costs nothing comes first, so a site
	 * that can't send it now never loses that plugin's savings for nothing.
	 *
	 * An image another optimizer converted into WebP or AVIF has nothing put
	 * back: its files are made again in their own format from the JPEG or PNG that
	 * plugin kept, and later from the plugin's own backup of it
	 * (`Originals::converted()`), each named without bytes (`redo`), so a gentler
	 * level lands as it would on an image put back.
	 *
	 * @param int         $attachment The attachment's id.
	 * @param string|null $level      The level, or null for the site's.
	 * @return true|WP_Error
	 */
	public static function ask( int $attachment, ?string $level = null ) {
		$redo    = null !== Originals::converted( $attachment ) || self::redoable( $attachment );
		$refusal = self::refusal( $attachment, $redo );

		if ( null !== $refusal ) {
			return $refusal;
		}

		if ( Restorer::AVAILABLE === Restorer::availability( $attachment ) ) {
			$restored = Restorer::restore( $attachment );

			if ( is_wp_error( $restored ) ) {
				return $restored;
			}
		}

		self::cancel( $attachment );
		Records::update(
			$attachment,
			array(
				'level' => $level,
				'fill'  => null,
				'redo'  => $redo,
			)
		);
		self::queue( $attachment, self::MANUAL, 0 );

		return true;
	}

	/**
	 * Someone asked for what an optimized image lacks, here and now. Unlike
	 * optimizing it again, nothing goes back first: the image is sent from its
	 * original at the level it has, and keeps its files unless the service betters
	 * them. It counts as one more image.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param string $what       Missing::FORMATS or Missing::SIZES.
	 * @return true|WP_Error
	 */
	public static function fill( int $attachment, string $what ) {
		$refusal = self::refusal( $attachment );

		if ( null !== $refusal ) {
			return $refusal;
		}

		if ( ! Missing::can_fill( $attachment ) ) {
			return new WP_Error( 'image_changed', __( 'This image has changed since Iminify optimized it, so optimize it again instead.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		if ( array() === Missing::of( $attachment, $what ) ) {
			return new WP_Error( 'nothing_missing', __( 'This image lacks nothing your site asks for now.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		self::send_for_missing( $attachment, $what, self::MANUAL );

		return true;
	}

	/**
	 * Queues an optimized image for what it lacks, at the level it has, so its
	 * files aren't replaced for a level nobody chose.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param string $what       Missing::FORMATS or Missing::SIZES.
	 * @param string $trigger    What asked for it: MANUAL or BULK.
	 */
	public static function send_for_missing( int $attachment, string $what, string $trigger ): void {
		$record = Records::get( $attachment );

		Records::update(
			$attachment,
			array(
				'fill'  => $what,
				'level' => isset( $record['result']['level'] ) && is_string( $record['result']['level'] ) ? $record['result']['level'] : null,
			)
		);

		self::queue( $attachment, $trigger, 0 );
	}

	/**
	 * Whether an image another optimizer compressed can be optimized again from the
	 * original that plugin kept: restoring it is the plugin's to do (not an original
	 * on that plugin's servers), or that plugin converted it into WebP or AVIF and
	 * kept its JPEG or PNG (`Originals::converted()`), and nothing else keeps it from
	 * being sent.
	 *
	 * @param int $attachment The attachment's id.
	 */
	public static function redoable( int $attachment ): bool {
		return null !== Others::verdict( $attachment )
			&& ( Restorer::AVAILABLE === Restorer::availability( $attachment ) || null !== Originals::converted( $attachment ) )
			&& null === self::why_not( $attachment, false, true );
	}

	/**
	 * Why someone can't send an image right now, or null when they can.
	 *
	 * @param int  $attachment The attachment's id.
	 * @param bool $redo       Whether it goes from another optimizer's original, which `ask()` puts back first.
	 */
	protected static function refusal( int $attachment, bool $redo = false ): ?WP_Error {
		$why = self::why_not( $attachment, false, $redo );

		if ( null !== $why ) {
			return new WP_Error( 'not_optimizable', $why['message'], array( 'status' => 422 ) );
		}

		$acting = Others::acting();

		if ( null !== $acting ) {
			return new WP_Error( Others::ACTING, Others::acting_message( $acting ), array( 'status' => 409 ) );
		}

		$site = Site_Record::fetch();

		if ( null === $site ) {
			return new WP_Error( 'not_connected', __( 'This site isn\'t connected to Iminify.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		if ( $site instanceof WP_Error ) {
			return $site;
		}

		if ( 'update_required' === ( $site['message']['code'] ?? '' ) ) {
			return new WP_Error( 'update_required', __( 'Update the Iminify plugin first.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		$until = Pause::until();

		if ( null !== $until ) {
			return new WP_Error(
				'day_spent',
				sprintf(
					/* translators: %s: the date and time the next batch opens. */
					__( 'Your account\'s images for the day are used up. The next batch opens on %s.', 'iminify-image-optimizer' ),
					(string) State::date( gmdate( 'c', $until ) )
				),
				array( 'status' => 409 )
			);
		}

		if ( Restorer::NO_ORIGINAL === Restorer::availability( $attachment ) ) {
			return new WP_Error( 'no_original', __( 'No original of this image was kept, so it can\'t be optimized again.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		if ( ! Disk::has_room_for( 0 ) ) {
			return new WP_Error( 'disk_full', __( 'The server is low on disk space. Free some up, then optimize this image.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		$metadata = wp_get_attachment_metadata( $attachment, true );
		$source   = Originals::find( $attachment, is_array( $metadata ) ? $metadata : array(), null );

		/* An original WordPress kept can stand aside for its `-scaled` copy, but any other source is the one that has to go. */
		$max = self::max_source( $site );

		if ( null !== $source && Originals::ORIGINAL !== $source['kind'] && null !== $max && (int) Offload_Media::bytes( $attachment, $source['path'] ) > $max ) {
			return new WP_Error( 'file_too_large', __( 'This image\'s original is too large to send: past your plan\'s file size, or more than this server\'s memory can hold.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		/* An image put back from another plugin's original keeps a backup of it whatever the setting, so there has to be room for one before anything is put back. */
		if ( $redo && null !== $source && ! Disk::has_room_for( (int) Offload_Media::bytes( $attachment, $source['path'] ) ) ) {
			return new WP_Error( 'disk_full', __( 'The server is low on disk space. Free some up, then optimize this image.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		/* Checked here as the run checks it, since optimizing again puts the original back before the run starts. */
		if ( ! Zip::available() ) {
			return new WP_Error( 'zip_unavailable', __( 'Not sent: this server\'s PHP can\'t open zip files. Ask your host to turn on PHP\'s zip extension.', 'iminify-image-optimizer' ), array( 'status' => 409 ) );
		}

		return null;
	}

	/**
	 * The sizes WordPress made again from the plugin's own output, as a regeneration
	 * does (Regenerate Thumbnails, `wp media regenerate`) when the main file is the
	 * plugin's: the file WordPress makes sizes from is one the plugin wrote, and the
	 * size's file isn't. They name no bytes, so the service's file made from the
	 * original takes their place, rather than standing against a copy of a copy.
	 *
	 * @param int                  $attachment The attachment's id.
	 * @param array<string, mixed> $metadata   Its metadata.
	 * @return list<string>
	 */
	protected static function regenerated( int $attachment, array $metadata ): array {
		$from = Originals::kept( $attachment );

		if ( '' === $from || ! Records::wrote( $attachment, $from ) ) {
			return array();
		}

		$folder = dirname( (string) get_attached_file( $attachment, true ) );
		$names  = array();

		foreach ( isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array() as $name => $size ) {
			$path = $folder . '/' . wp_basename( (string) ( $size['file'] ?? '' ) );

			if ( ( is_file( $path ) || Offload_Media::only_in_bucket( $attachment, $path ) ) && ! Records::wrote( $attachment, $path ) ) {
				$names[] = (string) $name;
			}
		}

		return $names;
	}

	/**
	 * The outputs of an image another optimizer converted whose files hold
	 * nothing worth keeping against the original it kept: every one at someone's
	 * ask, since nothing was put back first, else each file the plugin didn't
	 * write (that optimizer's), so the service's file made from the original takes
	 * its place, while the plugin's own keep theirs (a run for what it lacks).
	 *
	 * @param int                  $attachment The attachment's id.
	 * @param array<string, mixed> $metadata   Its metadata.
	 * @param bool                 $all        Whether someone asked for it to be optimized again.
	 * @return list<string>
	 */
	protected static function made_again( int $attachment, array $metadata, bool $all ): array {
		$attached = (string) get_attached_file( $attachment, true );
		$files    = array( Declaration::MAIN => $attached );

		foreach ( isset( $metadata['sizes'] ) && is_array( $metadata['sizes'] ) ? $metadata['sizes'] : array() as $name => $size ) {
			if ( is_array( $size ) && isset( $size['file'] ) ) {
				$files[ (string) $name ] = dirname( $attached ) . '/' . wp_basename( (string) $size['file'] );
			}
		}

		$names = array();

		foreach ( $files as $name => $path ) {
			if ( $all || ! Records::wrote( $attachment, $path ) ) {
				$names[] = (string) $name;
			}
		}

		return $names;
	}

	/**
	 * The bytes an image another optimizer converted had before it, by output, for
	 * its savings: what its result already says of a file the plugin wrote, else
	 * what that optimizer recorded of the file before it (Image Optimizer by
	 * Elementor's JPEG of each size, Modern Image Formats' upload for the main
	 * file). An output neither knows counts from its file as it is.
	 *
	 * @param int                                 $attachment The attachment's id.
	 * @param array<string, array<string, mixed>> $outputs    The declared outputs.
	 * @return array<string, int>
	 */
	protected static function converted_before( int $attachment, array $outputs ): array {
		$result = Records::get( $attachment )['result'];
		$trace  = Others::trace( $attachment );
		$before = array();

		foreach ( $outputs as $name => $output ) {
			$file = (string) $output['file'];
			$kept = (int) ( $result['outputs'][ $name ]['before'] ?? 0 );
			$was  = null === $trace ? 0 : (int) ( $trace['files'][ $file ]['before'] ?? 0 );

			if ( $kept > 0 && Records::wrote( $attachment, Paths::absolute( $file ) ) ) {
				$before[ (string) $name ] = $kept;
			} elseif ( $was > 0 ) {
				$before[ (string) $name ] = $was;
			}
		}

		return $before;
	}

	/**
	 * The largest original this site can send: the plan's file size, and where the
	 * site can't stream a file, what its memory holds (`Upload::max_bytes()`), so a
	 * larger original gives way to WordPress's `-scaled` copy.
	 *
	 * @param array<string, mixed> $site The site's record.
	 */
	public static function max_source( array $site ): ?int {
		$plan = isset( $site['max_file_size'] ) ? (int) $site['max_file_size'] : null;
		$here = Upload::max_bytes();

		return null === $plan || null === $here ? ( $plan ?? $here ) : min( $plan, $here );
	}

	/**
	 * Drops everything waiting for an attachment: its runs, and any group it has
	 * open, which is deleted from Iminify in the background.
	 *
	 * @param int $attachment The attachment's id.
	 */
	public static function cancel( int $attachment ): void {
		foreach ( self::TRIGGERS as $trigger ) {
			as_unschedule_all_actions( self::OPTIMIZE_HOOK, array( $attachment, $trigger ), self::GROUP );
		}

		as_unschedule_all_actions( self::CHECK_HOOK, array( $attachment ), self::GROUP );

		$group = Records::get( $attachment )['group'];

		if ( null !== $group ) {
			self::drop_group( $attachment, (string) ( $group['id'] ?? '' ) );
		}
	}

	/**
	 * Action Scheduler's run for OPTIMIZE_HOOK: opens the attachment's group and
	 * sends its source. A source brought back from WP Offload Media's bucket for
	 * it goes again once it was sent.
	 *
	 * @param mixed $attachment The attachment's id.
	 * @param mixed $trigger    What asked for it.
	 */
	public static function optimize( $attachment, $trigger = self::AUTOMATIC ): void {
		try {
			self::open( (int) $attachment, self::trigger( $trigger ) );
		} finally {
			Offload_Media::put_away( (int) $attachment );
		}
	}

	/**
	 * Opens the attachment's group and sends its source.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param string $trigger    What asked for it.
	 */
	protected static function open( int $attachment, string $trigger ): void {
		if ( 'attachment' !== get_post_type( $attachment ) ) {
			return;
		}

		/*
		 * A queue the service just said is full asks nothing of it: the image waits for the hold's end, as it would have
		 * after its own refusal. Asked before anything else is read or written, since Action Scheduler's own runners start
		 * every held send, and who shares the image's files, asked below, reads the post meta by value, which has no index.
		 * An image whose group is already open goes on to be collected, which the hold never stops.
		 */
		$held = Send_Hold::until();

		if ( null !== $held && null === Records::get( $attachment )['group'] ) {
			if ( ! self::pending( self::OPTIMIZE_HOOK, array( $attachment, $trigger ) ) ) {
				as_schedule_single_action( $held, self::OPTIMIZE_HOOK, array( $attachment, $trigger ), self::GROUP, false, self::priority( $attachment ) );
			}

			return;
		}

		/* An image someone asked to optimize again from another optimizer's original is put back from it further down, once nothing that costs nothing refuses it. */
		$redo = Records::get( $attachment )['redo'];

		/* An image that stopped being one to send since it was queued would otherwise stay queued, and hold its run open. Who shares its files is asked afresh, since this run writes them. */
		$why = self::why_not( $attachment, true, $redo );

		if ( null !== $why ) {
			self::skip( $attachment, $why );

			return;
		}

		$client = Plugin::client();

		Records::update( $attachment, array( 'trigger' => $trigger ) );

		if ( null === $client ) {
			self::park( $attachment, 'not_connected' );

			return;
		}

		$record = Records::get( $attachment );

		if ( null !== $record['group'] ) {
			/* A group already open for the files the attachment has now is the one to finish. */
			if ( (int) ( $record['group']['generation'] ?? -1 ) === $record['generation'] ) {
				self::later( $attachment, self::CHECK_HOOK, array( $attachment ), 0, false );

				return;
			}

			self::drop_group( $attachment, (string) ( $record['group']['id'] ?? '' ) );
		}

		/* While another optimizer acts on uploads nothing opens: it compresses the image itself, and a later look records it as its. */
		$acting = Others::acting();

		if ( null !== $acting ) {
			$theirs = $redo ? Others::why( $attachment, true ) : null;

			/* One still that plugin's output, sent to be optimized again from its original, stays that plugin's, so a run looking for those finds it again. */
			if ( null !== $theirs ) {
				Records::update( $attachment, array( 'redo' => false ) );
				Others::mark( $attachment, $theirs['other'] );
			} else {
				Records::fail( $attachment, Records::NOT_OPTIMIZED, Reasons::of( Others::ACTING, 'other_optimizer', array( $acting->slug() ) ) );
			}

			/* The run sends it again once the other optimizer stops, so it doesn't count as sent twice. */
			if ( self::BULK === $trigger ) {
				Bulk::returned();
			}

			return;
		}

		/* A batch that is shut asks nothing of the service, however many images come here while it is. */
		if ( self::waits_for_batch( $attachment ) ) {
			return;
		}

		/* Nor does an image whose old group was dropped above. */
		$held = Send_Hold::until();

		if ( null !== $held ) {
			if ( ! self::pending( self::OPTIMIZE_HOOK, array( $attachment, $trigger ) ) ) {
				as_schedule_single_action( $held, self::OPTIMIZE_HOOK, array( $attachment, $trigger ), self::GROUP, false, self::priority( $attachment ) );
			}

			return;
		}

		$site = Site_Record::cached() ?? Site_Record::fetch();

		if ( ! is_array( $site ) ) {
			self::refused( $attachment, $site instanceof WP_Error ? $site : null, self::OPTIMIZE_HOOK, array( $attachment, $trigger ) );

			return;
		}

		$settings = isset( $site['settings'] ) && is_array( $site['settings'] ) ? $site['settings'] : array();
		$message  = isset( $site['message']['code'] ) ? (string) $site['message']['code'] : '';

		if ( 'update_required' === $message ) {
			Records::fail( $attachment, Records::NOT_OPTIMIZED, Reasons::of( 'update_required' ) );

			return;
		}

		if ( self::AUTOMATIC === $trigger && empty( $settings['optimize_on_upload'] ) ) {
			Records::fail( $attachment, Records::NOT_OPTIMIZED, Reasons::of( 'off' ) );

			return;
		}

		/* The read above may have just found the day spent. */
		if ( self::waits_for_batch( $attachment ) ) {
			return;
		}

		if ( ! Zip::available() ) {
			Records::fail( $attachment, Records::SKIPPED, Reasons::of( 'zip_unavailable' ) );

			return;
		}

		$metadata = wp_get_attachment_metadata( $attachment, true );
		$metadata = is_array( $metadata ) ? $metadata : array();

		if ( self::awaits_client_sizes( $attachment, $metadata ) ) {
			as_schedule_single_action( time() + MINUTE_IN_SECONDS, self::OPTIMIZE_HOOK, array( $attachment, $trigger ), self::GROUP, false, self::priority( $attachment ) );

			return;
		}

		if ( ! Disk::has_room_for( 0 ) ) {
			self::no_room( $attachment );

			return;
		}

		/* Another optimizer's original goes back here, at the last moment before the group opens, so a wait or a refusal above never leaves the image restored and unsent. */
		if ( $redo ) {
			if ( ! self::put_back_theirs( $attachment, $trigger, $site ) ) {
				return;
			}

			$metadata = wp_get_attachment_metadata( $attachment, true );
			$metadata = is_array( $metadata ) ? $metadata : array();
			$record   = Records::get( $attachment );
		}

		/* An original only in WP Offload Media's bucket is brought back, then asked again of its own bytes. */
		$source = Originals::fetch( $attachment, $metadata, self::max_source( $site ) );

		if ( $source instanceof WP_Error ) {
			self::refused( $attachment, $source, self::OPTIMIZE_HOOK, array( $attachment, $trigger ) );

			return;
		}

		if ( null === $source ) {
			/* An image another optimizer converted has only the original it kept, which can be past what the site sends. */
			if ( null !== Originals::converted( $attachment ) ) {
				Records::fail( $attachment, Records::SKIPPED, Reasons::of( 'file_too_large' ) );

				return;
			}

			Records::fail( $attachment, Records::SKIPPED, Reasons::of( 'no_original', 'no_original_left' ) );

			return;
		}

		$converted = Originals::CONVERTED === $source['kind'] ? Originals::converted( $attachment ) : null;

		/* A file brought back from WP Offload Media's bucket is measured now, and may turn out to be another optimizer's output. An image that optimizer converted, sent at someone's ask, still has its files, which are made again in their format from the original it kept. */
		$other = Others::why( $attachment, true );

		if ( null !== $other && ! ( $redo && null !== $converted ) ) {
			self::skip( $attachment, $other );

			return;
		}

		$only  = null;
		$fresh = array();

		if ( Missing::SIZES === $record['fill'] ) {
			$sizes = Missing::make_sizes( $attachment );

			if ( null === $sizes ) {
				self::refused( $attachment, Offload_Media::unreachable(), self::OPTIMIZE_HOOK, array( $attachment, $trigger ) );

				return;
			}

			if ( array() === $sizes['only'] ) {
				if ( $sizes['lacking'] ) {
					Records::fail( $attachment, Records::NOT_OPTIMIZED, Reasons::of( 'sizes_failed' ) );
				} else {
					Missing::settle( $attachment );
					Records::end_fill( $attachment );
				}

				return;
			}

			$only     = $sizes['only'];
			$fresh    = $sizes['fresh'];
			$metadata = wp_get_attachment_metadata( $attachment, true );
			$metadata = is_array( $metadata ) ? $metadata : array();

			/* WP Offload Media uploads the sizes WordPress made and takes the image's files off the disk, a source brought back among them. */
			if ( ! is_file( $source['path'] ) ) {
				$source = Originals::fetch( $attachment, $metadata, self::max_source( $site ) );

				if ( ! is_array( $source ) ) {
					self::refused( $attachment, $source instanceof WP_Error ? $source : Offload_Media::unreachable(), self::OPTIMIZE_HOOK, array( $attachment, $trigger ) );

					return;
				}
			}
		} elseif ( null === $record['fill'] ) {
			$fresh = self::regenerated( $attachment, $metadata );
		}

		/* Nothing was put back first, so a file the plugin didn't write (that optimizer's), and at someone's ask every file, holds nothing worth keeping against the original. */
		if ( null !== $converted ) {
			$fresh = array_values( array_unique( array_merge( $fresh, self::made_again( $attachment, $metadata, $record['redo'] ) ) ) );
		}

		$declaration = Declaration::build( $attachment, $metadata, $source, $record['level'], self::BULK === $trigger || ( self::AUTOMATIC === $trigger && self::PRIORITY_LATER === self::priority( $attachment ) ), $only, $fresh );

		if ( is_wp_error( $declaration ) ) {
			Records::fail( $attachment, Records::SKIPPED, Reasons::from( $declaration ) );

			return;
		}

		/* Its savings are counted from the original that optimizer recorded, as an image put back counts them from its original, not from that optimizer's files. */
		if ( null !== $converted ) {
			foreach ( self::converted_before( $attachment, $declaration['outputs'] ) as $name => $bytes ) {
				$declaration['outputs'][ $name ]['before'] = $bytes;
			}
		}

		if ( Alt_Text::wanted( $attachment, $settings ) ) {
			$declaration['body']['alt_text'] = true;
		}

		/* A size no group can take (a file in another format, one another size shares) leaves nothing to send but the main file, which would count an image for nothing. */
		if ( null !== $only && array() === array_diff( array_keys( $declaration['outputs'] ), array( Declaration::MAIN ) ) ) {
			Missing::settle( $attachment );
			Records::end_fill( $attachment );

			return;
		}

		$backups = $record['backups'];

		/* Before the group opens, so a backup that can't be trusted costs no image. One put back from another optimizer's original is kept whatever the setting, or restoring it would end with that plugin's backup. */
		if ( Originals::BACKUP !== $source['kind'] ) {
			$keep = Local_Settings::get()['backups'] || $record['redo'];

			if ( $keep && ! Disk::has_room_for( (int) filesize( $source['path'] ) ) ) {
				self::no_room( $attachment );

				return;
			}

			$backups = $keep ? Backups::keep( $source['path'], $source['file'], $backups ) : Backups::retire( $source['path'], $source['file'], $backups );

			if ( is_wp_error( $backups ) ) {
				Records::fail( $attachment, Records::ERROR, Reasons::from( $backups ) );

				return;
			}

			/* The original kept in another format than the files is the source of every later send, and never goes over them (`Originals::converted()`). */
			Records::update(
				$attachment,
				null === $converted ? array( 'backups' => $backups ) : array(
					'backups'   => $backups,
					'converted' => array(
						'file'   => $source['file'],
						'plugin' => $converted['plugin'],
						'type'   => $converted['made'],
					),
				)
			);

			/* A source brought back from WP Offload Media's bucket goes from its backup, an identical file that stays, so the one brought back can go at once. */
			if ( $keep && isset( Records::get( $attachment )['fetched'][ $source['file'] ] ) ) {
				$source['path'] = Paths::backup( $source['file'] );
			}
		}

		$group = $client->open_group( $declaration['body'] );

		if ( is_wp_error( $group ) ) {
			self::refused( $attachment, $group, self::OPTIMIZE_HOOK, array( $attachment, $trigger ) );

			return;
		}

		Records::update(
			$attachment,
			array(
				'status'   => Records::WAITING,
				'attempts' => 0,
				'error'    => null,
				'group'    => array(
					'id'         => (string) ( $group['id'] ?? '' ),
					'generation' => Records::get( $attachment )['generation'],
					'outputs'    => $declaration['outputs'],
					'source'     => (string) Paths::relative( $source['path'] ),
					'type'       => $declaration['type'],
					'made'       => $declaration['made'],
					'sent'       => false,
					'opened'     => time(),
				),
			)
		);

		self::send( $attachment, $client );
	}

	/**
	 * Puts back the original another optimizer kept of an image someone asked to
	 * optimize again, so the image goes on as an ordinary one: its files are
	 * no longer that plugin's output, and its original is the one sent. One no
	 * reader claims any more goes on as it is. One that can't go now stays that
	 * plugin's, with nothing put back or sent: its restore is no longer the
	 * plugin's to do (its backup went missing since, or failed its size check), its
	 * original is past what the site can send, or there is no room for the backup
	 * it keeps. A restore that failed shows why. One that plugin converted
	 * into WebP or AVIF has nothing put back, and goes on from the original
	 * it kept (`Originals::converted()`).
	 *
	 * @param int                  $attachment The attachment's id.
	 * @param string               $trigger    What asked for it.
	 * @param array<string, mixed> $site       The site's record.
	 * @return bool Whether to go on and send it.
	 */
	protected static function put_back_theirs( int $attachment, string $trigger, array $site ): bool {
		$theirs = Others::why( $attachment, true );

		if ( null === $theirs ) {
			return true;
		}

		$metadata = wp_get_attachment_metadata( $attachment, true );
		$source   = Originals::find( $attachment, is_array( $metadata ) ? $metadata : array(), null );
		$max      = self::max_source( $site );
		$bytes    = null === $source ? 0 : (int) Offload_Media::bytes( $attachment, $source['path'] );

		$converted = null !== $source && Originals::CONVERTED === $source['kind'];

		if ( null === $source || ( ! $converted && Restorer::AVAILABLE !== Restorer::availability( $attachment ) ) || ( null !== $max && Originals::ORIGINAL !== $source['kind'] && $bytes > $max ) || ! Disk::has_room_for( $bytes ) ) {
			Records::update( $attachment, array( 'redo' => false ) );
			Others::mark( $attachment, $theirs['other'] );

			/* Nothing was sent: the run counts it as passed over. */
			if ( self::BULK === $trigger ) {
				Bulk::passed_over();
			}

			return false;
		}

		$restored = $converted ? true : Restorer::restore( $attachment );

		if ( is_wp_error( $restored ) ) {
			Records::fail( $attachment, Records::ERROR, Reasons::from( $restored ) );

			return false;
		}

		/* The restore read the image as a fresh one; it is still on its way, and keeps its backup. */
		Records::update(
			$attachment,
			array(
				'status'  => Records::QUEUED,
				'trigger' => $trigger,
				'error'   => null,
				'redo'    => true,
			)
		);

		return true;
	}

	/**
	 * Action Scheduler's run for CHECK_HOOK: reads the group, sends its source
	 * if it is still waiting for it, and writes its files once it has finished.
	 *
	 * @param mixed $attachment The attachment's id.
	 */
	public static function check( $attachment ): void {
		try {
			self::look( (int) $attachment );
		} finally {
			Offload_Media::put_away( (int) $attachment );
		}
	}

	/**
	 * Reads the group, and sends its source or writes its files.
	 *
	 * @param int $attachment The attachment's id.
	 */
	protected static function look( int $attachment ): void {
		$record = Records::get( $attachment );
		$group  = $record['group'];
		$client = Plugin::client();

		if ( null === $group || '' === (string) ( $group['id'] ?? '' ) ) {
			return;
		}

		if ( null === $client ) {
			self::park( $attachment, 'not_connected' );

			return;
		}

		if ( (int) $group['generation'] !== $record['generation'] ) {
			self::drop_group( $attachment, (string) $group['id'] );
			self::requeue( $attachment, false );

			return;
		}

		$answer = $client->group( (string) $group['id'] );

		if ( is_wp_error( $answer ) ) {
			if ( in_array( $answer->get_error_code(), array( 'not_found', 'http_404' ), true ) ) {
				Records::update( $attachment, array( 'group' => null ) );
				self::requeue( $attachment, true );

				return;
			}

			self::refused( $attachment, $answer, self::CHECK_HOOK, array( $attachment ) );

			return;
		}

		$status = (string) ( $answer['status'] ?? '' );

		if ( 'expired' === $status ) {
			self::drop_group( $attachment, (string) $group['id'] );
			self::requeue( $attachment, true );

			return;
		}

		if ( 'awaiting_source' === $status ) {
			self::send( $attachment, $client );

			return;
		}

		if ( empty( $group['sent'] ) ) {
			/* The source arrived although its answer never did. */
			Records::update( $attachment, array( 'group' => array_merge( $group, array( 'sent' => true ) ) ) );
		}

		if ( 'finished' !== $status ) {
			self::later( $attachment, self::CHECK_HOOK, array( $attachment ), self::next_check( (int) ( $group['opened'] ?? time() ), $answer ), false );

			return;
		}

		self::finish( $attachment, $client, $group, $answer );
	}

	/**
	 * Action Scheduler's run for DELETE_GROUP_HOOK: removes a group the plugin
	 * no longer needs from Iminify, trying again while the service is still
	 * making it.
	 *
	 * @param mixed $group The group's id.
	 * @param mixed $tries The tries made so far.
	 */
	public static function delete_group( $group, $tries = 0 ): void {
		$client = Plugin::client();

		if ( null === $client || ! is_string( $group ) || '' === $group ) {
			return;
		}

		$deleted = $client->delete_group( $group );

		if ( is_wp_error( $deleted ) && ! in_array( $deleted->get_error_code(), array( 'not_found', 'http_404' ), true ) && (int) $tries + 1 < self::MAX_DELETE_TRIES ) {
			as_schedule_single_action( time() + 5 * MINUTE_IN_SECONDS, self::DELETE_GROUP_HOOK, array( $group, (int) $tries + 1 ), self::GROUP, false, self::PRIORITY_COLLECT );
		}
	}

	/**
	 * Sends the open group's source, then checks back on it. A group that no
	 * longer takes it is read by the check, which tells a source that arrived
	 * from a group that expired.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param Client $client     The client.
	 */
	protected static function send( int $attachment, Client $client ): void {
		$group = Records::get( $attachment )['group'];

		if ( null === $group ) {
			return;
		}

		$source = Paths::absolute( (string) $group['source'] );

		/* A source WP Offload Media took off the disk again meanwhile comes back from its bucket. */
		if ( ! is_file( $source ) && Offload_Media::only_in_bucket( $attachment, $source ) && ! Offload_Media::bring_back( $attachment, $source ) ) {
			self::refused( $attachment, Offload_Media::unreachable(), self::CHECK_HOOK, array( $attachment ) );

			return;
		}

		$sent = $client->send_group_source( (string) $group['id'], $source, (string) $group['type'] );

		if ( is_wp_error( $sent ) && 'group_closed' !== $sent->get_error_code() ) {
			self::refused( $attachment, $sent, self::CHECK_HOOK, array( $attachment ) );

			return;
		}

		Records::update( $attachment, array( 'group' => array_merge( $group, array( 'sent' => ! is_wp_error( $sent ) ) ) ) );
		self::later( $attachment, self::CHECK_HOOK, array( $attachment ), is_wp_error( $sent ) ? 0 : self::look_every(), false );
	}

	/**
	 * Downloads a finished group, writes its files, and deletes it from Iminify.
	 *
	 * @param int                  $attachment The attachment's id.
	 * @param Client               $client     The client.
	 * @param array<string, mixed> $group      The open group as its record keeps it.
	 * @param array<string, mixed> $answer     The group as the service answered it.
	 */
	protected static function finish( int $attachment, Client $client, array $group, array $answer ): void {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$zip        = wp_tempnam( 'iminify-group.zip' );
		$downloaded = $client->download_group( (string) $group['id'], $zip );

		if ( is_wp_error( $downloaded ) ) {
			wp_delete_file( $zip );
			self::refused( $attachment, $downloaded, self::CHECK_HOOK, array( $attachment ) );

			return;
		}

		/* A restore or an edit that came along during the download dropped this group, and its files are no longer wanted. */
		$current = Records::get( $attachment );

		if ( (string) ( $current['group']['id'] ?? '' ) !== (string) $group['id'] || $current['generation'] !== (int) $group['generation'] ) {
			wp_delete_file( $zip );

			return;
		}

		$written = Writer::write( $attachment, $group, $answer, $zip );
		wp_delete_file( $zip );

		if ( is_wp_error( $written ) ) {
			self::drop_group( $attachment, (string) $group['id'] );

			if ( 'changed' === $written->get_error_code() ) {
				self::requeue( $attachment, true );

				return;
			}

			Records::fail( $attachment, Records::ERROR, Reasons::from( $written ) );

			return;
		}

		/* Nothing written for want of room isn't "optimized": it shows why, and goes again once there is some. */
		if ( $written['no_room'] > 0 && ! Writer::wrote_any( $written['outputs'] ) ) {
			self::drop_group( $attachment, (string) $group['id'] );
			self::no_room( $attachment );

			return;
		}

		$result = array(
			'level'       => isset( $answer['settings']['level'] ) ? (string) $answer['settings']['level'] : null,
			'formats'     => self::asked_formats( $answer, (string) ( $group['made'] ?? $group['type'] ?? '' ) ),
			'outputs'     => $written['outputs'],
			'skipped'     => $written['skipped'],
			'kept'        => count( $written['kept'] ),
			'credentials' => self::credentials( $answer ),
			'at'          => time(),
		);

		if ( null !== $current['fill'] && null !== $current['result'] ) {
			$result = Missing::merged( $current['result'], $result );

			/* A group for sizes made its copies of those sizes alone, so the image's other sizes still lack what they lacked. */
			if ( Missing::SIZES === $current['fill'] ) {
				$result['formats'] = isset( $current['result']['formats'] ) && is_array( $current['result']['formats'] ) ? $current['result']['formats'] : array();
			}
		}

		$result['sizes'] = Missing::accounted_for( $attachment );

		Records::update(
			$attachment,
			array(
				'status'   => Records::OPTIMIZED,
				'group'    => null,
				'error'    => null,
				'attempts' => 0,
				'reopens'  => 0,
				'level'    => null,
				'fill'     => null,
				'made'     => array(),
				'priority' => null,
				'redo'     => false,
				'result'   => $result,
			)
		);

		/* A group whose alt text is still being written stays until it comes (`Alt_Text`). */
		if ( Alt_Text::settle( $attachment, (string) $group['id'], $answer ) ) {
			self::delete_group( (string) $group['id'] );
		}

		/* Translations sharing the files serve these copies through their own pages, so each is pointed here, asked afresh. */
		Shared::point( $attachment, Shared::others( $attachment, true ) );

		/**
		 * An image's files were written: the plugin's output and its WebP and AVIF copies are in place.
		 *
		 * @param int                  $attachment The attachment's id.
		 * @param array<string, mixed> $result     What was written: `level`, `formats`, and each size's `before` and `after` bytes in `outputs`.
		 */
		do_action( 'iminify_image_optimized', $attachment, $result );
	}

	/**
	 * Whether the image the group was made from carried Content Credentials, the
	 * signed record of where it came from that every file made from it leaves out,
	 * and whether they say generative AI made it; null when it carried none.
	 *
	 * @param array<string, mixed> $answer The group as the service answered it.
	 * @return array{generative_ai: bool}|null
	 */
	protected static function credentials( array $answer ): ?array {
		$read = $answer['content_credentials'] ?? null;

		return is_array( $read ) ? array( 'generative_ai' => true === ( $read['generative_ai'] ?? null ) ) : null;
	}

	/**
	 * The copies' formats a finished group was asked for, read from its answer. The
	 * service answers the outputs' own format as `original`, so a WebP source's
	 * `webp` reads as asked too; it would otherwise read as missing on every run. An
	 * AVIF file never has a WebP beside it (the copy would be served in its
	 * place), so it lacks none.
	 *
	 * @param array<string, mixed> $answer The group as the service answered it.
	 * @param string               $type   The MIME type the outputs were made in: the source's, or the attachment's files' when another optimizer converted them.
	 * @return list<string>
	 */
	public static function asked_formats( array $answer, string $type ): array {
		$asked = 'image/avif' === $type ? array( 'webp' ) : array();
		$own   = array_search( $type, Writer::COPIES, true );

		foreach ( isset( $answer['settings']['formats'] ) && is_array( $answer['settings']['formats'] ) ? $answer['settings']['formats'] : array() as $format ) {
			$format = 'original' === $format && is_string( $own ) ? $own : $format;

			if ( isset( Writer::COPIES[ $format ] ) ) {
				$asked[] = (string) $format;
			}
		}

		return array_values( array_unique( $asked ) );
	}

	/**
	 * What a refusal or a failure does: a spent day stops every new group; a wait
	 * the service asks for, or one on the way, runs the same step again later; a
	 * key the service stopped disconnects the site and parks the attachment; anything
	 * else is the attachment's error to show.
	 *
	 * @param int           $attachment The attachment's id.
	 * @param WP_Error|null $error      What went wrong, or null for no answer at all.
	 * @param string        $hook       The step to run again.
	 * @param list<mixed>   $args       Its arguments.
	 */
	protected static function refused( int $attachment, ?WP_Error $error, string $hook, array $args ): void {
		$refusal = Refusal::decide( $error, self::OPTIMIZE_HOOK === $hook, Records::get( $attachment )['attempts'] );

		switch ( $refusal['then'] ) {
			case Refusal::PARK:
				self::park( $attachment, $refusal['code'] );
				return;
			case Refusal::PAUSE:
				self::waits_for_batch( $attachment );
				return;
			case Refusal::WAIT:
				/* A group the service turned away for the work already waiting there holds a bulk run back too, whoever sent it: the run's window can fill that queue, and halving it makes room for an upload. */
				if ( $refusal['throttled'] ) {
					Bulk::throttled( $refusal['seconds'] );
				}

				self::later( $attachment, $hook, $args, $refusal['seconds'], false, $error );
				return;
			case Refusal::RETRY:
				self::later( $attachment, $hook, $args, $refusal['seconds'], true, $error );
				return;
			default:
				self::fail( $attachment, $refusal['reason'] );
		}
	}

	/**
	 * Marks the attachment as waiting for the next batch, if one is shut.
	 *
	 * @phpstan-impure
	 *
	 * @param int $attachment The attachment's id.
	 * @return bool Whether it waits.
	 */
	protected static function waits_for_batch( int $attachment ): bool {
		if ( null === Pause::until() ) {
			return false;
		}

		Records::wait( $attachment, Records::PAUSED, Reasons::of( 'day_spent' ) );

		return true;
	}

	/**
	 * Marks the attachment as waiting for the site's connection. A group it has open stays on its record.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param string $code       Why the service can't be reached with this key.
	 */
	protected static function park( int $attachment, string $code ): void {
		Records::wait( $attachment, Records::PARKED, Reasons::of( $code, 'parked' ) );
	}

	/**
	 * Leaves the attachment as it is for want of disk space, with nothing counted.
	 *
	 * @param int $attachment The attachment's id.
	 */
	protected static function no_room( int $attachment ): void {
		Records::fail( $attachment, Records::NOT_OPTIMIZED, Reasons::of( 'disk_full' ) );
	}

	/**
	 * Runs a step again after a wait. A failure on the way counts toward the
	 * attachment's tries, and past them the error stays for the person to see;
	 * a wait the service asked for never runs out.
	 *
	 * @param int           $attachment The attachment's id.
	 * @param string        $hook       The step.
	 * @param list<mixed>   $args       Its arguments.
	 * @param int           $seconds    How long to wait.
	 * @param bool          $counts     Whether the wait counts as a failed try.
	 * @param WP_Error|null $error      The reason, kept on the record.
	 */
	protected static function later( int $attachment, string $hook, array $args, int $seconds, bool $counts, ?WP_Error $error = null ): void {
		$attempts = Records::get( $attachment )['attempts'] + ( $counts ? 1 : 0 );

		if ( $counts && $attempts > self::MAX_ATTEMPTS ) {
			self::fail( $attachment, Reasons::from( $error ) );

			return;
		}

		Records::update(
			$attachment,
			array(
				'status'   => self::CHECK_HOOK === $hook ? Records::WAITING : Records::QUEUED,
				'attempts' => $attempts,
				'error'    => null === $error ? null : Reasons::from( $error ),
			)
		);

		if ( ! self::pending( $hook, $args ) ) {
			as_schedule_single_action( time() + $seconds, $hook, $args, self::GROUP, false, self::CHECK_HOOK === $hook ? self::PRIORITY_COLLECT : self::priority( $attachment ) );
		}
	}

	/**
	 * Queues the attachment again with what first asked for it. A group lost
	 * on the service's side counts toward the attachment's reopens, which end
	 * in an error past the cap; files the attachment changed to don't.
	 *
	 * @param int  $attachment The attachment's id.
	 * @param bool $counts     Whether this reopen counts toward the cap.
	 */
	protected static function requeue( int $attachment, bool $counts ): void {
		$record  = Records::get( $attachment );
		$reopens = $record['reopens'] + ( $counts ? 1 : 0 );

		if ( $reopens > self::MAX_REOPENS ) {
			self::fail( $attachment, Reasons::of( 'reopened' ) );

			return;
		}

		Records::update( $attachment, array( 'reopens' => $reopens ) );
		self::queue( $attachment, self::trigger( $record['trigger'] ), 0 );
	}

	/**
	 * Shows an error for the attachment, deleting any group it had open from Iminify.
	 *
	 * @param int                  $attachment The attachment's id.
	 * @param array<string, mixed> $reason     Why, as `Reasons` makes it.
	 */
	protected static function fail( int $attachment, array $reason ): void {
		$group = Records::get( $attachment )['group'];

		if ( null !== $group ) {
			self::drop_group( $attachment, (string) ( $group['id'] ?? '' ) );
		}

		Records::fail( $attachment, Records::ERROR, $reason );
	}

	/**
	 * Forgets the attachment's open group, deleting it from Iminify in the background.
	 *
	 * @param int    $attachment The attachment's id.
	 * @param string $group      The group's id.
	 */
	protected static function drop_group( int $attachment, string $group ): void {
		Records::update( $attachment, array( 'group' => null ) );
		as_unschedule_all_actions( self::CHECK_HOOK, array( $attachment ), self::GROUP );

		if ( '' !== $group ) {
			as_schedule_single_action( time(), self::DELETE_GROUP_HOOK, array( $group, 0 ), self::GROUP, false, self::PRIORITY_COLLECT );
		}
	}

	/**
	 * Whether an attachment is an image the service optimizes, read from its
	 * file rather than its MIME type: WordPress keeps `image/heic` on an
	 * iPhone upload it turned into a JPEG.
	 *
	 * @param int $attachment The attachment's id.
	 */
	public static function is_optimizable( int $attachment ): bool {
		return null === self::why_not( $attachment );
	}

	/**
	 * Sets an image aside as one the plugin doesn't send, with the reason beside
	 * it; one sharing another's files is pointed at the holder, whose copies its
	 * pages then serve.
	 *
	 * @param int                                                $attachment The attachment's id.
	 * @param array{code: string, message: string, holder?: int, other?: array{plugin: string, before: int, after: int, files: int, original: bool, outputs: array<string, int>}} $why        Why, as `why_not()` answers.
	 */
	public static function skip( int $attachment, array $why ): void {
		/* An image another plugin optimized reads as that plugin's, not as one set aside. */
		if ( isset( $why['other'] ) ) {
			Others::mark( $attachment, $why['other'] );

			return;
		}

		Records::fail( $attachment, Records::SKIPPED, array_diff_key( $why, array( 'holder' => true ) ) );

		if ( isset( $why['holder'] ) ) {
			Shared::point( $why['holder'], array( $attachment ) );
		}
	}

	/**
	 * Why an attachment isn't an image the plugin sends, or null when it is.
	 *
	 * @param int  $attachment The attachment's id.
	 * @param bool $fresh      Whether to ask afresh who shares its files, as a run that writes them must (`Shared`).
	 * @param bool $redo       Whether it goes from another optimizer's original, put back before it is sent (`ask()`, `open()`): that plugin's output is no reason then, and only then.
	 * @return array{code: string, message: string, holder?: int, other?: array{plugin: string, before: int, after: int, files: int, original: bool, outputs: array<string, int>}}|null
	 */
	public static function why_not( int $attachment, bool $fresh = false, bool $redo = false ): ?array {
		$unsupported = Reasons::of( 'unsupported_format', 'unsupported_upload' );

		if ( 'attachment' !== get_post_type( $attachment ) || ! wp_attachment_is_image( $attachment ) ) {
			return $unsupported;
		}

		$file = (string) get_attached_file( $attachment, true );

		/* A file only in WP Offload Media's bucket is read from its name, and brought back when it is sent. */
		if ( '' === $file || ( ! is_file( $file ) && ! Offload_Media::only_in_bucket( $attachment, $file ) ) ) {
			$away = Others::away( $attachment );

			return null === $away ? Reasons::of( 'file_missing', 'file_missing_upload' ) : Reasons::of( 'file_missing', 'away', array( $away->slug() ) );
		}

		$type = Originals::type( $attachment, $file );

		/* A format the service doesn't take can be another plugin's output (Modern Image Formats' AVIF in a JPEG's place), which says so; a translation is the holder's to answer for. Its files are made again in that format from the original that plugin kept, at someone's ask. */
		if ( ( ! is_string( $type ) || ! isset( Declaration::FORMATS[ $type ] ) ) && null === Originals::converted( $attachment ) ) {
			return ( Shared::holder( $attachment, $fresh ) === $attachment ? Others::why( $attachment, $fresh ) : null ) ?? $unsupported;
		}

		$holder = Shared::holder( $attachment, $fresh );

		if ( $holder !== $attachment ) {
			return array_merge( Reasons::of( 'shared', 'shared', array( $holder ) ), array( 'holder' => $holder ) );
		}

		/* Another plugin's output is never sent for a second lossy pass, so it is read afresh here, where every send asks; an image put back from that plugin's original before it is sent is no longer its output. */
		$other = $redo ? null : Others::why( $attachment, $fresh );

		if ( null !== $other ) {
			return $other;
		}

		/**
		 * Whether the plugin sends an image at all, on upload, in bulk or at someone's press.
		 *
		 * @param bool $optimize   Whether to send it.
		 * @param int  $attachment The attachment's id.
		 */
		if ( ! apply_filters( 'iminify_optimize_image', true, $attachment ) ) {
			return Reasons::of( 'left_out', 'left_out_upload' );
		}

		return null;
	}

	/**
	 * Whether WordPress 7.1's browser processing is still making the sizes of
	 * a fresh upload: its metadata has none yet while the site makes sizes
	 * smaller than the image.
	 *
	 * @param int                  $attachment The attachment's id.
	 * @param array<string, mixed> $metadata   Its metadata.
	 */
	protected static function awaits_client_sizes( int $attachment, array $metadata ): bool {
		$posted = get_post_time( 'U', true, $attachment );

		if ( ! empty( $metadata['sizes'] ) || ! is_int( $posted ) || time() - $posted > self::CLIENT_SIDE_WAIT ) {
			return false;
		}

		$width  = (int) ( $metadata['width'] ?? 0 );
		$height = (int) ( $metadata['height'] ?? 0 );

		foreach ( wp_get_registered_image_subsizes() as $size ) {
			if ( ( $size['width'] > 0 && $size['width'] < $width ) || ( $size['height'] > 0 && $size['height'] < $height ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * A trigger as one of TRIGGERS, an unknown one read as an upload's.
	 *
	 * @param mixed $trigger What a run or a record says asked for it.
	 */
	public static function trigger( $trigger ): string {
		return in_array( $trigger, self::TRIGGERS, true ) ? (string) $trigger : self::AUTOMATIC;
	}

	/**
	 * Whether a step of the attachment's is waiting or running now: a run under
	 * way is no longer pending, so `has_run()` alone would read it as lost. A step
	 * still marked running long after it started died with its request (a fatal
	 * error, a time limit), and nothing marks it failed where the plugin's own
	 * runners ran it, so it counts only while it started lately.
	 *
	 * @param int $attachment The attachment's id.
	 */
	public static function has_step( int $attachment ): bool {
		if ( self::has_run( $attachment ) ) {
			return true;
		}

		foreach ( self::TRIGGERS as $trigger ) {
			if ( self::running( self::OPTIMIZE_HOOK, array( $attachment, $trigger ) ) ) {
				return true;
			}
		}

		return self::running( self::CHECK_HOOK, array( $attachment ) );
	}

	/**
	 * Whether this step started lately and is still running.
	 *
	 * @param string      $hook The step's hook.
	 * @param list<mixed> $args Its arguments.
	 */
	public static function running( string $hook, array $args ): bool {
		return array() !== as_get_scheduled_actions(
			array(
				'hook'             => $hook,
				'args'             => $args,
				'group'            => self::GROUP,
				'status'           => 'in-progress',
				'modified'         => time() - Bulk::STALL_SECONDS,
				'modified_compare' => '>=',
				'per_page'         => 1,
			),
			'ids'
		);
	}

	/**
	 * Whether the attachment has a run waiting, whatever asked for it.
	 *
	 * @param int $attachment The attachment's id.
	 */
	public static function has_run( int $attachment ): bool {
		foreach ( self::TRIGGERS as $trigger ) {
			if ( self::pending( self::OPTIMIZE_HOOK, array( $attachment, $trigger ) ) ) {
				return true;
			}
		}

		return self::pending( self::CHECK_HOOK, array( $attachment ) );
	}

	/**
	 * Whether a run of a step is already waiting.
	 *
	 * @param string      $hook The step.
	 * @param list<mixed> $args Its arguments.
	 */
	public static function pending( string $hook, array $args ): bool {
		return array() !== as_get_scheduled_actions(
			array(
				'hook'     => $hook,
				'args'     => $args,
				'group'    => self::GROUP,
				'status'   => 'pending',
				'per_page' => 1,
			),
			'ids'
		);
	}

	/**
	 * The attachment's place in the queue, as queue() decided it.
	 *
	 * @param int $attachment The attachment's id.
	 */
	protected static function priority( int $attachment ): int {
		return Records::get( $attachment )['priority'] ?? self::PRIORITY_LATER;
	}
}
