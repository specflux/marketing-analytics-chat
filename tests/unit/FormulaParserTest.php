<?php
/**
 * Tests for the formula parser and evaluator: what it accepts, what it refuses, and the currency rules.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Dashboard\Formula_Parser;
use WP_Error;

/**
 * Formula parser test class.
 */
class FormulaParserTest extends TestCase {

	/**
	 * Parse and evaluate with plain numbers for a and b (and optional currencies).
	 *
	 * @param string $expression Expression.
	 * @param array  $values     Name => { n, cur }.
	 * @return array|WP_Error
	 */
	private function run_formula( string $expression, array $values ) {
		$tree = Formula_Parser::parse( $expression, array_keys( $values ) );
		$this->assertNotInstanceOf( WP_Error::class, $tree, 'Expected a valid formula: ' . ( $tree instanceof WP_Error ? $tree->get_error_message() : '' ) );

		return Formula_Parser::evaluate( $tree, $values, array( 'a' => 'Revenue', 'b' => 'Paid orders' ) );
	}

	/**
	 * Operators, precedence, brackets, signs and the typed-in signs.
	 */
	public function test_arithmetic_and_precedence(): void {
		$v = array(
			'a' => array( 'n' => 10, 'cur' => null ),
			'b' => array( 'n' => 4, 'cur' => null ),
		);

		$this->assertSame( 12.5, $this->run_formula( 'a + b * 0.625', $v )['n'] );
		$this->assertSame( 8.75, $this->run_formula( '(a + b) / 4 + 5.25', $v )['n'] );
		$this->assertSame( 2.5, $this->run_formula( 'a ÷ b', $v )['n'] );
		$this->assertSame( 40.0, $this->run_formula( 'a × b', $v )['n'] );
		$this->assertSame( 6.0, $this->run_formula( 'a − b', $v )['n'] );
		$this->assertSame( -6.0, $this->run_formula( '-(a - b)', $v )['n'] );
		$this->assertSame( 14.0, $this->run_formula( 'A + B', $v )['n'], 'Input names are not case sensitive.' );
		$this->assertSame( 0.5, $this->run_formula( '.5', $v )['n'] );
		$this->assertSame( 2.0, $this->run_formula( 'a - b - 4', $v )['n'], 'Subtraction is left to right.' );
		$this->assertSame( 5.0, $this->run_formula( '20 / 2 / 2', $v )['n'], 'Division is left to right.' );
	}

	/**
	 * Anything that could reach PHP or the shell is refused as a bad character or a function, never run.
	 *
	 * @dataProvider injection_provider
	 *
	 * @param string $text Hostile text.
	 * @param string $code Expected error code.
	 */
	public function test_rejects_injection( string $text, string $code ): void {
		$tree = Formula_Parser::parse( $text, array( 'a', 'b' ) );

		$this->assertInstanceOf( WP_Error::class, $tree );
		$this->assertSame( $code, $tree->get_error_code() );
	}

	/**
	 * Hostile inputs and the error each one gets.
	 *
	 * @return array
	 */
	public static function injection_provider(): array {
		return array(
			'function call'      => array( 'system(1)', 'formula_function' ),
			'function with text' => array( 'system("id")', 'formula_bad_char' ),
			'function after op'  => array( 'a + phpinfo()', 'formula_function' ),
			'php variable'       => array( '$x + 1', 'formula_bad_char' ),
			'backticks'          => array( '`id`', 'formula_bad_char' ),
			'semicolon'          => array( 'a; echo 1', 'formula_bad_char' ),
			'quotes'             => array( 'a + "1"', 'formula_bad_char' ),
			'array access'       => array( 'a[0]', 'formula_bad_char' ),
			'power operator'     => array( 'a ** b', 'formula_syntax' ),
			'bit operators'      => array( 'a | b', 'formula_bad_char' ),
			'comma'              => array( 'a, b', 'formula_bad_char' ),
			'null byte'          => array( "a +\0 1", 'formula_bad_char' ),
			'unknown input'      => array( 'a + c', 'formula_unknown_input' ),
			'constant lookalike' => array( 'PHP_INT_MAX', 'formula_unknown_input' ),
			'open bracket'       => array( '(a + b', 'formula_parens' ),
			'close bracket'      => array( 'a + b)', 'formula_parens' ),
			'empty brackets'     => array( '()', 'formula_syntax' ),
			'dangling operator'  => array( 'a +', 'formula_syntax' ),
			'two operators'      => array( 'a * / b', 'formula_syntax' ),
			'two inputs'         => array( 'a b', 'formula_syntax' ),
			'bad number'         => array( '1.2.3 + a', 'formula_syntax' ),
			'exponent number'    => array( '1e5 + a', 'formula_syntax' ),
			'empty'              => array( '   ', 'formula_empty' ),
		);
	}

	/**
	 * Length and nesting limits.
	 */
	public function test_limits(): void {
		$long = Formula_Parser::parse( str_repeat( 'a + ', 60 ) . 'a', array( 'a' ) );
		$this->assertInstanceOf( WP_Error::class, $long );
		$this->assertSame( 'formula_too_long', $long->get_error_code() );

		$deep = Formula_Parser::parse( str_repeat( '(', 20 ) . 'a' . str_repeat( ')', 20 ), array( 'a' ) );
		$this->assertInstanceOf( WP_Error::class, $deep );
		$this->assertSame( 'formula_too_deep', $deep->get_error_code() );

		$signs = Formula_Parser::parse( str_repeat( '-', 40 ) . 'a', array( 'a' ) );
		$this->assertSame( 'formula_too_deep', $signs->get_error_code() );

		$this->assertIsArray( Formula_Parser::parse( str_repeat( '(', 10 ) . 'a' . str_repeat( ')', 10 ), array( 'a' ) ) );
	}

	/**
	 * Division by zero names the input that is zero.
	 */
	public function test_division_by_zero(): void {
		$v = array(
			'a' => array( 'n' => 10, 'cur' => 'USD' ),
			'b' => array( 'n' => 0, 'cur' => null ),
		);

		$by_input = $this->run_formula( 'a / b', $v );
		$this->assertSame( 'formula_div_zero', $by_input->get_error_code() );
		$this->assertStringContainsString( 'Paid orders', $by_input->get_error_message() );

		$by_part = $this->run_formula( 'a / (b - 0)', $v );
		$this->assertSame( 'formula_div_zero', $by_part->get_error_code() );
		$this->assertStringContainsString( 'Paid orders − 0', $by_part->get_error_message() );

		$by_literal = $this->run_formula( 'a / 0', $v );
		$this->assertSame( 'formula_div_zero', $by_literal->get_error_code() );
	}

	/**
	 * A missing figure is an error, not a zero.
	 */
	public function test_missing_value(): void {
		$tree = Formula_Parser::parse( 'a + b', array( 'a', 'b' ) );
		$out  = Formula_Parser::evaluate( $tree, array( 'a' => array( 'n' => 1, 'cur' => null ) ), array( 'b' => 'Paid orders' ) );

		$this->assertSame( 'formula_missing_value', $out->get_error_code() );
		$this->assertStringContainsString( 'Paid orders', $out->get_error_message() );
	}

	/**
	 * Currency rules: no mixing on + and -, money x money refused, ratios only within one currency.
	 */
	public function test_currency_rules(): void {
		$usd = array( 'n' => 100, 'cur' => 'USD' );
		$eur = array( 'n' => 50, 'cur' => 'EUR' );
		$num = array( 'n' => 4, 'cur' => null );

		$this->assertSame( 'formula_currency_mismatch', $this->run_formula( 'a + b', array( 'a' => $usd, 'b' => $eur ) )->get_error_code() );
		$this->assertSame( 'formula_currency_mismatch', $this->run_formula( 'a - b', array( 'a' => $usd, 'b' => $eur ) )->get_error_code() );
		$this->assertSame( 'formula_currency_mismatch', $this->run_formula( 'a / b', array( 'a' => $usd, 'b' => $eur ) )->get_error_code() );
		$this->assertSame( 'formula_currency_mismatch', $this->run_formula( 'a + b', array( 'a' => $usd, 'b' => $num ) )->get_error_code(), 'A tile with no currency is not money.' );
		$this->assertSame( 'formula_currency_product', $this->run_formula( 'a * b', array( 'a' => $usd, 'b' => array( 'n' => 2, 'cur' => 'USD' ) ) )->get_error_code() );
		$this->assertSame( 'formula_per_currency', $this->run_formula( 'b / a', array( 'a' => $usd, 'b' => $num ) )->get_error_code() );

		$same = $this->run_formula( 'a / b', array( 'a' => $usd, 'b' => array( 'n' => 25, 'cur' => 'USD' ) ) );
		$this->assertSame( 4.0, $same['n'] );
		$this->assertNull( $same['cur'], 'Money over the same money is a plain ratio.' );

		$sum = $this->run_formula( 'a + b', array( 'a' => $usd, 'b' => array( 'n' => 25, 'cur' => 'USD' ) ) );
		$this->assertSame( 'USD', $sum['cur'] );

		$per = $this->run_formula( 'a / b', array( 'a' => $usd, 'b' => $num ) );
		$this->assertSame( 25.0, $per['n'] );
		$this->assertSame( 'USD', $per['cur'] );

		$typed = $this->run_formula( 'a - 20', array( 'a' => $usd ) );
		$this->assertSame( 80.0, $typed['n'] );
		$this->assertSame( 'USD', $typed['cur'], 'A typed-in number takes the currency next to it.' );

		$scaled = $this->run_formula( 'a * 2', array( 'a' => $usd ) );
		$this->assertSame( 'USD', $scaled['cur'] );
	}

	/**
	 * Figures that overflow are refused.
	 */
	public function test_overflow(): void {
		$v   = array( 'a' => array( 'n' => 1.0e308, 'cur' => null ) );
		$out = $this->run_formula( 'a * 10', $v );

		$this->assertSame( 'formula_overflow', $out->get_error_code() );
	}

	/**
	 * The tree reads back as text with input names swapped for labels.
	 */
	public function test_describe_and_inputs_used(): void {
		$tree = Formula_Parser::parse( '(a + b) * 2 / b', array( 'a', 'b' ) );

		$this->assertSame( '(Revenue + Orders) × 2 ÷ Orders', Formula_Parser::describe( $tree, array( 'a' => 'Revenue', 'b' => 'Orders' ) ) );
		$this->assertSame( array( 'a', 'b' ), Formula_Parser::inputs_used( $tree ) );
	}
}
