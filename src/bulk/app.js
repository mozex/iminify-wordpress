/**
 * The bulk page: the library's counts and savings, the run with its controls,
 * and the two runs a person starts here, optimize and restore. A run in the
 * background is read every few seconds; a run "while this page is open" is
 * driven by this page, one request after another, for as long as it stays open.
 * Drawn with the design system's parts (`src/ui`).
 */
import {
	createInterpolateElement,
	useCallback,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, _x, sprintf } from '@wordpress/i18n';

import { call } from '../settings/api';
import {
	Button,
	Callout,
	Chip,
	Choices,
	CodeCopy,
	Confirm,
	Count,
	Empty,
	ErrorState,
	ExternalLink,
	formatNumber,
	Icon,
	Loading,
	Panel,
	PanelTitle,
	ProgressBar,
	Ring,
	useAsk,
	useHeaderStatus,
} from '../ui';

/**
 * How often the page reads a background run.
 */
const READ_EVERY_MS = 5000;

export default function App() {
	const [ state, setState ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ mode, setMode ] = useState( 'background' );
	const timer = useRef( null );
	const presses = useRef( 0 );

	const run = useCallback( ( path, method, data ) => {
		presses.current++;
		setBusy( true );
		setError( null );

		return call( path, method, data )
			.then( ( next ) => {
				setState( next );

				return next;
			} )
			.catch( ( failure ) => setError( failure ) )
			.finally( () => setBusy( false ) );
	}, [] );

	useEffect( () => {
		run( '/bulk?estimate=1' );
	}, [ run ] );

	const connected = Boolean( state?.connected );

	let pillState = null;

	if ( null !== state ) {
		pillState = connected ? 'on' : 'off';
	}

	useHeaderStatus(
		pillState,
		connected
			? __( 'Connected', 'iminify-image-optimizer' )
			: __( 'Not connected', 'iminify-image-optimizer' )
	);

	const going = state?.run?.status === 'running';
	const pageMode = state?.run?.mode === 'page';
	/* A run in this page's mode is driven from here while it goes on, and after a pause or a stop until what it sent is back. */
	const driving =
		pageMode &&
		( going || state?.queue?.working > 0 || state?.queue?.alt_texts > 0 );
	const reading = going && ! pageMode;

	useEffect( () => {
		if ( ! driving && ! reading ) {
			return undefined;
		}

		let stopped = false;

		const next = ( wait ) => {
			timer.current = setTimeout( () => {
				const press = presses.current;

				call(
					driving ? '/bulk/step' : '/bulk',
					driving ? 'POST' : 'GET'
				)
					.then( ( answer ) => {
						if ( stopped ) {
							return;
						}

						/* A press answered while this was on its way already drew the newer state. */
						if ( press === presses.current ) {
							setState( answer );
						}

						const now = answer.run;
						const goesOn =
							now?.mode === 'page'
								? now.status === 'running' ||
									answer.queue?.working > 0 ||
									answer.queue?.alt_texts > 0
								: now?.status === 'running';

						if ( ! goesOn ) {
							call( '/bulk?estimate=1' )
								.then(
									( fresh ) =>
										press === presses.current &&
										setState( fresh )
								)
								.catch( () => {} );

							return;
						}

						next(
							driving
								? Math.max( 1, answer.next_step ?? 1 ) * 1000
								: READ_EVERY_MS
						);
					} )
					.catch( () => ! stopped && next( READ_EVERY_MS * 2 ) );
			}, wait );
		};

		next( driving ? 0 : READ_EVERY_MS );

		return () => {
			stopped = true;
			clearTimeout( timer.current );
		};
	}, [ driving, reading ] );

	const scanning = Boolean( state?.folders?.scanning );

	/* A look through the folders under way blocks their run, so the page walks it on, as their own page does. */
	useEffect( () => {
		if ( ! scanning ) {
			return undefined;
		}

		let stopped = false;
		const press = presses.current;
		const walk = setTimeout( () => {
			call( '/folders/scan', 'POST', { continue: true } )
				.then( () => call( '/bulk' ) )
				.then(
					( next ) =>
						! stopped &&
						press === presses.current &&
						setState( next )
				)
				.catch( () => {} );
		}, 300 );

		return () => {
			stopped = true;
			clearTimeout( walk );
		};
	}, [ scanning, state ] );

	if ( null === state ) {
		return error ? (
			<ErrorState
				message={ error.message }
				busy={ busy }
				onRetry={ () => run( '/bulk?estimate=1' ) }
			/>
		) : (
			<Loading />
		);
	}

	const active =
		state.run && [ 'running', 'paused' ].includes( state.run.status );

	const start = ( action, scope = 'library' ) =>
		run( '/bulk/start', 'POST', { action, mode, scope } );

	return (
		<>
			{ error && (
				<Callout tone="danger" role="alert">
					<p>{ error.message }</p>
				</Callout>
			) }
			{ state.error && (
				<Callout>
					<p>{ state.error }</p>
				</Callout>
			) }
			{ /* Above everything, since it holds a run that is going as well as one about to start. */ }
			{ state.conflict && (
				<Callout tone="warning" role="status">
					<p>{ state.conflict.message }</p>
				</Callout>
			) }
			<div className="iminify-grid">
				<div className="iminify-col">
					{ state.run && (
						<Run
							state={ state }
							busy={ busy }
							onPause={ () => run( '/bulk/pause', 'POST' ) }
							onResume={ () => run( '/bulk/resume', 'POST' ) }
							onStop={ () => run( '/bulk/stop', 'POST' ) }
							onMode={ ( next ) =>
								run( '/bulk/mode', 'POST', { mode: next } )
							}
							onStartNow={ () =>
								run( '/bulk/start-now', 'POST' ).then(
									( next ) =>
										next &&
										! next.started &&
										setError( {
											message: __(
												"Iminify says your account's images for the day are still used up.",
												'iminify-image-optimizer'
											),
										} )
								)
							}
						/>
					) }
					{ ! active && (
						<Optimize
							state={ state }
							busy={ busy }
							mode={ mode }
							onMode={ setMode }
							onStart={ () => start( 'optimize' ) }
							onRetry={ () => start( 'retry' ) }
						/>
					) }
					{ ! active && state.connected && (
						<Lacking
							state={ state }
							busy={ busy }
							onStart={ start }
						/>
					) }
					{ ! active && state.connected && (
						<AltTexts
							state={ state }
							busy={ busy }
							onStart={ start }
						/>
					) }
					{ ! active && state.connected && state.counts.redo > 0 && (
						<Redo
							state={ state }
							busy={ busy }
							onStart={ () => start( 'redo' ) }
						/>
					) }
					{ state.putback && <PutBack /> }
				</div>
				<div className="iminify-col">
					<Library state={ state } />
					{ ! active && state.counts.images > 0 && (
						<Restore
							state={ state }
							busy={ busy }
							onRestore={ () => start( 'restore' ) }
						/>
					) }
					{ /* A run over the folders keeps their counts in sight, without the presses that start another. */ }
					{ state.folders &&
						( ! active || 'folders' === state.run.scope ) && (
							<OtherFolders
								folders={ state.folders }
								connected={ state.connected }
								busy={ busy }
								going={ active }
								onStart={ ( action ) =>
									start( action, 'folders' )
								}
							/>
						) }
				</div>
			</div>
		</>
	);
}

/**
 * The library's counts as a ring and rows, and what the optimized images saved.
 *
 * @param {Object} props       The component's props.
 * @param {Object} props.state The page's state.
 */
function Library( { state } ) {
	const { counts, numbers, saved } = state;
	const share = counts.images
		? Math.floor( ( counts.optimized / counts.images ) * 100 )
		: 0;
	const labels = {
		optimized: _x(
			'Optimized',
			'images, over a count or as a filter',
			'iminify-image-optimizer'
		),
		not_optimized: _x(
			'Not optimized',
			'images, over a count or as a filter',
			'iminify-image-optimizer'
		),
		waiting: __( 'On their way', 'iminify-image-optimizer' ),
		failed: _x(
			'Failed',
			'images, over a count or as a filter',
			'iminify-image-optimizer'
		),
		skipped: _x(
			'Skipped',
			'images, over a count or as a filter',
			'iminify-image-optimizer'
		),
		restored: _x(
			'Restored',
			'images, over a count or as a filter',
			'iminify-image-optimizer'
		),
		other: _x(
			'Optimized by another plugin',
			'images, over a count or as a filter',
			'iminify-image-optimizer'
		),
	};
	/* The four that always show, then those that only matter once they happen. */
	const rows = Object.keys( labels ).filter(
		( key ) =>
			! [ 'skipped', 'restored', 'other' ].includes( key ) ||
			counts[ key ] > 0
	);

	return (
		<Panel>
			<div className="iminify-panel__head">
				<h2>{ __( 'Your library', 'iminify-image-optimizer' ) }</h2>
				<span className="iminify-label">
					{ sprintf(
						/* translators: %s: how many images the media library has. */
						_n(
							'%s image',
							'%s images',
							counts.images,
							'iminify-image-optimizer'
						),
						numbers.images
					) }
				</span>
			</div>
			{ 0 === counts.images ? (
				<Empty>
					<p>
						{ __(
							'Your media library has no images yet.',
							'iminify-image-optimizer'
						) }
					</p>
				</Empty>
			) : (
				<div className="iminify-library">
					<Ring
						value={ share }
						label={ _x(
							'Optimized',
							'images, over a count or as a filter',
							'iminify-image-optimizer'
						) }
						caption={ __( 'optimized', 'iminify-image-optimizer' ) }
					/>
					<ul className="iminify-rows">
						{ rows.map( ( key ) => (
							<li
								key={ key }
								className={
									'failed' === key && counts.failed > 0
										? 'iminify-rows__item--bad'
										: undefined
								}
							>
								<span
									className={ `iminify-rows__swatch iminify-swatch--${ key }` }
								/>
								<span className="iminify-rows__key">
									{ labels[ key ] }
								</span>
								<span className="iminify-rows__value">
									<Count
										value={ counts[ key ] }
										text={ numbers[ key ] }
									/>
								</span>
							</li>
						) ) }
					</ul>
					{ state.others.length > 0 && (
						<ul className="iminify-others">
							{ state.others.map( ( other ) => (
								<li key={ other.name }>
									{ othersLine( other ) }
								</li>
							) ) }
						</ul>
					) }
					{ saved && (
						<div className="iminify-saved">
							<span className="iminify-label">
								{ __(
									'Saved so far',
									'iminify-image-optimizer'
								) }
							</span>
							<span className="iminify-saved__amount">
								<bdi>{ saved.bytes }</bdi>
							</span>
							<span className="iminify-saved__of">
								{ createInterpolateElement(
									sprintf(
										/* translators: 1: the bytes before, such as "12.4 MB", 2: the share saved, such as "38.2". */
										__(
											'of %1$s, %2$s%% less',
											'iminify-image-optimizer'
										),
										'<before />',
										saved.percent
									),
									{ before: <bdi>{ saved.before }</bdi> }
								) }
							</span>
						</div>
					) }
				</div>
			) }
		</Panel>
	);
}

/**
 * What another plugin optimized, in a sentence: how many images, and how many keep an original.
 *
 * @param {Object} other The plugin's count, as the page's state gives it.
 * @return {string} The sentence.
 */
function othersLine( other ) {
	if ( other.with === other.count ) {
		return sprintf(
			/* translators: 1: another image optimizer's name, 2: how many images it optimized. */
			_n(
				'%1$s optimized %2$s image, with its original kept. Iminify leaves it as it is.',
				'%1$s optimized %2$s images, each with its original kept. Iminify leaves them as they are.',
				other.count,
				'iminify-image-optimizer'
			),
			other.name,
			other.number
		);
	}

	if ( 0 === other.with ) {
		return sprintf(
			/* translators: 1: another image optimizer's name, 2: how many images it optimized. */
			_n(
				'%1$s optimized %2$s image, and kept no original of it. Iminify leaves it as it is.',
				'%1$s optimized %2$s images, and kept no original of them. Iminify leaves them as they are.',
				other.count,
				'iminify-image-optimizer'
			),
			other.name,
			other.number
		);
	}

	return sprintf(
		/* translators: 1: another image optimizer's name, 2: how many images it optimized, 3: how many of them have an original kept. Only ever shown for two images or more. */
		_n(
			'%1$s optimized %2$s image, %3$s of them with an original kept. Iminify leaves them as they are.',
			'%1$s optimized %2$s images, %3$s of them with an original kept. Iminify leaves them as they are.',
			other.count,
			'iminify-image-optimizer'
		),
		other.name,
		other.number,
		other.originals
	);
}

/**
 * Whether a run goes on through the account's images being spent: restoring needs
 * no day, and alt texts have a day of their own.
 *
 * @param {Object} run The run.
 * @return {boolean} Whether it does.
 */
function ignoresDay( run ) {
	return 'restore' === run.action || 'alt_text' === run.action;
}

/**
 * The run's chip: its state in a word or two, with a tone and an icon.
 *
 * @param {Object} run   The run.
 * @param {Object} queue What waits.
 * @return {{ label: string, tone: string, icon: string }} The chip.
 */
function chipFor( run, queue ) {
	if ( 'done' === run.status ) {
		return {
			label: __( 'Finished', 'iminify-image-optimizer' ),
			tone: 'success',
			icon: 'check',
		};
	}

	if ( 'stopped' === run.status ) {
		return {
			label: __( 'Stopped', 'iminify-image-optimizer' ),
			tone: 'neutral',
			icon: 'stop',
		};
	}

	if ( 'paused' === run.status ) {
		return 'disk_full' === run.reason
			? {
					label: __( 'Paused: low disk', 'iminify-image-optimizer' ),
					tone: 'warning',
					icon: 'pause',
				}
			: {
					label: __( 'Paused', 'iminify-image-optimizer' ),
					tone: 'neutral',
					icon: 'pause',
				};
	}

	if ( 'other_optimizer' === run.reason ) {
		return {
			label: __(
				'Waiting for another optimizer',
				'iminify-image-optimizer'
			),
			tone: 'warning',
			icon: 'alert',
		};
	}

	if ( run.stalled ) {
		return {
			label: __( 'Not moving', 'iminify-image-optimizer' ),
			tone: 'warning',
			icon: 'alert',
		};
	}

	if ( queue.next_batch && ! ignoresDay( run ) ) {
		return {
			label: __(
				'Waiting for the next batch',
				'iminify-image-optimizer'
			),
			tone: 'info',
			icon: 'clock',
		};
	}

	if ( run.held && 'alt_text' === run.action ) {
		return {
			label:
				'connection' === run.hold_reason
					? __( 'Waiting for the site', 'iminify-image-optimizer' )
					: __( 'Used up for today', 'iminify-image-optimizer' ),
			tone: 'info',
			icon: 'clock',
		};
	}

	if ( run.held ) {
		return {
			label: __( 'Iminify is busy', 'iminify-image-optimizer' ),
			tone: 'info',
			icon: 'clock',
		};
	}

	if ( 'restore' === run.action ) {
		return {
			label: __( 'Restoring', 'iminify-image-optimizer' ),
			tone: 'accent',
			icon: '',
		};
	}

	return {
		label:
			'page' === run.mode
				? __( 'Running on this page', 'iminify-image-optimizer' )
				: __( 'Running', 'iminify-image-optimizer' ),
		tone: 'accent',
		icon: '',
	};
}

/**
 * What a run does, in a few words, for its heading: what it is doing while it
 * goes, and what it did once it is done.
 *
 * @param {Object} run The run.
 * @return {string} The words.
 */
function runTitle( run ) {
	const done = 'done' === run.status;

	if ( 'folders' === run.scope ) {
		if ( 'restore' === run.action ) {
			return done
				? __( 'Other folders restored', 'iminify-image-optimizer' )
				: __( 'Restoring other folders', 'iminify-image-optimizer' );
		}

		return done
			? __( 'Other folders optimized', 'iminify-image-optimizer' )
			: __( 'Optimizing other folders', 'iminify-image-optimizer' );
	}

	switch ( run.action ) {
		case 'restore':
			return done
				? __( 'Library restored', 'iminify-image-optimizer' )
				: __( 'Restoring', 'iminify-image-optimizer' );
		case 'alt_text':
			return done
				? __( 'Alt text written', 'iminify-image-optimizer' )
				: __( 'Writing alt text', 'iminify-image-optimizer' );
		case 'formats':
			return done
				? __( 'Missing formats made', 'iminify-image-optimizer' )
				: __( 'Making the missing formats', 'iminify-image-optimizer' );
		case 'sizes':
			return done
				? __( 'Missing sizes made', 'iminify-image-optimizer' )
				: __( 'Making the missing sizes', 'iminify-image-optimizer' );
		case 'redo':
			return done
				? __(
						'Optimized again from the originals',
						'iminify-image-optimizer'
					)
				: __(
						'Optimizing again from the originals',
						'iminify-image-optimizer'
					);
		default:
			return __( 'Bulk optimization', 'iminify-image-optimizer' );
	}
}

/**
 * The run: how far it got, why it waits, and its controls.
 *
 * @param {Object}                 props            The component's props.
 * @param {Object}                 props.state      The page's state.
 * @param {boolean}                props.busy       Whether a press is on its way.
 * @param {() => void}             props.onPause    Holds the run.
 * @param {() => void}             props.onResume   Goes on with the run.
 * @param {() => void}             props.onStop     Ends the run.
 * @param {(mode: string) => void} props.onMode     Moves the run to the background or to this page.
 * @param {() => void}             props.onStartNow Asks Iminify whether the day came back, and sends on what waits if it did.
 */
function Run( { state, busy, onPause, onResume, onStop, onMode, onStartNow } ) {
	const { run, queue, links } = state;
	const restore = 'restore' === run.action;
	const active = [ 'running', 'paused' ].includes( run.status );
	const chip = chipFor( run, queue );
	const waitingForDay = Boolean( queue.next_batch ) && ! ignoresDay( run );
	const moving =
		'running' === run.status &&
		! run.stalled &&
		! run.held &&
		! waitingForDay;
	const percent = run.total
		? Math.min( 100, Math.round( ( run.sent / run.total ) * 100 ) )
		: 0;
	/* What the counter says, for screen readers, since the counter itself is drawn for the eye. */
	const told = restore
		? sprintf(
				/* translators: 1: how many images were restored, 2: how many there were to restore. */
				_n(
					'Restored %1$s of %2$s image.',
					'Restored %1$s of %2$s images.',
					run.total,
					'iminify-image-optimizer'
				),
				formatNumber( run.sent ),
				formatNumber( run.total )
			)
		: sprintf(
				/* translators: 1: how many images were sent, 2: how many there were to send. */
				_n(
					'Sent %1$s of %2$s image to Iminify.',
					'Sent %1$s of %2$s images to Iminify.',
					run.total,
					'iminify-image-optimizer'
				),
				formatNumber( run.sent ),
				formatNumber( run.total )
			);
	/* What the counter can't show: what is with Iminify right now, the texts for an alt text run. */
	let withIminify = '';

	if ( 'running' === run.status && 'alt_text' === run.action ) {
		withIminify =
			queue.alt_texts > 0
				? sprintf(
						/* translators: %s: how many alt texts. */
						_n(
							'%s alt text on its way',
							'%s alt texts on their way',
							queue.alt_texts,
							'iminify-image-optimizer'
						),
						formatNumber( queue.alt_texts )
					)
				: '';
	} else if ( 'running' === run.status && ! restore && queue.with > 0 ) {
		/* Only what Iminify holds: an image queued here waits to be sent. */
		withIminify = sprintf(
			/* translators: %s: how many images. */
			_n(
				'%s image with Iminify now',
				'%s images with Iminify now',
				queue.with,
				'iminify-image-optimizer'
			),
			formatNumber( queue.with )
		);
	}

	return (
		<Panel>
			<div className="iminify-panel__head">
				<h2>{ runTitle( run ) }</h2>
				<Chip tone={ chip.tone } icon={ chip.icon } moving={ moving }>
					{ chip.label }
				</Chip>
			</div>
			{ /* A run that found nothing to do has no count to show. */ }
			{ run.total > 0 && (
				<>
					<div className="iminify-count" aria-hidden="true">
						<span className="iminify-count__big">
							<Count value={ run.sent } />
						</span>
						<span className="iminify-count__of">
							/ <Count value={ run.total } />
						</span>
						<span className="iminify-count__what">
							{ restore
								? _n(
										'image restored',
										'images restored',
										run.total,
										'iminify-image-optimizer'
									)
								: _n(
										'image sent to Iminify',
										'images sent to Iminify',
										run.total,
										'iminify-image-optimizer'
									) }
						</span>
					</div>
					<ProgressBar
						value={ percent }
						moving={ moving }
						restore={ restore }
						label={ runTitle( run ) }
					/>
					<div className="iminify-progress__row">
						<span>
							<span className="iminify-sr">{ told }</span>
							{ withIminify }
						</span>
						<span className="iminify-num" aria-hidden="true">
							{ percent }%
						</span>
					</div>
				</>
			) }
			{ restore && run.failed > 0 && (
				<div className="iminify-status-gap">
					<Callout>
						<p>
							{ 'folders' === run.scope
								? sprintf(
										/* translators: %d: how many images. */
										_n(
											"%d image couldn't be restored. Its row under Media, Other Folders says why.",
											"%d images couldn't be restored. Their rows under Media, Other Folders say why.",
											run.failed,
											'iminify-image-optimizer'
										),
										run.failed
									)
								: sprintf(
										/* translators: %d: how many images. */
										_n(
											"%d image couldn't be restored. Its panel in the media library says why.",
											"%d images couldn't be restored. Their panels in the media library say why.",
											run.failed,
											'iminify-image-optimizer'
										),
										run.failed
									) }
						</p>
					</Callout>
				</div>
			) }
			{ run.passed > 0 && (
				<div className="iminify-status-gap">
					<Callout>
						<p>{ passedOver( run ) }</p>
					</Callout>
				</div>
			) }
			<RunStatus run={ run } queue={ queue } />
			{ waitingForDay && 'running' === run.status && links.plans && (
				<NextBatch plans={ links.plans } />
			) }
			{ run.stalled && (
				<Stalled
					run={ run }
					busy={ busy }
					onPageMode={ () => onMode( 'page' ) }
				/>
			) }
			{ active && (
				<div className="iminify-actions">
					{ /* Asks Iminify again, for someone who bought a plan with more images a day while the run waits. */ }
					{ waitingForDay &&
						'running' === run.status &&
						state.connected && (
							<Button
								variant="primary"
								icon="play"
								busy={ busy }
								disabled={ busy }
								onClick={ onStartNow }
							>
								{ __( 'Start now', 'iminify-image-optimizer' ) }
							</Button>
						) }
					{ 'running' === run.status ? (
						<Button
							icon="pause"
							disabled={ busy }
							onClick={ onPause }
						>
							{ __( 'Pause', 'iminify-image-optimizer' ) }
						</Button>
					) : (
						<Button
							variant="primary"
							icon="play"
							disabled={ busy }
							onClick={ onResume }
						>
							{ __( 'Resume', 'iminify-image-optimizer' ) }
						</Button>
					) }
					<Button
						variant="ghost"
						danger
						icon="stop"
						disabled={ busy }
						onClick={ onStop }
					>
						{ __( 'Stop', 'iminify-image-optimizer' ) }
					</Button>
					{ 'page' === run.mode && 'running' === run.status && (
						<Button
							variant="ghost"
							icon="moon"
							disabled={ busy }
							onClick={ () => onMode( 'background' ) }
						>
							{ __(
								'Run it in the background instead',
								'iminify-image-optimizer'
							) }
						</Button>
					) }
				</div>
			) }
		</Panel>
	);
}

/**
 * Where the run stands, in words, with an icon, read out when it changes.
 *
 * @param {Object} props       The component's props.
 * @param {Object} props.run   The run.
 * @param {Object} props.queue What waits.
 */
function RunStatus( { run, queue } ) {
	const [ icon, text ] = runStatus( run, queue );

	return (
		<div className="iminify-status" role="status">
			<Icon name={ icon } />
			<span>{ text }</span>
		</div>
	);
}

/**
 * The run's state in a sentence, and the icon beside it.
 *
 * @param {Object} run   The run.
 * @param {Object} queue What waits.
 * @return {string[]} The icon and the sentence.
 */
function runStatus( run, queue ) {
	if ( 'done' === run.status ) {
		if ( 'restore' === run.action ) {
			return [
				'check',
				__(
					'Finished: the images are back as they were uploaded.',
					'iminify-image-optimizer'
				),
			];
		}

		if ( 'alt_text' === run.action ) {
			return [
				'check',
				__(
					'Finished: each image shows how its alt text came out in the media library.',
					'iminify-image-optimizer'
				),
			];
		}

		return [
			'check',
			0 === run.sent
				? __(
						'Finished: no image needed sending.',
						'iminify-image-optimizer'
					)
				: __(
						'Finished: every image was sent. Each one shows how it came out in the media library.',
						'iminify-image-optimizer'
					),
		];
	}

	if ( 'stopped' === run.status ) {
		return [
			'stop',
			'page' === run.mode
				? __(
						'Stopped. Images already with Iminify finish while this page is open; the rest stay as they are.',
						'iminify-image-optimizer'
					)
				: __(
						'Stopped. Images already with Iminify finish; the rest stay as they are.',
						'iminify-image-optimizer'
					),
		];
	}

	if ( 'paused' === run.status ) {
		if ( 'disk_full' === run.reason ) {
			return [
				'alert',
				__(
					'Paused: the server is low on disk space. Free some up, then resume.',
					'iminify-image-optimizer'
				),
			];
		}

		if ( 'deactivated' === run.reason ) {
			return [
				'alert',
				__(
					'Paused while the plugin was turned off.',
					'iminify-image-optimizer'
				),
			];
		}

		return [
			'pause',
			'page' === run.mode
				? __(
						'Paused. Images already with Iminify finish while this page is open.',
						'iminify-image-optimizer'
					)
				: __(
						'Paused. Images already with Iminify finish.',
						'iminify-image-optimizer'
					),
		];
	}

	if ( 'other_optimizer' === run.reason ) {
		return [
			'alert',
			__(
				'Held while another image optimizer acts on your uploads. The run goes on by itself once it is switched off.',
				'iminify-image-optimizer'
			),
		];
	}

	if ( run.stalled ) {
		return [
			'alert',
			__(
				"The run hasn't moved for a while: this site's scheduled tasks don't seem to run.",
				'iminify-image-optimizer'
			),
		];
	}

	if ( queue.next_batch && ! ignoresDay( run ) ) {
		return [
			'clock',
			sprintf(
				/* translators: %s: the date and time the next batch opens. */
				__(
					"Your account's images for the day are used up. The run goes on by itself when the next batch opens on %s.",
					'iminify-image-optimizer'
				),
				queue.next_batch
			),
		];
	}

	if (
		run.held &&
		'alt_text' === run.action &&
		'connection' === run.hold_reason
	) {
		return [
			'alert',
			__(
				"Held: Iminify isn't accepting this site's key. The run goes on by itself once the connection works.",
				'iminify-image-optimizer'
			),
		];
	}

	if ( run.held && 'alt_text' === run.action ) {
		return [
			'clock',
			sprintf(
				/* translators: %s: the date and time the alt texts come back. */
				__(
					"Your account's AI alt texts for the day are used up. The run goes on by itself at %s.",
					'iminify-image-optimizer'
				),
				run.held
			),
		];
	}

	if ( run.held ) {
		return [
			'clock',
			sprintf(
				/* translators: %s: the date and time the run goes on. */
				__(
					'Iminify is busy with the images already sent. The run sends more at %s.',
					'iminify-image-optimizer'
				),
				run.held
			),
		];
	}

	/* Images the run didn't send fill its window, so its count stands still until they finish: the page says what it waits behind, the count falling as they do. */
	if ( run.ahead > 0 ) {
		return [
			'clock',
			'page' === run.mode
				? sprintf(
						/* translators: %s: how many images. */
						_n(
							'Waiting for %s image already on its way to Iminify. Keep this page open: the run sends its own as it finishes.',
							'Waiting for %s images already on their way to Iminify. Keep this page open: the run sends its own as they finish.',
							run.ahead,
							'iminify-image-optimizer'
						),
						formatNumber( run.ahead )
					)
				: sprintf(
						/* translators: %s: how many images. */
						_n(
							'Waiting for %s image already on its way to Iminify. The run sends its own as it finishes.',
							'Waiting for %s images already on their way to Iminify. The run sends its own as they finish.',
							run.ahead,
							'iminify-image-optimizer'
						),
						formatNumber( run.ahead )
					),
		];
	}

	return 'page' === run.mode
		? [
				'screen',
				__(
					'Keep this page open: the images go out while it is.',
					'iminify-image-optimizer'
				),
			]
		: [
				'moon',
				__(
					'The run goes on in the background, so you can leave this page.',
					'iminify-image-optimizer'
				),
			];
}

/**
 * A background run nothing has moved for a while: the host's cron or loopback
 * requests don't work. What Site Health says, the shell command, and this page.
 *
 * @param {Object}     props            The component's props.
 * @param {Object}     props.run        The run.
 * @param {boolean}    props.busy       Whether a press is on its way.
 * @param {() => void} props.onPageMode Moves the run to this page.
 */
function Stalled( { run, busy, onPageMode } ) {
	return (
		<div className="iminify-status-gap">
			<Callout>
				{ run.loopback && ! run.loopback.ok && (
					<p>
						{ sprintf(
							/* translators: %s: what Site Health's loopback check found. */
							__(
								'Site Health says: %s',
								'iminify-image-optimizer'
							),
							run.loopback.message
						) }
					</p>
				) }
				{ run.loopback && ! run.loopback.ok && (
					<p>
						{ __(
							'If this site asks for a password before it opens, put that user name and password in wp-config.php so its scheduled tasks can reach it:',
							'iminify-image-optimizer'
						) }
					</p>
				) }
				{ run.loopback && ! run.loopback.ok && (
					<CodeCopy command="define( 'IMINIFY_AUTH_USER', 'user' ); define( 'IMINIFY_AUTH_PASSWORD', 'password' );" />
				) }
				<p>
					{ __(
						'Run it while this page is open instead, or carry it on from the shell:',
						'iminify-image-optimizer'
					) }
				</p>
				{ run.commands.map( ( command ) => (
					<CodeCopy key={ command } command={ command } />
				) ) }
				<div>
					<Button
						variant="primary"
						icon="screen"
						disabled={ busy }
						onClick={ onPageMode }
					>
						{ __(
							'Run it while this page is open',
							'iminify-image-optimizer'
						) }
					</Button>
				</div>
			</Callout>
		</div>
	);
}

/**
 * A run waiting for the account's next batch: the plans, without a claim about
 * them, since which plan has more is the service's to say (Max has none above
 * it). Left out while wp-config.php keeps the account out of sight.
 *
 * @param {Object} props       The component's props.
 * @param {string} props.plans The plans' address.
 */
function NextBatch( { plans } ) {
	return (
		<p className="iminify-links iminify-status-gap">
			<ExternalLink href={ plans }>
				{ __( 'Compare the plans', 'iminify-image-optimizer' ) }
			</ExternalLink>
		</p>
	);
}

/**
 * Starting a run: what is left, the service's estimate, the disk the backups
 * need, and how the run goes, which a restore takes too.
 *
 * @param {Object}     props         The component's props.
 * @param {Object}     props.state   The page's state.
 * @param {boolean}    props.busy    Whether a press is on its way.
 * @param {string}     props.mode    How the next run goes.
 * @param {() => void} props.onMode  Picks how it goes.
 * @param {() => void} props.onStart Starts optimizing.
 * @param {() => void} props.onRetry Sends the failed images again.
 */
function Optimize( { state, busy, mode, onMode, onStart, onRetry } ) {
	const { counts, numbers, estimate, disk, links, connected, conflict } =
		state;
	const left = counts.not_optimized;
	const held = busy || ! connected || disk.low || Boolean( conflict );

	return (
		<Panel>
			{ ! connected && (
				<Callout icon="plug">
					<p>
						{ __(
							'Connect this site to Iminify to optimize its images.',
							'iminify-image-optimizer'
						) }{ ' ' }
						<a href={ links.settings }>
							{ __(
								'Go to the settings',
								'iminify-image-optimizer'
							) }
						</a>
					</p>
				</Callout>
			) }
			{ disk.low && (
				<Callout icon="disk">
					<p>
						{ __(
							'The server is low on disk space, so nothing is optimized until some is freed.',
							'iminify-image-optimizer'
						) }
					</p>
				</Callout>
			) }
			<span className="iminify-label">
				{ __( 'Optimize the library', 'iminify-image-optimizer' ) }
			</span>
			{ left > 0 ? (
				<p className="iminify-hero">
					{ createInterpolateElement(
						sprintf(
							/* translators: %s: how many images. */
							_n(
								'%s image is not optimized yet.',
								'%s images are not optimized yet.',
								left,
								'iminify-image-optimizer'
							),
							'<count />'
						),
						{
							count: (
								<Count
									value={ left }
									text={ numbers.not_optimized }
								/>
							),
						}
					) }
				</p>
			) : (
				<Settled counts={ counts } numbers={ numbers } />
			) }
			{ estimate && left > 0 && (
				<Estimate estimate={ estimate } links={ links } />
			) }
			{ disk.backups && left > 0 && (
				<p className="iminify-meta">
					<Icon name="disk" />
					<span>
						{ disk.free
							? sprintf(
									/* translators: 1: the disk space the backups need, such as "120 MB", 2: the free space. */
									__(
										'Their backups need about %1$s of disk space (%2$s free).',
										'iminify-image-optimizer'
									),
									disk.backups,
									disk.free
								)
							: sprintf(
									/* translators: %s: the disk space the backups need, such as "120 MB". */
									__(
										'Their backups need about %s of disk space.',
										'iminify-image-optimizer'
									),
									disk.backups
								) }
					</span>
				</p>
			) }
			{ counts.images > 0 && <Modes mode={ mode } onMode={ onMode } /> }
			{ ( left > 0 || counts.failed > 0 ) && (
				<div className="iminify-actions">
					{ left > 0 && (
						<Button
							variant="primary"
							size="big"
							iconEnd="arrow"
							busy={ busy }
							disabled={ held }
							onClick={ onStart }
						>
							{ __(
								'Optimize the library',
								'iminify-image-optimizer'
							) }
						</Button>
					) }
					{ counts.failed > 0 && (
						<Button
							icon="send"
							disabled={ held }
							onClick={ onRetry }
						>
							{ sprintf(
								/* translators: %s: how many images. */
								_n(
									'Send the %s failed image again',
									'Send the %s failed images again',
									counts.failed,
									'iminify-image-optimizer'
								),
								numbers.failed
							) }
						</Button>
					) }
				</div>
			) }
		</Panel>
	);
}

/**
 * The Optimize panel with nothing left for a run to send: every image optimized
 * or on its way, or else what keeps the rest from it. A run never takes an image
 * someone restored, so those are named with where each is optimized again.
 *
 * @param {Object} props         The component's props.
 * @param {Object} props.counts  The library's counts.
 * @param {Object} props.numbers The same, formatted.
 */
function Settled( { counts, numbers } ) {
	const whole =
		counts.images > 0 &&
		0 === counts.failed &&
		0 === counts.skipped &&
		0 === counts.restored;
	let hero = __( 'Nothing to optimize yet.', 'iminify-image-optimizer' );

	if ( whole ) {
		hero = __(
			'Every image is optimized or on its way.',
			'iminify-image-optimizer'
		);
	} else if ( counts.images > 0 ) {
		hero = __(
			'No image is waiting to be optimized.',
			'iminify-image-optimizer'
		);
	}

	return (
		<>
			<div className="iminify-done">
				<span
					className={ `iminify-done__badge${
						whole ? '' : ' iminify-done__badge--quiet'
					}` }
				>
					<Icon name={ whole ? 'check' : 'image' } />
				</span>
				<p className="iminify-hero">{ hero }</p>
			</div>
			{ counts.restored > 0 && (
				<p className="iminify-text">
					{ sprintf(
						/* translators: %s: how many images. */
						_n(
							'%s image was restored, and stays as it is: a run never takes an image someone put back. Optimize it again from its panel in the media library.',
							'%s images were restored, and stay as they are: a run never takes an image someone put back. Optimize one again from its panel in the media library.',
							counts.restored,
							'iminify-image-optimizer'
						),
						numbers.restored
					) }
				</p>
			) }
		</>
	);
}

/**
 * What the optimized images lack, each with the press that makes it, asked in the
 * page first since each image counts again. A panel only when something is lacking.
 *
 * @param {Object}                   props         The component's props.
 * @param {Object}                   props.state   The page's state.
 * @param {boolean}                  props.busy    Whether a press is on its way.
 * @param {(action: string) => void} props.onStart Starts the run.
 */
function Lacking( { state, busy, onStart } ) {
	const { counts, numbers, disk } = state;

	if ( 0 === counts.missing_formats && 0 === counts.missing_sizes ) {
		return null;
	}

	return (
		<Panel>
			<h2>{ __( 'Missing files', 'iminify-image-optimizer' ) }</h2>
			{ counts.missing_formats > 0 && (
				<LackingRow
					action="formats"
					busy={ busy || disk.low }
					text={ sprintf(
						/* translators: %s: how many images. */
						_n(
							'%s optimized image lacks a format your site asks for now.',
							'%s optimized images lack a format your site asks for now.',
							counts.missing_formats,
							'iminify-image-optimizer'
						),
						numbers.missing_formats
					) }
					label={ __(
						'Make the missing formats',
						'iminify-image-optimizer'
					) }
					onStart={ onStart }
				/>
			) }
			{ counts.missing_sizes > 0 && (
				<LackingRow
					action="sizes"
					busy={ busy || disk.low }
					text={ sprintf(
						/* translators: %s: how many images. */
						_n(
							'%s optimized image may lack a size your site makes now.',
							'%s optimized images may lack a size your site makes now.',
							counts.missing_sizes,
							'iminify-image-optimizer'
						),
						numbers.missing_sizes
					) }
					label={ __(
						'Make the missing sizes',
						'iminify-image-optimizer'
					) }
					onStart={ onStart }
				/>
			) }
		</Panel>
	);
}

/**
 * The images with no alt text, written from a small copy of each. A panel only
 * while the site writes them and some have none.
 *
 * @param {Object}                   props         The component's props.
 * @param {Object}                   props.state   The page's state.
 * @param {boolean}                  props.busy    Whether a press is on its way.
 * @param {(action: string) => void} props.onStart Starts the run.
 */
function AltTexts( { state, busy, onStart } ) {
	const { counts, numbers, alt_text: altText } = state;

	if ( ! altText?.on || 0 === counts.alt_text ) {
		return null;
	}

	return (
		<Panel>
			<h2>{ __( 'Alt text', 'iminify-image-optimizer' ) }</h2>
			<LackingRow
				action="alt_text"
				busy={ busy }
				text={ sprintf(
					/* translators: %s: how many images. */
					_n(
						'%s image has no alt text.',
						'%s images have no alt text.',
						counts.alt_text,
						'iminify-image-optimizer'
					),
					numbers.alt_text
				) }
				label={ __(
					'Write alt text with AI',
					'iminify-image-optimizer'
				) }
				question={ __(
					'Send a small copy of each of these images to write its alt text? Each counts as one of your AI alt texts for the day, and an alt text someone wrote is never replaced.',
					'iminify-image-optimizer'
				) }
				onStart={ onStart }
			/>
			{ null !== altText.remaining && (
				<p className="iminify-text">
					{ sprintf(
						/* translators: %s: how many AI alt texts are left today. */
						_n(
							'%s AI alt text left today.',
							'%s AI alt texts left today.',
							altText.left,
							'iminify-image-optimizer'
						),
						altText.remaining
					) }
				</p>
			) }
		</Panel>
	);
}

/**
 * One thing the optimized images lack.
 *
 * @param {Object}                   props            The component's props.
 * @param {string}                   props.action     The run that makes it.
 * @param {boolean}                  props.busy       Whether the press is off.
 * @param {string}                   props.text       What is lacking.
 * @param {string}                   props.label      The press's words.
 * @param {string}                   [props.question] What to ask first, in place of the question about sending images again.
 * @param {(action: string) => void} props.onStart    Starts the run.
 */
function LackingRow( { action, busy, text, label, question, onStart } ) {
	const { asking, open, close, opener } = useAsk();

	return (
		<>
			<p className="iminify-text">{ text }</p>
			{ asking ? (
				<Confirm
					question={
						question ??
						__(
							'Send these images again to make what they lack? Each counts as one more image, and keeps its other files unless Iminify makes them smaller.',
							'iminify-image-optimizer'
						)
					}
					yes={ label }
					busy={ busy }
					onYes={ () => {
						close();
						onStart( action );
					} }
					onNo={ close }
				/>
			) : (
				<div className="iminify-actions">
					<Button
						ref={ opener }
						icon="send"
						disabled={ busy }
						onClick={ open }
					>
						{ label }
					</Button>
				</div>
			) }
		</>
	);
}

/**
 * What a run says of the images it passed over, by its action.
 *
 * @param {Object} run The run.
 * @return {string} The sentence.
 */
function passedOver( run ) {
	if ( 'restore' === run.action ) {
		return sprintf(
			/* translators: %s: how many images. */
			_n(
				'%s image was left as it is: another plugin converted it to WebP or AVIF, and only that plugin can put its original back.',
				'%s images were left as they are: other plugins converted them to WebP or AVIF, and only those plugins can put their originals back.',
				run.passed,
				'iminify-image-optimizer'
			),
			formatNumber( run.passed )
		);
	}

	if ( 'alt_text' === run.action ) {
		return sprintf(
			/* translators: %s: how many images. */
			_n(
				'%s image was left as it is: it shares its files with another attachment, or has alt text by now.',
				'%s images were left as they are: they share their files with another attachment, or have alt text by now.',
				run.passed,
				'iminify-image-optimizer'
			),
			formatNumber( run.passed )
		);
	}

	if ( 'redo' === run.action ) {
		return sprintf(
			/* translators: %s: how many images. */
			_n(
				'%s image was left as the other plugin made it: its original is gone, too large to send, or only that plugin can put it back. Its panel in the media library says which.',
				'%s images were left as the other plugins made them: their originals are gone, too large to send, or only those plugins can put them back. Their panels in the media library say which.',
				run.passed,
				'iminify-image-optimizer'
			),
			formatNumber( run.passed )
		);
	}

	return sprintf(
		/* translators: %s: how many images. */
		_n(
			'%s image has no original to go from, or changed since it was optimized, so nothing was made for it.',
			'%s images have no original to go from, or changed since they were optimized, so nothing was made for them.',
			run.passed,
			'iminify-image-optimizer'
		),
		formatNumber( run.passed )
	);
}

/**
 * The images other plugins optimized that kept their originals, optimized again
 * from them: each original goes back first (one converted to WebP or AVIF is
 * made again in that format instead), and each image counts again, so the page
 * asks first. A panel only when there are some.
 *
 * @param {Object}     props         The component's props.
 * @param {Object}     props.state   The page's state.
 * @param {boolean}    props.busy    Whether a press is on its way.
 * @param {() => void} props.onStart Starts the run.
 */
function Redo( { state, busy, onStart } ) {
	const { counts, numbers, disk, links, conflict } = state;
	const estimate = state.redo_estimate;
	const { asking, open, close, opener } = useAsk();
	const label = __(
		'Optimize them again from their originals',
		'iminify-image-optimizer'
	);

	return (
		<Panel>
			<h2>
				{ _x(
					'Optimized by another plugin',
					'images, over a count or as a filter',
					'iminify-image-optimizer'
				) }
			</h2>
			<p className="iminify-text">
				{ sprintf(
					/* translators: %s: how many images. */
					_n(
						'%s image another plugin optimized kept its original. Iminify can optimize it again from that original and keep its own backup of it. The original goes back first, unless the image was converted to WebP or AVIF: then its files are made again in that format, under the same names.',
						'%s images other plugins optimized kept their originals. Iminify can optimize them again from those originals and keep its own backup of each. Each original goes back first, unless the image was converted to WebP or AVIF: then its files are made again in that format, under the same names.',
						counts.redo,
						'iminify-image-optimizer'
					),
					numbers.redo
				) }
			</p>
			{ estimate && <Estimate estimate={ estimate } links={ links } /> }
			{ asking ? (
				<Confirm
					question={ __(
						'Optimize these images again from their originals? Each counts as one more image, and one whose original only its plugin can put back is left as it is.',
						'iminify-image-optimizer'
					) }
					yes={ label }
					busy={ busy }
					onYes={ () => {
						close();
						onStart();
					} }
					onNo={ close }
				/>
			) : (
				<div className="iminify-actions">
					<Button
						ref={ opener }
						icon="send"
						disabled={ busy || disk.low || Boolean( conflict ) }
						onClick={ open }
					>
						{ label }
					</Button>
				</div>
			) }
		</Panel>
	);
}

/**
 * What LiteSpeed Cache, active, does to the images whenever WordPress makes their
 * sizes again, and what stops it.
 */
function PutBack() {
	return (
		<Callout>
			<p>
				{ __(
					'LiteSpeed Cache is active. Whenever WordPress makes an image\'s sizes again (Regenerate Thumbnails, or replacing an image), it deletes the WebP and AVIF copies beside it and puts back the old files it kept of an image it optimized, so Iminify reads that image as changed. "Remove Original Image Backups", under LiteSpeed Cache, Image Optimization, stops it putting old files back.',
					'iminify-image-optimizer'
				) }
			</p>
		</Callout>
	);
}

/**
 * How a run goes: in the background, or driven by this page.
 *
 * @param {Object}                 props        The component's props.
 * @param {string}                 props.mode   The choice.
 * @param {(mode: string) => void} props.onMode Picks one.
 */
function Modes( { mode, onMode } ) {
	const modes = [
		{
			value: 'background',
			icon: 'moon',
			title: __( 'In the background', 'iminify-image-optimizer' ),
			about: __(
				'So you can leave this page.',
				'iminify-image-optimizer'
			),
		},
		{
			value: 'page',
			icon: 'screen',
			title: __( 'While this page is open', 'iminify-image-optimizer' ),
			about: __(
				"For a host whose scheduled tasks don't run.",
				'iminify-image-optimizer'
			),
		},
	];

	return (
		<Choices
			legend={ __( 'Run it', 'iminify-image-optimizer' ) }
			value={ mode }
			options={ modes }
			onChange={ onMode }
		/>
	);
}

/**
 * How long the images not optimized take on the account's plan, and on the
 * plans that would take fewer days, as a bar each.
 *
 * @param {Object} props          The component's props.
 * @param {Object} props.estimate The service's estimate.
 * @param {Object} props.links    The page's links.
 */
function Estimate( { estimate, links } ) {
	const rows = [
		{
			who: __( 'Your plan', 'iminify-image-optimizer' ),
			days: estimate.days,
			faster: false,
		},
		...estimate.faster.map( ( plan ) => ( {
			who: plan.plan,
			days: plan.days,
			faster: true,
		} ) ),
	];
	const longest = Math.max( 1, ...rows.map( ( row ) => row.days ) );

	return (
		<div className="iminify-est">
			{ rows.map( ( row ) => (
				<div
					key={ row.who }
					className={ `iminify-est__row${
						row.faster ? ' iminify-est__row--faster' : ''
					}` }
				>
					<span className="iminify-est__who">{ row.who }</span>
					<span className="iminify-est__track" aria-hidden="true">
						<i
							style={ {
								width: `${ Math.max(
									4,
									( Math.max( 1, row.days ) / longest ) * 100
								) }%`,
							} }
						/>
					</span>
					<span className="iminify-est__val">
						{ row.days <= 1
							? __( 'all today', 'iminify-image-optimizer' )
							: sprintf(
									/* translators: %d: how many days. */
									_n(
										'about %d day',
										'about %d days',
										row.days,
										'iminify-image-optimizer'
									),
									row.days
								) }
					</span>
				</div>
			) ) }
			<div className="iminify-est__note">
				<span>
					{ estimate.days <= 1
						? __(
								"Your plan's daily images cover them all today.",
								'iminify-image-optimizer'
							)
						: __(
								'The run goes on by itself each day.',
								'iminify-image-optimizer'
							) }
				</span>
				{ links.plans && estimate.faster.length > 0 && (
					<a href={ links.plans } target="_blank" rel="noreferrer">
						{ __( 'See the plans', 'iminify-image-optimizer' ) }
						<Icon name="arrow" flip />
					</a>
				) }
			</div>
		</div>
	);
}

/**
 * The images in other folders, the theme's and any chosen in wp-content: what
 * they hold, and the runs that optimize or restore them all, which go through
 * this page's run like the library's. The folders are chosen on their own page.
 *
 * @param {Object}                   props           The component's props.
 * @param {Object}                   props.folders   What the page's state says of them.
 * @param {boolean}                  props.connected Whether the site is connected.
 * @param {boolean}                  props.busy      Whether a press is on its way.
 * @param {boolean}                  props.going     Whether a run over them is going, which leaves only their counts.
 * @param {(action: string) => void} props.onStart   Starts a run over them.
 */
function OtherFolders( { folders, connected, busy, going, onStart } ) {
	const { asking, open, close, opener } = useAsk();
	const { counts, numbers, listed, scanning, link } = folders;

	return (
		<Panel>
			<PanelTitle icon="folder">
				{ __( 'Other folders', 'iminify-image-optimizer' ) }
			</PanelTitle>
			{ 0 === listed.length ? (
				<p className="iminify-text">
					{ __(
						'Optimize the images in your theme and other folders outside the media library, where they are, with a backup of each.',
						'iminify-image-optimizer'
					) }
				</p>
			) : (
				<p className="iminify-text">
					{ sprintf(
						/* translators: 1: how many images the folders hold, 2: how many are optimized, 3: how many aren't yet. */
						_n(
							'%1$s image in your folders: %2$s optimized, %3$s not yet.',
							'%1$s images in your folders: %2$s optimized, %3$s not yet.',
							counts.files,
							'iminify-image-optimizer'
						),
						numbers.files,
						numbers.optimized,
						numbers.not_optimized
					) }
				</p>
			) }
			{ scanning && (
				<p className="iminify-text">
					{ __(
						'Iminify is still looking through them.',
						'iminify-image-optimizer'
					) }
				</p>
			) }
			{ asking && ! going && (
				<Confirm
					question={ __(
						'Put every optimized image in your folders back as it was? Their WebP and AVIF copies are deleted; the backups stay.',
						'iminify-image-optimizer'
					) }
					yes={ __( 'Restore all', 'iminify-image-optimizer' ) }
					danger
					busy={ busy }
					onYes={ () => {
						close();
						onStart( 'restore' );
					} }
					onNo={ close }
				/>
			) }
			{ going && (
				<div className="iminify-actions">
					<a className="iminify-btn iminify-btn--ghost" href={ link }>
						{ __( 'See the images', 'iminify-image-optimizer' ) }
						<Icon name="arrow" flip />
					</a>
				</div>
			) }
			{ ! asking && ! going && (
				<div className="iminify-actions">
					{ connected && counts.not_optimized > 0 && (
						<Button
							variant="primary"
							icon="send"
							disabled={ busy || scanning }
							onClick={ () => onStart( 'optimize' ) }
						>
							{ __( 'Optimize them', 'iminify-image-optimizer' ) }
						</Button>
					) }
					{ connected && counts.failed > 0 && (
						<Button
							disabled={ busy || scanning }
							onClick={ () => onStart( 'retry' ) }
						>
							{ __(
								'Send the failed again',
								'iminify-image-optimizer'
							) }
						</Button>
					) }
					{ counts.optimized > 0 && (
						<Button
							ref={ opener }
							icon="restore"
							disabled={ busy }
							onClick={ open }
						>
							{ __( 'Restore all', 'iminify-image-optimizer' ) }
						</Button>
					) }
					<a className="iminify-btn iminify-btn--ghost" href={ link }>
						{ 0 === listed.length
							? __( 'Choose folders', 'iminify-image-optimizer' )
							: __(
									'See the images',
									'iminify-image-optimizer'
								) }
						<Icon name="arrow" flip />
					</a>
				</div>
			) }
		</Panel>
	);
}

/**
 * Restoring every optimized image, which works disconnected and on any plan,
 * asked in the page before it starts.
 *
 * @param {Object}     props           The component's props.
 * @param {Object}     props.state     The page's state.
 * @param {boolean}    props.busy      Whether a press is on its way.
 * @param {() => void} props.onRestore Starts restoring.
 */
function Restore( { state, busy, onRestore } ) {
	const { asking, open, close, opener } = useAsk();

	return (
		<Panel>
			<h2>{ __( 'Restore the library', 'iminify-image-optimizer' ) }</h2>
			<p className="iminify-text">
				{ __(
					'Put every optimized image back as it was uploaded, from its backup, with its sizes made again by WordPress. Do this before removing the plugin if you want your originals back in place. An image another plugin converted to WebP or AVIF stays as it is, since only that plugin can put its original back.',
					'iminify-image-optimizer'
				) }
			</p>
			{ asking ? (
				<Confirm
					question={ __(
						'Put every optimized image back as it was uploaded? Their WebP and AVIF copies are deleted; the backups stay.',
						'iminify-image-optimizer'
					) }
					yes={ __( 'Restore all', 'iminify-image-optimizer' ) }
					danger
					busy={ busy }
					onYes={ () => {
						close();
						onRestore();
					} }
					onNo={ close }
				/>
			) : (
				<div className="iminify-actions">
					<Button
						ref={ opener }
						icon="restore"
						disabled={ busy || 0 === state.counts.optimized }
						onClick={ open }
					>
						{ __( 'Restore all', 'iminify-image-optimizer' ) }
					</Button>
				</div>
			) }
		</Panel>
	);
}
