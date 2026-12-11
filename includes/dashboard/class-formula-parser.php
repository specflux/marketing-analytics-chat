<?php
/**
 * Formula parser and evaluator
 *
 * A small, safe arithmetic language for Formula tiles: numbers, named inputs,
 * + - * / (also written as the signs − × ÷) and parentheses. There is no eval, no
 * function calls, no variables beyond the named inputs and no way to reach PHP: the
 * expression is turned into tokens, then into a tree by recursive descent, and
 * the tree is walked with plain float arithmetic.
 *
 * Values carry a currency (or none), so money is never mixed by accident:
 *
 * - add and subtract need the same currency; a typed-in number takes the currency of the amount it meets.
 * - multiply by a plain number is fine; money times money is refused.
 * - money divided by the same currency is a plain ratio; different currencies are refused; a plain number divided by money is refused.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Parse and evaluate formula expressions.
 *
 * Tree nodes: [ 'n', float ] a number | [ 'v', string ] an input | [ 'neg', node ] | [ 'op', '+'|'-'|'*'|'/', node, node ].
 * Values: [ 'n' => float, 'cur' => string|null, 'lit' => bool ] (lit: a number typed into the formula).
 */
class Formula_Parser {

	/**
	 * Longest expression, in characters.
	 */
	const MAX_LENGTH = 200;

	/**
	 * Most tokens in one expression.
	 */
	const MAX_TOKENS = 120;

	/**
	 * Deepest nesting of parentheses and signs.
	 */
	const MAX_DEPTH = 16;

	/**
	 * Tokens of the expression being parsed.
	 *
	 * @var array
	 */
	private $tokens = array();

	/**
	 * Position in $tokens.
	 *
	 * @var int
	 */
	private $pos = 0;

	/**
	 * Current nesting depth.
	 *
	 * @var int
	 */
	private $depth = 0;

	/**
	 * Parse an expression.
	 *
	 * @param mixed    $expression The text.
	 * @param string[] $inputs     Names an input may have (lowercase).
	 * @return array|WP_Error The tree, or a WP_Error whose message is safe to show.
	 */
	public static function parse( $expression, array $inputs ) {
		if ( ! is_string( $expression ) || '' === trim( $expression ) ) {
			return new WP_Error( 'formula_empty', __( 'Write what to work out, for example A ÷ B.', 'specflux-marketing-analytics-chat' ) );
		}

		$expression = str_replace( array( '×', '÷', '−', '–', '—' ), array( '*', '/', '-', '-', '-' ), $expression );
		$length     = function_exists( 'mb_strlen' ) ? mb_strlen( $expression ) : strlen( $expression );
		if ( $length > self::MAX_LENGTH ) {
			return new WP_Error(
				'formula_too_long',
				sprintf(
					/* translators: %d: the longest allowed formula, in characters. */
					__( 'That formula is too long. Keep it under %d characters.', 'specflux-marketing-analytics-chat' ),
					self::MAX_LENGTH
				)
			);
		}

		$parser         = new self();
		$parser->tokens = self::tokenize( $expression );
		if ( is_wp_error( $parser->tokens ) ) {
			return $parser->tokens;
		}

		$inputs = array_map( 'strtolower', $inputs );
		$tree   = $parser->expression();
		if ( is_wp_error( $tree ) ) {
			return $tree;
		}

		if ( $parser->pos < count( $parser->tokens ) ) {
			$token = $parser->tokens[ $parser->pos ];
			if ( ')' === $token[0] ) {
				return new WP_Error( 'formula_parens', __( 'There is a closing bracket with no opening bracket.', 'specflux-marketing-analytics-chat' ) );
			}

			return self::unexpected( $token );
		}

		foreach ( self::inputs_used( $tree ) as $name ) {
			if ( ! in_array( $name, $inputs, true ) ) {
				return new WP_Error(
					'formula_unknown_input',
					sprintf(
						/* translators: %s: a name typed in a formula. */
						__( '“%s” is not one of the inputs. Use only the input letters listed above.', 'specflux-marketing-analytics-chat' ),
						$name
					)
				);
			}
		}

		return $tree;
	}

	/**
	 * Names of the inputs a tree uses, in order of first use.
	 *
	 * @param array $node Tree.
	 * @return string[]
	 */
	public static function inputs_used( array $node ) {
		switch ( $node[0] ) {
			case 'v':
				return array( $node[1] );
			case 'neg':
				return self::inputs_used( $node[1] );
			case 'op':
				return array_values( array_unique( array_merge( self::inputs_used( $node[2] ), self::inputs_used( $node[3] ) ) ) );
			default:
				return array();
		}
	}

	/**
	 * The expression as readable text, with input names swapped for labels.
	 *
	 * @param array                $node   Tree.
	 * @param array<string,string> $labels Input name => label.
	 * @return string
	 */
	public static function describe( array $node, array $labels = array() ) {
		switch ( $node[0] ) {
			case 'n':
				return (string) ( 0.0 + $node[1] );
			case 'v':
				return $labels[ $node[1] ] ?? $node[1];
			case 'neg':
				return '−' . self::describe( $node[1], $labels );
			default:
				$symbols = array(
					'+' => '+',
					'-' => '−',
					'*' => '×',
					'/' => '÷',
				);
				$left    = self::describe( $node[2], $labels );
				$right   = self::describe( $node[3], $labels );
				$left    = ( 'op' === $node[2][0] && self::binds_looser( $node[2][1], $node[1] ) ) ? '(' . $left . ')' : $left;
				$right   = ( 'op' === $node[3][0] && ( self::binds_looser( $node[3][1], $node[1] ) || ( in_array( $node[1], array( '-', '/' ), true ) && self::rank( $node[3][1] ) === self::rank( $node[1] ) ) ) ) ? '(' . $right . ')' : $right;

				return $left . ' ' . $symbols[ $node[1] ] . ' ' . $right;
		}
	}

	/**
	 * Evaluate a tree.
	 *
	 * @param array                $node   Tree from parse().
	 * @param array<string,array>  $values Input name => value ( n, cur ).
	 * @param array<string,string> $labels Input name => label, for messages.
	 * @return array|WP_Error Value ( n, cur, lit ), or a WP_Error (codes formula_div_zero, formula_currency_mismatch, formula_currency_product, formula_per_currency, formula_overflow, formula_missing_value).
	 */
	public static function evaluate( array $node, array $values, array $labels = array() ) {
		switch ( $node[0] ) {
			case 'n':
				return array(
					'n'   => (float) $node[1],
					'cur' => null,
					'lit' => true,
				);

			case 'v':
				if ( ! isset( $values[ $node[1] ] ) || ! is_array( $values[ $node[1] ] ) || ! isset( $values[ $node[1] ]['n'] ) ) {
					return new WP_Error(
						'formula_missing_value',
						sprintf(
							/* translators: %s: the name of an input. */
							__( 'There is no figure for “%s”.', 'specflux-marketing-analytics-chat' ),
							$labels[ $node[1] ] ?? $node[1]
						)
					);
				}

				return array(
					'n'   => (float) $values[ $node[1] ]['n'],
					'cur' => isset( $values[ $node[1] ]['cur'] ) ? $values[ $node[1] ]['cur'] : null,
					'lit' => false,
				);

			case 'neg':
				$value = self::evaluate( $node[1], $values, $labels );
				if ( is_wp_error( $value ) ) {
					return $value;
				}
				$value['n'] = -$value['n'];

				return $value;

			default:
				$left = self::evaluate( $node[2], $values, $labels );
				if ( is_wp_error( $left ) ) {
					return $left;
				}
				$right = self::evaluate( $node[3], $values, $labels );
				if ( is_wp_error( $right ) ) {
					return $right;
				}

				return self::apply( $node, $left, $right, $labels );
		}
	}

	/**
	 * Apply an operator to two evaluated sides.
	 *
	 * @param array $node   The operator node.
	 * @param array $left   Left value.
	 * @param array $right  Right value.
	 * @param array $labels Input labels.
	 * @return array|WP_Error
	 */
	private static function apply( array $node, array $left, array $right, array $labels ) {
		$op = $node[1];

		if ( '+' === $op || '-' === $op ) {
			$cur = self::same_currency( $left, $right );
			if ( is_wp_error( $cur ) ) {
				return $cur;
			}

			$n = '+' === $op ? $left['n'] + $right['n'] : $left['n'] - $right['n'];

			return self::finish( $n, $cur, $left['lit'] && $right['lit'] );
		}

		if ( '*' === $op ) {
			if ( null !== $left['cur'] && null !== $right['cur'] ) {
				return new WP_Error( 'formula_currency_product', __( 'Multiplying two money amounts does not give a meaningful figure. Multiply an amount by a plain number instead.', 'specflux-marketing-analytics-chat' ) );
			}

			return self::finish( $left['n'] * $right['n'], $left['cur'] ?? $right['cur'], $left['lit'] && $right['lit'] );
		}

		// Division.
		if ( 0.0 === $right['n'] ) {
			return new WP_Error(
				'formula_div_zero',
				'v' === $node[3][0]
					? sprintf(
						/* translators: %s: the name of the input that is zero. */
						__( 'Cannot divide by zero: “%s” is 0 in this period.', 'specflux-marketing-analytics-chat' ),
						$labels[ $node[3][1] ] ?? $node[3][1]
					)
					: sprintf(
						/* translators: %s: the part of the formula that works out to zero. */
						__( 'Cannot divide by zero: %s works out to 0 in this period.', 'specflux-marketing-analytics-chat' ),
						self::describe( $node[3], $labels )
					)
			);
		}

		if ( null !== $left['cur'] && null !== $right['cur'] ) {
			if ( $left['cur'] !== $right['cur'] ) {
				return new WP_Error(
					'formula_currency_mismatch',
					sprintf(
						/* translators: 1: a currency code, 2: another currency code. */
						__( 'Cannot compare %1$s with %2$s: the two amounts are in different currencies.', 'specflux-marketing-analytics-chat' ),
						$left['cur'],
						$right['cur']
					)
				);
			}

			return self::finish( $left['n'] / $right['n'], null, false );
		}

		if ( null === $left['cur'] && null !== $right['cur'] ) {
			return new WP_Error(
				'formula_per_currency',
				sprintf(
					/* translators: %s: a currency code. */
					__( 'Cannot divide a plain number by an amount in %s. Put the money amount first.', 'specflux-marketing-analytics-chat' ),
					$right['cur']
				)
			);
		}

		return self::finish( $left['n'] / $right['n'], $left['cur'], $left['lit'] && $right['lit'] );
	}

	/**
	 * The currency two values share for + and -, or an error when they cannot be combined.
	 *
	 * @param array $left  Left value.
	 * @param array $right Right value.
	 * @return string|null|WP_Error
	 */
	private static function same_currency( array $left, array $right ) {
		if ( $left['cur'] === $right['cur'] ) {
			return $left['cur'];
		}

		// A number typed into the formula takes the currency of the amount next to it.
		if ( $left['lit'] && null === $left['cur'] ) {
			return $right['cur'];
		}

		if ( $right['lit'] && null === $right['cur'] ) {
			return $left['cur'];
		}

		if ( null !== $left['cur'] && null !== $right['cur'] ) {
			return new WP_Error(
				'formula_currency_mismatch',
				sprintf(
					/* translators: 1: a currency code, 2: another currency code. */
					__( 'Cannot add or subtract %1$s and %2$s: the two amounts are in different currencies.', 'specflux-marketing-analytics-chat' ),
					$left['cur'],
					$right['cur']
				)
			);
		}

		return new WP_Error(
			'formula_currency_mismatch',
			sprintf(
				/* translators: %s: a currency code. */
				__( 'Cannot add or subtract a plain number and an amount in %s.', 'specflux-marketing-analytics-chat' ),
				$left['cur'] ?? $right['cur']
			)
		);
	}

	/**
	 * Build a value, refusing figures that are not finite numbers.
	 *
	 * @param float       $n   Number.
	 * @param string|null $cur Currency.
	 * @param bool        $lit Whether it is still only typed-in numbers.
	 * @return array|WP_Error
	 */
	private static function finish( $n, $cur, $lit ) {
		if ( ! is_finite( $n ) ) {
			return new WP_Error( 'formula_overflow', __( 'The result is too large to show.', 'specflux-marketing-analytics-chat' ) );
		}

		return array(
			'n'   => (float) $n,
			'cur' => $cur,
			'lit' => $lit,
		);
	}

	/* ------------------------------------------------------------------ parsing */

	/**
	 * Split text into tokens: [ type, text, position ] with type num, id, op, ( or ).
	 *
	 * @param string $text Expression.
	 * @return array|WP_Error
	 */
	private static function tokenize( $text ) {
		$tokens = array();
		$length = strlen( $text );
		$i      = 0;

		while ( $i < $length ) {
			$char = $text[ $i ];

			if ( ctype_space( $char ) ) {
				++$i;
				continue;
			}

			if ( count( $tokens ) >= self::MAX_TOKENS ) {
				return new WP_Error( 'formula_too_long', __( 'That formula is too long.', 'specflux-marketing-analytics-chat' ) );
			}

			if ( ctype_digit( $char ) || '.' === $char ) {
				if ( ! preg_match( '/\G(?:\d+(?:\.\d+)?|\.\d+)(?![\d.])/', $text, $m, 0, $i ) ) {
					return new WP_Error( 'formula_syntax', __( 'That number is not valid. Use digits and one decimal point, like 12.5.', 'specflux-marketing-analytics-chat' ) );
				}
				$tokens[] = array( 'num', $m[0], $i );
				$i       += strlen( $m[0] );
				continue;
			}

			if ( ctype_alpha( $char ) ) {
				preg_match( '/\G[A-Za-z][A-Za-z0-9_]*/', $text, $m, 0, $i );
				$tokens[] = array( 'id', strtolower( $m[0] ), $i );
				$i       += strlen( $m[0] );
				continue;
			}

			if ( false !== strpos( '+-*/', $char ) ) {
				$tokens[] = array( 'op', $char, $i );
				++$i;
				continue;
			}

			if ( '(' === $char || ')' === $char ) {
				$tokens[] = array( $char, $char, $i );
				++$i;
				continue;
			}

			return new WP_Error(
				'formula_bad_char',
				sprintf(
					/* translators: %s: a character typed in a formula. */
					__( '“%s” cannot be used in a formula. Use numbers, input letters, + − × ÷ and brackets.', 'specflux-marketing-analytics-chat' ),
					self::printable( $char )
				)
			);
		}

		return $tokens;
	}

	/**
	 * A character that is safe to put in a message.
	 *
	 * @param string $char One byte or character.
	 * @return string
	 */
	private static function printable( $char ) {
		return ( ord( $char ) < 32 || ord( $char ) > 126 ) ? '?' : $char;
	}

	/**
	 * Error for a token that is not allowed where it is.
	 *
	 * @param array|null $token Token, or null at the end of the text.
	 * @return WP_Error
	 */
	private static function unexpected( $token ) {
		if ( null === $token ) {
			return new WP_Error( 'formula_syntax', __( 'The formula ends too soon. Check for a missing number, input or closing bracket.', 'specflux-marketing-analytics-chat' ) );
		}

		return new WP_Error(
			'formula_syntax',
			sprintf(
				/* translators: %s: part of a formula, for example "×". */
				__( 'Unexpected “%s”. Put a number, an input or a bracket there.', 'specflux-marketing-analytics-chat' ),
				str_replace( array( '*', '/' ), array( '×', '÷' ), $token[1] )
			)
		);
	}

	/**
	 * The token at the current position.
	 *
	 * @return array|null
	 */
	private function peek() {
		return $this->tokens[ $this->pos ] ?? null;
	}

	/**
	 * Parse sums: term (( + | - ) term)*.
	 *
	 * @return array|WP_Error
	 */
	private function expression() {
		$left = $this->term();
		if ( is_wp_error( $left ) ) {
			return $left;
		}

		for ( $token = $this->peek(); null !== $token && 'op' === $token[0] && ( '+' === $token[1] || '-' === $token[1] ); $token = $this->peek() ) {
			++$this->pos;
			$right = $this->term();
			if ( is_wp_error( $right ) ) {
				return $right;
			}
			$left = array( 'op', $token[1], $left, $right );
		}

		return $left;
	}

	/**
	 * Parse products: unary (( * | / ) unary)*.
	 *
	 * @return array|WP_Error
	 */
	private function term() {
		$left = $this->unary();
		if ( is_wp_error( $left ) ) {
			return $left;
		}

		for ( $token = $this->peek(); null !== $token && 'op' === $token[0] && ( '*' === $token[1] || '/' === $token[1] ); $token = $this->peek() ) {
			++$this->pos;
			$right = $this->unary();
			if ( is_wp_error( $right ) ) {
				return $right;
			}
			$left = array( 'op', $token[1], $left, $right );
		}

		return $left;
	}

	/**
	 * Parse a sign in front of a value.
	 *
	 * @return array|WP_Error
	 */
	private function unary() {
		$token = $this->peek();

		if ( null !== $token && 'op' === $token[0] && ( '-' === $token[1] || '+' === $token[1] ) ) {
			if ( ++$this->depth > self::MAX_DEPTH ) {
				return new WP_Error( 'formula_too_deep', __( 'That formula has too many nested brackets.', 'specflux-marketing-analytics-chat' ) );
			}
			++$this->pos;
			$inner = $this->unary();
			--$this->depth;

			if ( is_wp_error( $inner ) ) {
				return $inner;
			}

			return '-' === $token[1] ? array( 'neg', $inner ) : $inner;
		}

		return $this->primary();
	}

	/**
	 * Parse a number, an input or a bracketed expression.
	 *
	 * @return array|WP_Error
	 */
	private function primary() {
		$token = $this->peek();
		if ( null === $token ) {
			return self::unexpected( null );
		}

		if ( 'num' === $token[0] ) {
			++$this->pos;

			return array( 'n', (float) $token[1] );
		}

		if ( 'id' === $token[0] ) {
			++$this->pos;
			$next = $this->peek();
			if ( null !== $next && '(' === $next[0] ) {
				return new WP_Error(
					'formula_function',
					sprintf(
						/* translators: %s: a name typed in a formula, followed by a bracket. */
						__( 'Functions are not supported, so “%s(” cannot be used. Use only numbers, input letters, + − × ÷ and brackets.', 'specflux-marketing-analytics-chat' ),
						$token[1]
					)
				);
			}

			return array( 'v', $token[1] );
		}

		if ( '(' === $token[0] ) {
			if ( ++$this->depth > self::MAX_DEPTH ) {
				return new WP_Error( 'formula_too_deep', __( 'That formula has too many nested brackets.', 'specflux-marketing-analytics-chat' ) );
			}
			++$this->pos;
			$inner = $this->expression();
			--$this->depth;
			if ( is_wp_error( $inner ) ) {
				return $inner;
			}

			$close = $this->peek();
			if ( null === $close || ')' !== $close[0] ) {
				return new WP_Error( 'formula_parens', __( 'A bracket is not closed. Add a “)” to match every “(”.', 'specflux-marketing-analytics-chat' ) );
			}
			++$this->pos;

			return $inner;
		}

		return self::unexpected( $token );
	}

	/**
	 * Binding strength of an operator: 1 for + and -, 2 for * and /.
	 *
	 * @param string $op Operator.
	 * @return int
	 */
	private static function rank( $op ) {
		return ( '*' === $op || '/' === $op ) ? 2 : 1;
	}

	/**
	 * Whether an inner operator binds looser than the outer one (so it needs brackets).
	 *
	 * @param string $inner Inner operator.
	 * @param string $outer Outer operator.
	 * @return bool
	 */
	private static function binds_looser( $inner, $outer ) {
		return self::rank( $inner ) < self::rank( $outer );
	}
}
