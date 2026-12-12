<?php
/**
 * Tests for the dashboard view-model helpers.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Tests\unit;

use PHPUnit\Framework\TestCase;
use Specflux_Marketing_Analytics\Admin\Dashboard_Data;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Credentials\Platform_Registry;

/**
 * Dashboard_Data test class.
 */
class DashboardDataTest extends TestCase {

	/**
	 * Reset the registry and filters.
	 */
	protected function setUp(): void {
		parent::setUp();
		global $mock_options;
		$mock_options = array();
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] );
		Platform_Registry::reset();
	}

	/**
	 * Clean up the registry.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] );
		Platform_Registry::reset();
		parent::tearDown();
	}

	/**
	 * Statuses of a setup result, in order.
	 *
	 * @param array $setup Result of setup_steps().
	 * @return string[]
	 */
	private function statuses( array $setup ): array {
		return array_column( $setup['steps'], 'status' );
	}

	/**
	 * A fresh site starts at step 1 and points at the Analytics connection.
	 */
	public function test_fresh_state_starts_at_step_one(): void {
		$setup = Dashboard_Data::setup_steps( array() );

		$this->assertSame( array( 'current', 'todo', 'todo', 'todo' ), $this->statuses( $setup ) );
		$this->assertSame( 1, $setup['current'] );
		$this->assertFalse( $setup['complete'] );
		$this->assertStringContainsString( 'tab=ga4', $setup['action']['url'] );
		$this->assertSame( 'Connect Google Analytics', $setup['action']['label'] );
	}

	/**
	 * Connecting both Google sources moves the current step to the first question.
	 */
	public function test_two_connections_leave_the_first_question_current(): void {
		$setup = Dashboard_Data::setup_steps(
			array(
				'ga4' => true,
				'gsc' => true,
			)
		);

		$this->assertSame( array( 'done', 'done', 'current', 'todo' ), $this->statuses( $setup ) );
		$this->assertSame( 3, $setup['current'] );
		$this->assertStringContainsString( 'specflux-mac-ai-assistant', $setup['action']['url'] );
		$this->assertSame( 'Connected', $setup['steps'][0]['desc'] );
	}

	/**
	 * Steps are independent: a saved prompt is done even when Analytics is not connected.
	 */
	public function test_a_later_step_can_be_done_while_an_earlier_one_is_not(): void {
		$setup = Dashboard_Data::setup_steps( array( 'prompt' => true ) );

		$this->assertSame( array( 'current', 'todo', 'todo', 'done' ), $this->statuses( $setup ) );
		$this->assertSame( 1, $setup['current'] );
	}

	/**
	 * The last step is optional and, once the others are done, is the one on offer.
	 */
	public function test_optional_prompt_step_is_the_last_to_offer(): void {
		$setup = Dashboard_Data::setup_steps(
			array(
				'ga4'   => true,
				'gsc'   => true,
				'asked' => true,
			)
		);

		$this->assertSame( 4, $setup['current'] );
		$this->assertTrue( $setup['steps'][3]['optional'] );
		$this->assertSame( 'Optional', $setup['steps'][3]['desc'] );
		$this->assertStringContainsString( 'specflux-mac-prompts', $setup['action']['url'] );
		$this->assertFalse( $setup['complete'] );
	}

	/**
	 * Everything done: complete, no current step, no action.
	 */
	public function test_all_done_is_complete(): void {
		$setup = Dashboard_Data::setup_steps(
			array(
				'ga4'    => true,
				'gsc'    => true,
				'asked'  => true,
				'prompt' => true,
			)
		);

		$this->assertTrue( $setup['complete'] );
		$this->assertSame( 0, $setup['current'] );
		$this->assertSame( array(), $setup['action'] );
		$this->assertSame( array( 'done', 'done', 'done', 'done' ), $this->statuses( $setup ) );
	}

	/**
	 * Real state: conversations and saved prompts feed the last two steps, and a failing store counts as "no".
	 */
	public function test_setup_state_reads_conversations_and_prompts(): void {
		$creds   = new class() extends Credential_Manager {
			/**
			 * Only Analytics is connected.
			 *
			 * @param string $platform Platform slug.
			 * @return bool
			 */
			public function has_credentials( $platform ) {
				return 'ga4' === $platform;
			}
		};
		$chat    = new class() {
			/**
			 * One conversation.
			 *
			 * @return array
			 */
			public function get_conversations() {
				return array( (object) array( 'id' => 1 ) );
			}
		};
		$prompts = new class() {
			/**
			 * A prompts store that throws.
			 *
			 * @throws \RuntimeException Always.
			 */
			public function get_all_prompts() {
				throw new \RuntimeException( 'broken' );
			}
		};

		$this->assertSame(
			array(
				'ga4'    => true,
				'gsc'    => false,
				'asked'  => true,
				'prompt' => false,
			),
			Dashboard_Data::setup_state( $creds, $chat, $prompts, 7 )
		);
	}

	/**
	 * The platform list covers the whole registry, add-on platforms included, with connection state.
	 */
	public function test_platform_rows_cover_the_whole_registry(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = static function ( $platforms ) {
			$platforms['matomo'] = array(
				'slug'        => 'matomo',
				'label'       => 'Matomo',
				'auth'        => 'api_key',
				'fields'      => array( 'token' ),
				'description' => 'See visits and goals from Matomo. Enter the address of your Matomo.',
				'tab'         => false,
			);
			return $platforms;
		};
		Platform_Registry::reset();

		$creds = new class() extends Credential_Manager {
			/**
			 * Search Console and Matomo are connected.
			 *
			 * @param string $platform Platform slug.
			 * @return bool
			 */
			public function has_credentials( $platform ) {
				return in_array( $platform, array( 'gsc', 'matomo' ), true );
			}
		};
		$rows  = Dashboard_Data::platform_rows( $creds );
		$by    = array_column( $rows, null, 'slug' );

		$this->assertSame( array( 'clarity', 'ga4', 'gsc', 'matomo' ), array_column( $rows, 'slug' ) );
		$this->assertTrue( $by['gsc']['connected'] );
		$this->assertFalse( $by['ga4']['connected'] );
		$this->assertTrue( $by['matomo']['connected'] );
		$this->assertStringEndsWith( 'tab=ga4', $by['ga4']['url'] );
		$this->assertStringEndsWith( 'page=specflux-mac-connections', $by['matomo']['url'], 'A platform without a tab links to the overview.' );
		$this->assertSame( 'See visits and goals from Matomo.', $by['matomo']['description'] );
		$this->assertSame( 'plug', $by['matomo']['icon'] );
	}

	/**
	 * Long registry descriptions shrink to one short sentence.
	 */
	public function test_short_description_keeps_the_first_sentence_and_caps_words(): void {
		$this->assertSame( 'First sentence here.', Dashboard_Data::short_description( 'First sentence here. Second sentence.' ) );
		$long = Dashboard_Data::short_description( 'one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen' );
		$this->assertStringEndsWith( 'fourteen…', $long );
		$this->assertStringNotContainsString( 'fifteen', $long );
	}

	/**
	 * Build a chat double returning the given conversations.
	 *
	 * @param array $conversations Conversation objects.
	 * @return object
	 */
	private function chat_with( array $conversations ) {
		return new class( $conversations ) {
			/**
			 * Conversations to return.
			 *
			 * @var array
			 */
			public $conversations;

			/**
			 * Last requested user and limit.
			 *
			 * @var array
			 */
			public $asked = array();

			/**
			 * Constructor.
			 *
			 * @param array $conversations Conversations.
			 */
			public function __construct( array $conversations ) {
				$this->conversations = $conversations;
			}

			/**
			 * Like Chat_Manager::get_conversations().
			 *
			 * @param int $user_id User ID.
			 * @param int $limit   Limit.
			 * @return array
			 */
			public function get_conversations( $user_id, $limit ) {
				$this->asked = array( $user_id, $limit );
				return $this->conversations;
			}
		};
	}

	/**
	 * Recent questions: asks for the user's five, links with the nonce, caps at the limit.
	 */
	public function test_recent_questions_links_and_limit(): void {
		$rows = array();
		for ( $i = 1; $i <= 8; $i++ ) {
			$rows[] = (object) array(
				'id'    => $i,
				'title' => 'Question ' . $i,
			);
		}
		$chat  = $this->chat_with( $rows );
		$items = Dashboard_Data::recent_questions( $chat, 3, 'abc123', 5 );

		$this->assertSame( array( 3, 5 ), $chat->asked );
		$this->assertCount( 5, $items );
		$this->assertSame( 'Question 1', $items[0]['title'] );
		$this->assertStringContainsString( 'page=specflux-mac-ai-assistant', $items[0]['url'] );
		$this->assertStringContainsString( 'conversation_id=1', $items[0]['url'] );
		$this->assertStringContainsString( '_wpnonce=abc123', $items[0]['url'] );
	}

	/**
	 * Empty titles get a placeholder, markup is stripped, rows without an id are skipped.
	 */
	public function test_recent_questions_cleans_titles(): void {
		$chat  = $this->chat_with(
			array(
				(object) array(
					'id'    => 4,
					'title' => '',
				),
				(object) array(
					'id'    => 5,
					'title' => '<b>Bold</b> question',
				),
				(object) array( 'title' => 'No id' ),
			)
		);
		$items = Dashboard_Data::recent_questions( $chat, 1, 'n' );

		$this->assertCount( 2, $items );
		$this->assertSame( 'Untitled conversation', $items[0]['title'] );
		$this->assertSame( 'Bold question', $items[1]['title'] );
	}

	/**
	 * No conversations, or a failing store, gives an empty list for the empty state.
	 */
	public function test_recent_questions_empty_and_failure(): void {
		$this->assertSame( array(), Dashboard_Data::recent_questions( $this->chat_with( array() ), 1, 'n' ) );

		$broken = new class() {
			/**
			 * A store that throws.
			 *
			 * @throws \RuntimeException Always.
			 */
			public function get_conversations() {
				throw new \RuntimeException( 'no table' );
			}
		};
		$this->assertSame( array(), Dashboard_Data::recent_questions( $broken, 1, 'n' ) );
	}

	/**
	 * A platform that needs no credentials (WooCommerce, forms) is connected while it is registered; keyed ones still need their key.
	 */
	public function test_platform_rows_count_keyless_platforms_as_connected(): void {
		$GLOBALS['specflux_mac_test_filters']['specflux_mac_platforms'] = static function ( $platforms ) {
			$platforms['woocommerce'] = array(
				'slug'  => 'woocommerce',
				'label' => 'WooCommerce sales',
				'auth'  => 'none',
				'tab'   => true,
			);
			$platforms['forms']       = array(
				'slug'  => 'forms',
				'label' => 'Form entries',
				'auth'  => 'none',
			);
			return $platforms;
		};
		Platform_Registry::reset();

		$rows = array_column( Dashboard_Data::platform_rows( new Credential_Manager() ), null, 'slug' );

		$this->assertTrue( $rows['woocommerce']['connected'], 'No credentials needed, so the Connections card must not say Not connected.' );
		$this->assertTrue( $rows['forms']['connected'] );
		$this->assertFalse( $rows['ga4']['connected'], 'A sign-in platform with no stored sign-in stays not connected.' );
		$this->assertFalse( $rows['clarity']['connected'] );
	}

	/**
	 * The Dashboard page's Connections card keeps every connected platform and at most three suggestions, Google Analytics 4 and Search Console first.
	 */
	public function test_connection_card_shows_connected_and_three_suggestions(): void {
		$row  = static function ( $slug, $connected ) {
			return array(
				'slug'      => $slug,
				'connected' => $connected,
			);
		};
		$rows = array(
			$row( 'clarity', false ),
			$row( 'mailchimp', false ),
			$row( 'gsc', true ),
			$row( 'zeta', false ),
			$row( 'ga4', false ),
			$row( 'woocommerce', true ),
			$row( 'alpha', false ),
		);

		$card = Dashboard_Data::connection_card_rows( $rows );

		$this->assertSame( array( 'gsc', 'woocommerce', 'ga4', 'clarity', 'mailchimp' ), array_column( $card['rows'], 'slug' ), 'Connected first in registry order, then ga4, clarity, then the rest in registry order.' );
		$this->assertSame( 7, $card['total'] );
		$this->assertSame( 2, $card['hidden'] );

		$none = Dashboard_Data::connection_card_rows( array( $row( 'zeta', false ), $row( 'gsc', false ), $row( 'ga4', false ), $row( 'clarity', false ), $row( 'alpha', false ) ) );
		$this->assertSame( array( 'ga4', 'gsc', 'clarity' ), array_column( $none['rows'], 'slug' ), 'With nothing connected, Google Analytics 4 and Search Console lead.' );

		$all = Dashboard_Data::connection_card_rows( array( $row( 'ga4', true ), $row( 'gsc', true ) ) );
		$this->assertCount( 2, $all['rows'] );
		$this->assertSame( 0, $all['hidden'] );
	}

	/**
	 * The card on the real registry is far shorter than the registry and the page links to the Connections page.
	 */
	public function test_connection_card_is_short_on_the_real_registry(): void {
		Platform_Registry::reset();
		$rows = Dashboard_Data::platform_rows( new Credential_Manager() );
		$card = Dashboard_Data::connection_card_rows( $rows );

		$suggested = array_filter( $card['rows'], static fn( $r ) => ! $r['connected'] );
		$this->assertLessThanOrEqual( 3, count( $suggested ) );
		$this->assertSame( count( $rows ) - count( $card['rows'] ), $card['hidden'] );

		$view = (string) file_get_contents( dirname( __DIR__, 2 ) . '/admin/views/dashboard.php' );
		$this->assertStringContainsString( 'See all connections', $view );
		$this->assertStringContainsString( "\$specflux_mac_card['rows']", $view );
	}

	/**
	 * A saved key the service last rejected is not shown as connected.
	 */
	public function test_platform_rows_do_not_count_a_rejected_key(): void {
		global $mock_options;

		$creds = new class() extends Credential_Manager {
			/**
			 * Every platform has a stored credential.
			 *
			 * @param string $platform Platform slug.
			 * @return bool
			 */
			public function has_credentials( $platform ) {
				return true;
			}
		};

		$rows = array_column( Dashboard_Data::platform_rows( $creds ), null, 'slug' );
		$this->assertTrue( $rows['clarity']['connected'] );

		$mock_options['specflux_mac_last_test_clarity'] = array(
			'success' => false,
			'message' => 'Rejected',
			'time'    => 1,
		);
		$rows = array_column( Dashboard_Data::platform_rows( $creds ), null, 'slug' );
		$this->assertFalse( $rows['clarity']['connected'] );
	}
}
