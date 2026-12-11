<?php
/**
 * Tile Prompt
 *
 * Builds the question "Ask about this tile" puts in the chat's message box. It
 * names the tile, its data source, its period and the arguments the tile was
 * pinned with, and it carries the figures the tile shows right now, read from
 * the cached answer only. Nothing is fetched to write it.
 *
 * Only aggregates go in: a label that looks like an email address, a phone
 * number or an IP address is replaced, and columns named like personal data
 * (name, email, phone, ip, address, user) are never used as labels. The whole
 * prompt stays under the 500 characters the chat's `?prompt=` entry point
 * accepts.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Writes the chat prompt for a dashboard tile.
 */
class Tile_Prompt {

	/**
	 * Longest prompt the chat page keeps (see chat-interface.js).
	 */
	const MAX_LENGTH = 500;

	/**
	 * Most rows or bars named in the prompt.
	 */
	const MAX_ROWS = 5;

	/**
	 * Longest figures text.
	 */
	const MAX_VALUES = 230;

	/**
	 * Column and argument names (snake_case) that may hold personal data.
	 */
	const PERSONAL_KEYS = '/(?:^|_)(?:e_?mail|phone|mobile|tel|ip|address|users?|visitors?|customers?|contact|first_name|last_name|full_name|display_name|billing|shipping)(?:_|$)/';

	/**
	 * Write the prompt.
	 *
	 * @param array  $tile       Stored tile (source, shape, args, ability, title).
	 * @param string $label     The tile's visible name.
	 * @param array  $definition Tile definition (see Tile_Loader::definition()), with range and range_label.
	 * @param array  $peek       Tile_Loader::peek() result: status, payload (optional), range_applied.
	 * @return string
	 */
	public static function build( array $tile, $label, array $definition, array $peek ) {
		$source = Tile_Source_Registry::get( (string) ( $tile['source'] ?? '' ) );
		if ( Formula_Tile::SOURCE === ( $tile['source'] ?? '' ) ) {
			$from = __( 'a formula of other tiles', 'specflux-marketing-analytics-chat' );
		} elseif ( null !== $source ) {
			$from = $source['label'];
		} else {
			$ability = (string) ( $tile['ability'] ?? '' );
			$from    = '' === $ability ? __( 'a pinned answer', 'specflux-marketing-analytics-chat' ) : substr( $ability, (int) strrpos( $ability, '/' ) + 1 );
		}

		// The source is named unless the tile's own name already says it.
		$bits = 0 === strcasecmp( trim( (string) $label ), $from ) ? array() : array( self::clip( $from, 40 ) );

		if ( false === ( $peek['range_applied'] ?? true ) ) {
			$bits[] = __( 'its own period', 'specflux-marketing-analytics-chat' );
		} elseif ( ! empty( $definition['range']['start'] ) && ! empty( $definition['range']['end'] ) ) {
			$bits[] = $definition['range']['start'] . ' to ' . $definition['range']['end'];
		}

		$args = self::args_text( isset( $tile['args'] ) && is_array( $tile['args'] ) ? $tile['args'] : array() );
		if ( '' !== $args ) {
			$bits[] = $args;
		}

		$head = empty( $bits )
			? sprintf(
				/* translators: %s: tile name. */
				__( 'About my "%s" dashboard tile:', 'specflux-marketing-analytics-chat' ),
				self::clip( (string) $label, 50 )
			)
			: sprintf(
				/* translators: 1: tile name, 2: the data source, period and arguments, for example "Google Analytics 4; 2026-11-01 to 2026-11-30". */
				__( 'About my "%1$s" dashboard tile (%2$s):', 'specflux-marketing-analytics-chat' ),
				self::clip( (string) $label, 50 ),
				implode( '; ', $bits )
			);

		$tail = __( 'What stands out, and what should I do next?', 'specflux-marketing-analytics-chat' );

		$figures = self::figures( $peek );

		$prompt = $head . ' ' . $figures . ' ' . $tail;

		// Drop figures before dropping the question.
		if ( self::length( $prompt ) > self::MAX_LENGTH ) {
			$room    = max( 0, self::MAX_LENGTH - self::length( $head ) - self::length( $tail ) - 4 );
			$figures = self::clip( $figures, $room );
			$prompt  = $head . ' ' . $figures . ' ' . $tail;
		}

		return self::clip( trim( preg_replace( '/\s+/', ' ', $prompt ) ), self::MAX_LENGTH );
	}

	/**
	 * What the tile shows, as a short sentence, from the cached payload.
	 *
	 * @param array $peek Peek result.
	 * @return string
	 */
	private static function figures( array $peek ) {
		$payload = isset( $peek['payload'] ) && is_array( $peek['payload'] ) ? $peek['payload'] : null;
		if ( null === $payload ) {
			return __( 'No figures have loaded for it yet.', 'specflux-marketing-analytics-chat' );
		}

		if ( Tile_Payload::STATE_OK !== ( $payload['state'] ?? '' ) ) {
			$message = isset( $payload['message'] ) && is_string( $payload['message'] ) && '' !== $payload['message'] ? $payload['message'] : Tile_Payload::default_message( (string) ( $payload['state'] ?? '' ) );

			return sprintf(
				/* translators: %s: what the tile shows instead of figures, for example "Not connected". */
				__( 'It currently shows: %s.', 'specflux-marketing-analytics-chat' ),
				rtrim( self::clip( self::scrub( $message ), 100 ), '.' )
			);
		}

		$unit = (string) ( $payload['unit'] ?? '' );

		switch ( $payload['shape'] ?? '' ) {
			case Tile_Payload::SHAPE_KPI:
				$text = self::money( $payload['value'] ?? null, $unit );
				if ( isset( $payload['previous'] ) && null !== $payload['previous'] ) {
					$text .= sprintf(
						/* translators: 1: the previous period's value, 2: the change in percent, for example "was 1,200, +8.5%". */
						__( ' (was %1$s', 'specflux-marketing-analytics-chat' ),
						self::money( $payload['previous'], $unit )
					);
					$text .= isset( $payload['delta_pct'] ) && null !== $payload['delta_pct'] ? sprintf( ', %+.1f%%)', (float) $payload['delta_pct'] ) : ')';
				}
				$text = __( 'It shows', 'specflux-marketing-analytics-chat' ) . ' ' . $text . '.';
				break;

			case Tile_Payload::SHAPE_TREND:
				$series = isset( $payload['series'] ) && is_array( $payload['series'] ) ? array_values( $payload['series'] ) : array();
				if ( empty( $series ) ) {
					return '';
				}
				$first  = $series[0];
				$last   = $series[ count( $series ) - 1 ];
				$values = array_column( $series, 'value' );
				$text   = sprintf(
					/* translators: 1: number of days, 2: first value, 3: first date, 4: last value, 5: last date, 6: highest value, 7: lowest value. */
					__( 'A trend over %1$s points: %2$s on %3$s, %4$s on %5$s, high %6$s, low %7$s.', 'specflux-marketing-analytics-chat' ),
					count( $series ),
					self::money( $first['value'] ?? null, $unit ),
					(string) ( $first['date'] ?? '' ),
					self::money( $last['value'] ?? null, $unit ),
					(string) ( $last['date'] ?? '' ),
					self::money( max( $values ), $unit ),
					self::money( min( $values ), $unit )
				);
				break;

			case Tile_Payload::SHAPE_BAR:
				$pairs = array();
				foreach ( array_slice( array_keys( (array) ( $payload['labels'] ?? array() ) ), 0, self::MAX_ROWS ) as $i ) {
					$pairs[] = self::scrub( (string) $payload['labels'][ $i ] ) . ' ' . self::money( $payload['values'][ $i ] ?? null, $unit );
				}
				$text = self::list_text( $pairs );
				break;

			case Tile_Payload::SHAPE_TABLE:
				$text = self::table_text( $payload, $unit );
				break;

			case Tile_Payload::SHAPE_FUNNEL:
				$stages = array();
				foreach ( array_slice( (array) ( $payload['stages'] ?? array() ), 0, self::MAX_ROWS ) as $stage ) {
					$stages[] = self::scrub( (string) ( $stage['label'] ?? '' ) ) . ' ' . self::money( $stage['value'] ?? null, '' );
				}
				$text = self::list_text( $stages );
				break;

			default:
				$text = '';
		}

		return self::clip( $text, self::MAX_VALUES );
	}

	/**
	 * The first rows of a table: the first non-personal text column as the label, the first number column as the figure.
	 *
	 * @param array  $payload Table payload.
	 * @param string $unit    Unit.
	 * @return string
	 */
	private static function table_text( array $payload, $unit ) {
		$label_key = null;
		$value_key = null;
		foreach ( (array) ( $payload['columns'] ?? array() ) as $column ) {
			if ( null === $label_key && 'text' === ( $column['type'] ?? '' ) && ! self::is_personal_key( (string) ( $column['key'] ?? '' ) ) ) {
				$label_key = (string) $column['key'];
			}
			if ( null === $value_key && 'number' === ( $column['type'] ?? '' ) ) {
				$value_key = (string) $column['key'];
			}
		}

		if ( null === $label_key || null === $value_key ) {
			return '';
		}

		$pairs = array();
		foreach ( array_slice( (array) ( $payload['rows'] ?? array() ), 0, self::MAX_ROWS ) as $row ) {
			$pairs[] = self::scrub( (string) ( $row[ $label_key ] ?? '' ) ) . ' ' . self::money( $row[ $value_key ] ?? null, $unit );
		}

		return self::list_text( $pairs );
	}

	/**
	 * A "Top: a 1; b 2" sentence.
	 *
	 * @param string[] $pairs Items.
	 * @return string
	 */
	private static function list_text( array $pairs ) {
		if ( empty( $pairs ) ) {
			return '';
		}

		return sprintf(
			/* translators: %s: the leading rows with their figures, for example "Organic Search 1,234; Direct 800". */
			__( 'Top rows: %s.', 'specflux-marketing-analytics-chat' ),
			implode( '; ', $pairs )
		);
	}

	/**
	 * Tile arguments as a short "key=value" text. Only scalars and lists of scalars are used.
	 *
	 * @param array $args Arguments.
	 * @return string
	 */
	private static function args_text( array $args ) {
		$parts = array();
		foreach ( $args as $key => $value ) {
			if ( is_array( $value ) ) {
				$value = implode( ',', array_filter( $value, 'is_scalar' ) );
			}
			if ( ! is_scalar( $value ) || '' === (string) $value || self::is_personal_key( (string) $key ) ) {
				continue;
			}
			$parts[] = (string) $key . '=' . self::scrub( (string) ( is_bool( $value ) ? ( $value ? 'true' : 'false' ) : $value ) );
		}

		return self::clip( implode( ', ', $parts ), 80 );
	}

	/**
	 * Whether a column or argument name suggests personal data (`customer_email`, `ipAddress`, `user`).
	 *
	 * @param string $key Name.
	 * @return bool
	 */
	private static function is_personal_key( $key ) {
		$snake = strtolower( preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', $key ) );

		return 1 === preg_match( self::PERSONAL_KEYS, preg_replace( '/[^a-z0-9]+/', '_', $snake ) );
	}

	/**
	 * Replace anything that looks like personal data.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	public static function scrub( $text ) {
		$text = (string) $text;
		$text = preg_replace( '/[^\s@]+@[^\s@]+\.[^\s@]+/', '(hidden)', $text );
		$text = preg_replace( '/\b\d{1,3}(?:\.\d{1,3}){3}\b/', '(hidden)', $text );
		$text = preg_replace( '/\b[0-9a-f]{1,4}(?::[0-9a-f]{0,4}){3,7}\b/i', '(hidden)', $text );
		$text = preg_replace( '/\+?\d[\d\s().-]{7,}\d/', '(hidden)', $text );

		return $text;
	}

	/**
	 * A number as text: thousands separators, at most two decimals, the unit after it.
	 *
	 * @param mixed  $value Value.
	 * @param string $unit  Unit (`%`, a currency code, or a word).
	 * @return string
	 */
	private static function money( $value, $unit ) {
		$number = Tile_Payload::number( $value );
		if ( null === $number ) {
			return '-';
		}

		$text = rtrim( rtrim( number_format( (float) $number, 2, '.', ',' ), '0' ), '.' );

		if ( '' === $unit ) {
			return $text;
		}

		return '%' === $unit ? $text . '%' : $text . ' ' . $unit;
	}

	/**
	 * Cut a text to a length, adding an ellipsis when it was cut.
	 *
	 * @param string $text   Text.
	 * @param int    $length Most characters.
	 * @return string
	 */
	private static function clip( $text, $length ) {
		if ( self::length( $text ) <= $length ) {
			return $text;
		}

		$cut = function_exists( 'mb_substr' ) ? mb_substr( $text, 0, max( 0, $length - 1 ) ) : substr( $text, 0, max( 0, $length - 1 ) );

		return rtrim( $cut ) . '…';
	}

	/**
	 * Length in characters.
	 *
	 * @param string $text Text.
	 * @return int
	 */
	private static function length( $text ) {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
	}
}
