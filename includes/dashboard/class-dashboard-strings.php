<?php
/**
 * Script data for the dashboard screen
 *
 * Everything the browser needs besides the markup: the cached state of the active
 * dashboard, the picker's groups, and the translated strings of the tile renderers
 * and the builder. Kept apart from Admin so the page view stays about markup.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Admin\Dashboard_Data;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Localized data for specfluxMacTilesConfig and specfluxMacBuilder.
 */
class Dashboard_Strings {

	/**
	 * Configuration of the tile renderer module (admin/js/tiles.js).
	 *
	 * @return array
	 */
	public static function tiles_config() {
		return array(
			'locale' => function_exists( 'get_user_locale' ) ? str_replace( '_', '-', get_user_locale() ) : 'en-US',
			'basis'  => array(
				'ga4_ecommerce_events' => __( 'Google Analytics 4 ecommerce events', 'specflux-marketing-analytics-chat' ),
				'sessions_to_orders'   => __( 'sessions and paid orders', 'specflux-marketing-analytics-chat' ),
				'orders_only'          => __( 'paid orders only', 'specflux-marketing-analytics-chat' ),
			),
			'i18n'   => array(
				'showTable'    => __( 'Show as table', 'specflux-marketing-analytics-chat' ),
				'showChart'    => __( 'Show as chart', 'specflux-marketing-analytics-chat' ),
				'retry'        => __( 'Retry', 'specflux-marketing-analytics-chat' ),
				'connect'      => __( 'Connect', 'specflux-marketing-analytics-chat' ),
				'loading'      => __( 'Loading', 'specflux-marketing-analytics-chat' ),
				'notReported'  => __( 'Not reported', 'specflux-marketing-analytics-chat' ),
				'previous'     => __( 'Previous period', 'specflux-marketing-analytics-chat' ),
				'thisPeriod'   => __( 'This period', 'specflux-marketing-analytics-chat' ),
				'up'           => __( 'up', 'specflux-marketing-analytics-chat' ),
				'down'         => __( 'down', 'specflux-marketing-analytics-chat' ),
				'vsPrevious'   => __( 'compared with the previous period', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: rows shown, 2: total rows. */
				'showing'      => __( 'Showing %1$s of %2$s rows', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: number of points, 2: first date, 3: last date, 4: latest value, 5: highest value and its date, 6: lowest value and its date. */
				'trendSummary' => __( 'Line chart, %1$s points from %2$s to %3$s. Latest %4$s, highest %5$s, lowest %6$s.', 'specflux-marketing-analytics-chat' ),
				'trendCompared' => __( ' A dashed line shows the previous period.', 'specflux-marketing-analytics-chat' ),
				/* translators: %s: number of marked points on a chart. */
				'markersSummary' => __( ' %s points on the line are marked.', 'specflux-marketing-analytics-chat' ),
				'markerKey'    => __( 'Anomaly', 'specflux-marketing-analytics-chat' ),
				'markerColumn' => __( 'Marker', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: date, 2: what happened, for example "Drop in sessions", 3: severity (low, medium, high or critical). */
				'markerTitle'  => __( '%1$s: %2$s (%3$s severity)', 'specflux-marketing-analytics-chat' ),
				'markersListLabel' => __( 'Marked points', 'specflux-marketing-analytics-chat' ),
				'severity_low' => __( 'low', 'specflux-marketing-analytics-chat' ),
				'severity_medium' => __( 'medium', 'specflux-marketing-analytics-chat' ),
				'severity_high' => __( 'high', 'specflux-marketing-analytics-chat' ),
				'severity_critical' => __( 'critical', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: number of bars, 2: the largest bars with their values. */
				'barSummary'   => __( 'Bar chart with %1$s bars. Largest: %2$s.', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: number of stages, 2: the stages with their values. */
				'funnelSummary' => __( 'Funnel with %1$s stages: %2$s.', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: number of points, 2: first date, 3: last date. */
				'sparkSummary' => __( 'Trend over %1$s points, from %2$s to %3$s.', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: stage name, 2: its count, 3: the share of the previous stage. */
				'stage'        => __( '%1$s %2$s (%3$s of the previous stage)', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: stage name, 2: its count. */
				'stageFirst'   => __( '%1$s %2$s', 'specflux-marketing-analytics-chat' ),
				/* translators: %s: what the funnel counts, for example "paid orders only". */
				'basis'        => __( 'Counts: %s', 'specflux-marketing-analytics-chat' ),
				'date'         => __( 'Date', 'specflux-marketing-analytics-chat' ),
				'value'        => __( 'Value', 'specflux-marketing-analytics-chat' ),
				'label'        => __( 'Label', 'specflux-marketing-analytics-chat' ),
				'stageCol'     => __( 'Stage', 'specflux-marketing-analytics-chat' ),
				'rate'         => __( 'Rate from previous stage', 'specflux-marketing-analytics-chat' ),
				'chartTable'   => __( 'Chart data', 'specflux-marketing-analytics-chat' ),
				/* translators: %s: the tile's name. */
				'tableLabel'   => __( '%s, table (scrolls sideways)', 'specflux-marketing-analytics-chat' ),
				'tableLabelPlain' => __( 'Table (scrolls sideways)', 'specflux-marketing-analytics-chat' ),
				/* translators: %s: share of the target reached, for example "72%". */
				'goalOfTarget' => __( '%s of target', 'specflux-marketing-analytics-chat' ),
				/* translators: %s: the target figure. */
				'goalTarget'   => __( 'Target %s', 'specflux-marketing-analytics-chat' ),
				'goalLower'    => __( 'Lower is better.', 'specflux-marketing-analytics-chat' ),
				/* translators: 1: figure expected by now, 2: days passed, 3: days in the period. Keep the formula in brackets. */
				'goalPace'     => __( 'Pace so far: %1$s expected by day %2$s of %3$s (target × %2$s ÷ %3$s).', 'specflux-marketing-analytics-chat' ),
				'goalMet'      => __( 'Target met', 'specflux-marketing-analytics-chat' ),
				'goalAhead'    => __( 'Ahead of pace', 'specflux-marketing-analytics-chat' ),
				'goalNear'     => __( 'Close to target', 'specflux-marketing-analytics-chat' ),
				'goalNearPace' => __( 'Just behind pace', 'specflux-marketing-analytics-chat' ),
				'goalBehind'   => __( 'Behind pace', 'specflux-marketing-analytics-chat' ),
				'goalMissed'   => __( 'Target missed', 'specflux-marketing-analytics-chat' ),
				'goalOver'     => __( 'Over target', 'specflux-marketing-analytics-chat' ),
				/* translators: %s: the target figure. */
				'goalAria'     => __( 'Progress toward the target: %s', 'specflux-marketing-analytics-chat' ),
				'more'         => __( 'More', 'specflux-marketing-analytics-chat' ),
				'less'         => __( 'Less', 'specflux-marketing-analytics-chat' ),
			),
		);
	}

	/**
	 * Data for the builder (specfluxMacBuilder).
	 *
	 * @param array $ctx Dashboard_Page::context().
	 * @return array
	 */
	public static function builder_data( array $ctx ) {
		return array(
			'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
			'nonce'       => wp_create_nonce( Dashboard_Ajax::NONCE_ACTION ),
			'dashboardUrl' => admin_url( 'admin.php?page=specflux-mac' ),
			'connectUrl'  => Dashboard_Data::connections_url(),
			'dashboardId' => $ctx['active'],
			'title'       => $ctx['title'],
			'layout'      => Dashboard_Layout::for_json( $ctx['layout'] ),
			'tiles'       => $ctx['tiles'],
			'state'       => (object) $ctx['state'],
			'picker'      => $ctx['empty'] ? array() : Tile_Picker::groups(),
			'ranges'      => Dashboard_Range::labels(),
			'i18n'        => self::builder_i18n(),
		);
	}

	/**
	 * Strings of the builder.
	 *
	 * @return array
	 */
	private static function builder_i18n() {
		return array(
			'genericError'    => __( 'Something went wrong. Reload the page and try again.', 'specflux-marketing-analytics-chat' ),
			'networkError'    => __( 'The request did not go through. Check your connection and try again.', 'specflux-marketing-analytics-chat' ),
			'nameCreateTitle' => __( 'Name your new dashboard', 'specflux-marketing-analytics-chat' ),
			'nameRenameTitle' => __( 'Rename this dashboard', 'specflux-marketing-analytics-chat' ),
			'nameExample'     => __( 'For example: Traffic and sales', 'specflux-marketing-analytics-chat' ),
			'drag'            => __( 'Drag to reorder', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'refreshAria'     => __( 'Refresh %s', 'specflux-marketing-analytics-chat' ),
			'refresh'         => __( 'Refresh', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'askAria'         => __( 'Ask the AI Assistant about %s', 'specflux-marketing-analytics-chat' ),
			'ask'             => __( 'Ask about this tile', 'specflux-marketing-analytics-chat' ),
			'asking'          => __( 'Opening the AI Assistant…', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'moveUpAria'      => __( 'Move %s up', 'specflux-marketing-analytics-chat' ),
			'moveUp'          => __( 'Move up', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'moveDownAria'    => __( 'Move %s down', 'specflux-marketing-analytics-chat' ),
			'moveDown'        => __( 'Move down', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'sizeAria'        => __( 'Size of %s', 'specflux-marketing-analytics-chat' ),
			'sizeS'           => __( 'Small', 'specflux-marketing-analytics-chat' ),
			'sizeM'           => __( 'Medium', 'specflux-marketing-analytics-chat' ),
			'sizeL'           => __( 'Large', 'specflux-marketing-analytics-chat' ),
			'size'            => __( 'Size', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'tileRangeAria'   => __( 'Date range for %s', 'specflux-marketing-analytics-chat' ),
			'rangeInherit'    => __( 'Dashboard date range', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'tileCompareAria' => __( 'Comparison for %s', 'specflux-marketing-analytics-chat' ),
			'compareInherit'  => __( 'Dashboard comparison', 'specflux-marketing-analytics-chat' ),
			'compareOn'       => __( 'Compare', 'specflux-marketing-analytics-chat' ),
			'compareOff'      => __( 'Do not compare', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'removeAria'      => __( 'Remove %s', 'specflux-marketing-analytics-chat' ),
			'remove'          => __( 'Remove', 'specflux-marketing-analytics-chat' ),
			'target'          => __( 'Target', 'specflux-marketing-analytics-chat' ),
			'targetEdit'      => __( 'Edit target', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'targetAria'      => __( 'Set a target for %s', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'targetFor'       => __( 'For “%s”.', 'specflux-marketing-analytics-chat' ),
			'targetInvalid'   => __( 'Enter a number above zero.', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'targetSaved'     => __( 'Target saved for %s', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'targetRemoved'   => __( 'Target removed from %s', 'specflux-marketing-analytics-chat' ),
			'formulaEdit'     => __( 'Edit formula', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'formulaEditAria' => __( 'Edit the formula of %s', 'specflux-marketing-analytics-chat' ),
			'formulaAddTitle' => __( 'Add a formula tile', 'specflux-marketing-analytics-chat' ),
			'formulaEditTitle' => __( 'Edit formula tile', 'specflux-marketing-analytics-chat' ),
			'formulaPick'     => __( 'Choose a tile', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: the letter of a formula input, for example A. */
			'formulaInputAria' => __( 'Tile for input %s', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: the letter of a formula input, for example A. */
			'formulaDropAria' => __( 'Remove input %s', 'specflux-marketing-analytics-chat' ),
			'formulaChecking' => __( 'Checking…', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'formulaAdded'    => __( '%s added', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'formulaUpdated'  => __( '%s updated', 'specflux-marketing-analytics-chat' ),
			'loading'         => __( 'Loading…', 'specflux-marketing-analytics-chat' ),
			'notLoaded'       => __( 'This tile has not loaded yet', 'specflux-marketing-analytics-chat' ),
			'ownPeriod'       => __( 'Uses its own period', 'specflux-marketing-analytics-chat' ),
			'updatedNow'      => __( 'Updated just now', 'specflux-marketing-analytics-chat' ),
			/* translators: %d: minutes. */
			'updatedMin'      => __( 'Updated %d min ago', 'specflux-marketing-analytics-chat' ),
			/* translators: %d: hours. */
			'updatedHour'     => __( 'Updated %d h ago', 'specflux-marketing-analytics-chat' ),
			/* translators: %d: days. */
			'updatedDay'      => __( 'Updated %d d ago', 'specflux-marketing-analytics-chat' ),
			'updating'        => __( 'Updating…', 'specflux-marketing-analytics-chat' ),
			/* translators: %d: seconds. */
			'rateLimited'     => __( 'Refreshed less than a minute ago. Try again in %d seconds.', 'specflux-marketing-analytics-chat' ),
			'refreshing'      => __( 'Refreshing all tiles…', 'specflux-marketing-analytics-chat' ),
			/* translators: %d: number of tiles. */
			'refreshedAll'    => __( 'Refreshed %d tiles.', 'specflux-marketing-analytics-chat' ),
			/* translators: %d: number of tiles. */
			'refreshedLimited' => __( '%d of them were refreshed less than a minute ago and kept their numbers.', 'specflux-marketing-analytics-chat' ),
			/* translators: 1: tile name, 2: new position, 3: number of tiles. */
			'moved'           => __( '%1$s moved to position %2$d of %3$d', 'specflux-marketing-analytics-chat' ),
			/* translators: 1: tile name, 2: size name. */
			'resized'         => __( '%1$s is now %2$s', 'specflux-marketing-analytics-chat' ),
			/* translators: %s: tile name. */
			'removed'         => __( '%s removed', 'specflux-marketing-analytics-chat' ),
			'reordered'       => __( 'Tiles reordered', 'specflux-marketing-analytics-chat' ),
			'rangeChanged'    => __( 'Date range changed', 'specflux-marketing-analytics-chat' ),
			'compareChanged'  => __( 'Comparison changed', 'specflux-marketing-analytics-chat' ),
			'edit'            => __( 'Edit layout', 'specflux-marketing-analytics-chat' ),
			'doneEditing'     => __( 'Done editing', 'specflux-marketing-analytics-chat' ),
			'connected'       => __( 'Connected', 'specflux-marketing-analytics-chat' ),
			'notAvailable'    => __( 'Not available', 'specflux-marketing-analytics-chat' ),
			'connect'         => __( 'Connect', 'specflux-marketing-analytics-chat' ),
			/* translators: 1: number of tiles, 2: examples of tile names. */
			'missingList'     => __( '%1$d tiles, such as %2$s', 'specflux-marketing-analytics-chat' ),
			'needsConnection' => __( 'Not connected', 'specflux-marketing-analytics-chat' ),
			/* translators: 1: tile name, 2: shape name such as KPI. */
			'addAria'         => __( 'Add %1$s as %2$s', 'specflux-marketing-analytics-chat' ),
			/* translators: 1: tile name, 2: shape name such as KPI. */
			'added'           => __( 'Added %1$s as %2$s.', 'specflux-marketing-analytics-chat' ),
			'pickerEmpty'     => __( 'No tiles match your search.', 'specflux-marketing-analytics-chat' ),
			'shape_kpi'       => __( 'KPI', 'specflux-marketing-analytics-chat' ),
			'shape_trend'     => __( 'Trend', 'specflux-marketing-analytics-chat' ),
			'shape_bar'       => __( 'Bar', 'specflux-marketing-analytics-chat' ),
			'shape_funnel'    => __( 'Funnel', 'specflux-marketing-analytics-chat' ),
			'shape_table'     => __( 'Table', 'specflux-marketing-analytics-chat' ),
		);
	}
}
