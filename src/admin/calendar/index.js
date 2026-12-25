/**
 * Calendar: every variant with a date (scheduled, or sent) on its day, from REST (/calendar?start&end), with
 * FullCalendar. Times are the site's (Settings, General, Timezone) whatever the browser's; the week starts on the
 * site's first day; month and day names follow the person's language. Each event is coloured by its project and also
 * says the project, the account and the status in words, so the colour is never the only sign. Clicking an event opens
 * it in the composer.
 */
import apiFetch from '@wordpress/api-fetch';
import { Button, Spinner } from '@wordpress/components';
import {
	createRoot,
	useCallback,
	useEffect,
	useState,
} from '@wordpress/element';
import { __, _n, isRTL, sprintf } from '@wordpress/i18n';
import FullCalendar from '@fullcalendar/react';
import dayGridPlugin from '@fullcalendar/react/daygrid';
import timeGridPlugin from '@fullcalendar/react/timegrid';
import listPlugin from '@fullcalendar/react/list';
import classicThemePlugin from '@fullcalendar/react/themes/classic';

import '@fullcalendar/react/skeleton.css';
import '@fullcalendar/react/themes/classic/theme.css';
import '@fullcalendar/react/themes/classic/palette.css';
import {
	API,
	CONFIG,
	DEFAULT_COLOR,
	contrastColor,
	useNotice,
} from '../variants/shared';
import './screen.scss';

const URLS = CONFIG.urls || {};

/** FullCalendar's words, in the person's language (its own locale files are not loaded). */
const TEXTS = {
	todayText: __( 'Today', 'flaghoist-outbound' ),
	prevText: __( 'Previous', 'flaghoist-outbound' ),
	nextText: __( 'Next', 'flaghoist-outbound' ),
	monthText: __( 'Month', 'flaghoist-outbound' ),
	weekTextLong: __( 'Week', 'flaghoist-outbound' ),
	/* translators: Short for "week", in week numbers. */
	weekTextShort: __( 'Wk', 'flaghoist-outbound' ),
	dayText: __( 'Day', 'flaghoist-outbound' ),
	listText: __( 'List', 'flaghoist-outbound' ),
	allDayText: __( 'All day', 'flaghoist-outbound' ),
	noEventsText: __(
		'Nothing scheduled or sent in this period.',
		'flaghoist-outbound'
	),
	/* translators: $0: a period (month, week, day), as the calendar names it. Keep $0 as it is. */
	prevHint: __( 'Previous $0', 'flaghoist-outbound' ),
	/* translators: $0: a period (month, week, day), as the calendar names it. Keep $0 as it is. */
	nextHint: __( 'Next $0', 'flaghoist-outbound' ),
	// The button's spoken name holds its visible word (WCAG 2.5.3, label in name).
	todayHint: __( 'Today', 'flaghoist-outbound' ),
	/* translators: $0: a view's name (Month, Week, List). Keep $0 as it is. */
	viewHint: __( '$0 view', 'flaghoist-outbound' ),
	viewChangeHint: __( 'Change view', 'flaghoist-outbound' ),
	closeHint: __( 'Close', 'flaghoist-outbound' ),
	eventsHint: __( 'Posts', 'flaghoist-outbound' ),
	moreLinkText: ( count ) =>
		sprintf(
			/* translators: %d: number of posts not shown on a day. */
			_n( '+%d more', '+%d more', count, 'flaghoist-outbound' ),
			count
		),
	moreLinkHint: ( count ) =>
		sprintf(
			/* translators: %d: number of posts not shown on a day. */
			_n(
				'Show %d more post',
				'Show %d more posts',
				count,
				'flaghoist-outbound'
			),
			count
		),
};

/**
 * A variant as a calendar event.
 *
 * @param {Object} item Variant (Rest_Variants::item()).
 * @return {Object} FullCalendar event.
 */
function toEvent( item ) {
	const color = item.project_color || DEFAULT_COLOR;
	return {
		id: String( item.id ),
		title: sprintf(
			/* translators: 1: project name, 2: account name, 3: status (Scheduled, Sent...), 4: the text, shortened. */
			__( '%1$s, %2$s (%3$s): %4$s', 'flaghoist-outbound' ),
			item.project || __( 'No project', 'flaghoist-outbound' ),
			item.account,
			item.status_label,
			item.text
		),
		start: item.date,
		url: item.edit_url,
		color,
		contrastColor: contrastColor( color ),
		extendedProps: { status: item.status, sent: item.sent },
	};
}

/**
 * The projects and their colours, in words too.
 *
 * @param {Object} props
 * @param {Array}  props.projects [ { value, label, color } ].
 */
function Legend( { projects } ) {
	if ( ! projects.length ) {
		return null;
	}
	return (
		<ul
			className="flaghoist-outbound-legend"
			aria-label={ __( 'Projects', 'flaghoist-outbound' ) }
		>
			{ projects.map( ( project ) => (
				<li
					key={ project.value }
					className="flaghoist-outbound-project"
				>
					<span
						className="flaghoist-outbound-swatch"
						style={ {
							backgroundColor: project.color || DEFAULT_COLOR,
						} }
						aria-hidden="true"
					/>
					{ project.label }
				</li>
			) ) }
		</ul>
	);
}

function App() {
	const [ setup, setSetup ] = useState( null );
	const [ loading, setLoading ] = useState( false );
	const [ notice, notify ] = useNotice();

	useEffect( () => {
		apiFetch( { path: `${ API }/variants/filters` } )
			.then( setSetup )
			.catch( ( error ) => {
				setSetup( { projects: [], start_of_week: 0 } );
				notify( 'error', error.message );
			} );
	}, [ notify ] );

	const events = useCallback(
		async ( info ) => {
			const params = new URLSearchParams( {
				start: info.startStr,
				end: info.endStr,
			} );
			try {
				const items = await apiFetch( {
					path: `${ API }/calendar?${ params.toString() }`,
				} );
				return items.map( toEvent );
			} catch ( error ) {
				notify( 'error', error.message );
				return [];
			}
		},
		[ notify ]
	);

	if ( ! setup ) {
		return <Spinner />;
	}

	return (
		<div className="flaghoist-outbound-calendar">
			{ notice }
			<p className="flaghoist-outbound-intro">
				{ __(
					'Every variant with a date: when it is scheduled, or when it was sent. Times are the site’s time. Click one to open it in the composer.',
					'flaghoist-outbound'
				) }
			</p>
			<div className="flaghoist-outbound-buttons is-start">
				{ URLS.composer && (
					<Button
						__next40pxDefaultSize
						variant="primary"
						href={ URLS.composer }
					>
						{ __( 'Write a post', 'flaghoist-outbound' ) }
					</Button>
				) }
				{ loading && <Spinner /> }
			</div>
			<Legend projects={ setup.projects || [] } />
			<FullCalendar
				plugins={ [
					dayGridPlugin,
					timeGridPlugin,
					listPlugin,
					classicThemePlugin,
				] }
				initialView="dayGridMonth"
				headerToolbar={ {
					start: 'prev,next today',
					center: 'title',
					end: 'dayGridMonth,timeGridWeek,listWeek',
				} }
				timeZone={ CONFIG.timezone || 'UTC' }
				locale={ setup.locale || document.documentElement.lang || 'en' }
				firstDay={ Number( setup.start_of_week ) || 0 }
				direction={ isRTL() ? 'rtl' : 'ltr' }
				height="auto"
				dayMaxEvents={ 4 }
				// Other months' dates stay empty: the theme greys them below readable contrast.
				showNonCurrentDates={ false }
				headingLevel={ 2 }
				events={ events }
				loading={ setLoading }
				{ ...TEXTS }
			/>
		</div>
	);
}

const root = document.getElementById( 'flaghoist-outbound-calendar' );
if ( root ) {
	createRoot( root ).render( <App /> );
}
