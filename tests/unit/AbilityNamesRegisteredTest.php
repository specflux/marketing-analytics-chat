<?php
/**
 * Every ability the catalog lists or a built-in prompt names must be registered by some class.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Admin\Abilities_Catalog;
use Specflux_Marketing_Analytics\Prompts\Prompt_Manager;

/**
 * Catalog and prompt text versus the real wp_register_ability calls.
 */
class AbilityNamesRegisteredTest extends TestCase {

	/**
	 * Short names (without the marketing-analytics/ prefix) registered anywhere in includes/.
	 *
	 * Abilities are registered through wp_register_ability() directly or through the small
	 * register_ability() / register_one() helpers that take the short name first.
	 *
	 * @return string[]
	 */
	private function registered_names(): array {
		$names = array();
		$files = glob( dirname( __DIR__, 2 ) . '/includes/*/*.php' );
		foreach ( $files as $file ) {
			$source = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading source in a test.
			if ( preg_match_all( "~(?:wp_register_ability|register_ability|register_one|register_tool)\(\s*'(?:marketing-analytics/)?([a-z0-9-]+)'~", $source, $matches ) ) {
				$names = array_merge( $names, $matches[1] );
			}
		}

		return array_unique( $names );
	}

	/**
	 * Every built-in catalog entry is a registered ability.
	 */
	public function test_catalog_entries_are_registered(): void {
		$method = new \ReflectionMethod( Abilities_Catalog::class, 'builtin' );
		$method->setAccessible( true );

		$registered = $this->registered_names();
		$this->assertNotEmpty( $registered );

		$missing = array();
		foreach ( $method->invoke( null ) as $item ) {
			$short = str_replace( 'marketing-analytics/', '', $item['slug'] );
			if ( ! in_array( $short, $registered, true ) ) {
				$missing[] = $item['slug'];
			}
		}

		$this->assertSame( array(), $missing, 'Catalog lists abilities no class registers.' );
	}

	/**
	 * Every ability a built-in prompt tells the model to call is registered.
	 */
	public function test_prompt_abilities_are_registered(): void {
		$registered = $this->registered_names();
		$missing    = array();

		foreach ( ( new Prompt_Manager() )->get_preset_templates() as $key => $template ) {
			if ( preg_match_all( '~marketing-analytics/([a-z0-9-]+)~', $template['instructions'], $matches ) ) {
				foreach ( $matches[1] as $short ) {
					if ( ! in_array( $short, $registered, true ) ) {
						$missing[] = $key . ': ' . $short;
					}
				}
			}
		}

		$this->assertSame( array(), $missing, 'Prompts reference abilities no class registers.' );
	}
}
