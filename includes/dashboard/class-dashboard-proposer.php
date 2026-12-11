<?php
/**
 * Dashboard Proposer
 *
 * Turns a goal in the user's words ("ad spend", "my store this month") into a tile
 * list, using only the data sources this site can answer from right now.
 *
 * How it decides:
 * 1. Templates that fit. A template fits when the goal shares a keyword with it (the
 *    five built-in templates have keyword lists below; a template another plugin adds is
 *    matched on the words of its title and description). Its tiles are used with
 *    Dashboard_Templates::build( $id, true ), which leaves out every tile whose source is
 *    not available, so a proposal never contains a "Not connected" tile.
 * 2. Sources that fit. An available source whose label or description shares a word with
 *    the goal is added (one tile, as a number when it can be one).
 * 3. A goal with no topic words at all ("a dashboard") gets the Overview template.
 * 4. A goal that matches nothing available gets an honest empty proposal, with what the
 *    site can build instead. It never pads a proposal with tiles that do not answer it.
 *
 * The proposal is only data. Nothing is created until the user clicks Apply; apply() then
 * checks the capability and runs every tile through Tile_Service::validate() again (via
 * Dashboard_Layout::sanitize()), so a stored proposal that was changed after it was made
 * creates nothing.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Dashboard;

use Specflux_Marketing_Analytics\Chat\Pending_Actions;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;
use WP_Error;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Proposes dashboards and creates them on Apply.
 */
class Dashboard_Proposer {

	/**
	 * Pending action type (the suffix of the `specflux_mac_apply_chat_action_` filter).
	 */
	const ACTION_TYPE = 'create_dashboard';

	/**
	 * Most tiles in one proposal.
	 */
	const MAX_TILES = 12;

	/**
	 * Words that name a topic, per built-in template.
	 */
	const TOPICS = array(
		'overview'    => array( 'overview', 'traffic', 'visitor', 'session', 'audience', 'website', 'site', 'analytic', 'general', 'everything', 'summary' ),
		'store'       => array( 'store', 'shop', 'sale', 'order', 'revenue', 'product', 'ecommerce', 'checkout', 'purchase', 'woocommerce', 'income', 'cart', 'funnel' ),
		'content_seo' => array( 'seo', 'search', 'keyword', 'query', 'ranking', 'impression', 'content', 'page', 'speed', 'vital', 'blog' ),
		'leads'       => array( 'lead', 'form', 'entry', 'enquiry', 'inquiry', 'signup', 'contact', 'submission' ),
		'donations'   => array( 'donation', 'donor', 'giving', 'fundraising', 'givewp', 'charity', 'nonprofit' ),
	);

	/**
	 * Words that carry no topic.
	 */
	const STOP_WORDS = array(
		'the',
		'and',
		'for',
		'with',
		'about',
		'build',
		'make',
		'create',
		'show',
		'give',
		'want',
		'need',
		'please',
		'can',
		'you',
		'dashboard',
		'dashboards',
		'report',
		'view',
		'that',
		'this',
		'last',
		'past',
		'month',
		'week',
		'day',
		'days',
		'year',
		'quarter',
		'from',
		'into',
		'all',
		'our',
		'your',
		'mine',
		'how',
		'what',
		'where',
		'new',
		'one',
		'some',
		'its',
		'are',
		'was',
		'tile',
		'tiles',
		'chart',
		'number',
		'numbers',
		'data',
		'stat',
		'stats',
	);

	/**
	 * Templates.
	 *
	 * @var Dashboard_Templates
	 */
	private $templates;

	/**
	 * Validator.
	 *
	 * @var Tile_Service
	 */
	private $service;

	/**
	 * Storage.
	 *
	 * @var Dashboard_Store
	 */
	private $store;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Templates|null $templates Templates.
	 * @param Tile_Service|null        $service   Validator.
	 * @param Dashboard_Store|null     $store     Storage.
	 */
	public function __construct( ?Dashboard_Templates $templates = null, ?Tile_Service $service = null, ?Dashboard_Store $store = null ) {
		$this->service   = $service ?? new Tile_Service();
		$this->templates = $templates ?? new Dashboard_Templates( $this->service );
		$this->store     = $store ?? new Dashboard_Store();
	}

	/**
	 * Hook the apply handler.
	 *
	 * The chat only tells the assistant about Apply buttons when this filter is true, and this plugin
	 * now proposes dashboards, so it is.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_filter( 'specflux_mac_apply_chat_action_' . self::ACTION_TYPE, array( $this, 'apply' ), 10, 3 );
		add_filter( 'specflux_mac_chat_actions_enabled', '__return_true' );
	}

	/**
	 * Make a proposal.
	 *
	 * @param mixed $goal  The goal in the user's words.
	 * @param mixed $range Optional preset the assistant chose (7d, 30d, 90d, mtd, last_month).
	 * @return array { goal, title, range, layout (clean layout, or null when empty), tiles: list of { title, source, shape }, message, suggestions }
	 */
	public function propose( $goal, $range = '' ) {
		$goal   = is_string( $goal ) ? trim( sanitize_text_field( $goal ) ) : '';
		$words  = self::words( $goal );
		$preset = self::range_for( $goal, $range );

		$tiles = array();
		$seen  = array();
		$add   = static function ( array $tile ) use ( &$tiles, &$seen ) {
			$key = $tile['source'] . '|' . $tile['shape'] . '|' . wp_json_encode( $tile['args'] ?? array() );
			if ( isset( $seen[ $key ] ) || count( $tiles ) >= self::MAX_TILES ) {
				return;
			}
			$seen[ $key ] = true;
			$tiles[]      = $tile;
		};

		$topic_words = $words;
		$matched     = array();
		$covered     = array();

		foreach ( Dashboard_Templates::all() as $id => $template ) {
			if ( empty( $topic_words ) ? Dashboard_Templates::OVERVIEW !== $id : ! $this->template_fits( $template, $topic_words ) ) {
				continue;
			}

			$layout = $this->templates->build( $id, true );
			if ( is_wp_error( $layout ) ) {
				continue;
			}

			$matched[] = $template['title'];
			$covered   = array_merge( $covered, self::TOPICS[ $id ] ?? self::words( $template['id'] . ' ' . $template['title'] . ' ' . $template['description'] ) );
			foreach ( $layout['tiles'] as $tile ) {
				$add( $tile );
			}
		}

		// Words no template covered ('email', 'spend') can still match a source of their own.
		foreach ( $this->sources_that_fit( array_values( array_diff( $topic_words, $covered ) ) ) as $tile ) {
			$add( $tile );
		}

		if ( empty( $tiles ) ) {
			return array(
				'goal'        => $goal,
				'title'       => '',
				'range'       => $preset,
				'layout'      => null,
				'tiles'       => array(),
				'message'     => __( 'None of the data sources connected on this site can answer that, so there is nothing to propose. Nothing was created.', 'specflux-marketing-analytics-chat' ),
				'suggestions' => $this->suggestions(),
			);
		}

		$layout          = Dashboard_Layout::defaults();
		$layout['range'] = array( 'preset' => $preset );
		$layout['tiles'] = $tiles;

		// The same checks a saved layout gets: an unknown source, a shape it lacks or bad arguments stop the proposal.
		$clean = Dashboard_Layout::sanitize( $layout, array(), $this->service );
		if ( is_wp_error( $clean ) ) {
			return array(
				'goal'        => $goal,
				'title'       => '',
				'range'       => $preset,
				'layout'      => null,
				'tiles'       => array(),
				'message'     => $clean->get_error_message(),
				'suggestions' => $this->suggestions(),
			);
		}

		return array(
			'goal'        => $goal,
			'title'       => $this->title( $goal, $matched ),
			'range'       => $preset,
			'layout'      => $clean,
			'tiles'       => $this->describe( $clean ),
			'message'     => '',
			'suggestions' => array(),
		);
	}

	/**
	 * Propose, and record the proposal as a pending action the chat shows as an Apply button.
	 *
	 * @param mixed $goal  Goal.
	 * @param mixed $range Optional preset.
	 * @return array What the ability returns: proposal, proposed_action (when there is one) and a message for the assistant.
	 */
	public function propose_for_chat( $goal, $range = '' ) {
		$proposal = $this->propose( $goal, $range );

		if ( empty( $proposal['tiles'] ) ) {
			return array(
				'proposal'    => null,
				'message'     => $proposal['message'],
				'suggestions' => $proposal['suggestions'],
			);
		}

		$labels = array_column( array_slice( $proposal['tiles'], 0, 4 ), 'title' );
		$action = Pending_Actions::create(
			array(
				'type'       => self::ACTION_TYPE,
				'label'      => __( 'Create dashboard', 'specflux-marketing-analytics-chat' ),
				'summary'    => sprintf(
					/* translators: 1: dashboard name, 2: number of tiles, 3: the first tile names. */
					_n( 'Create the dashboard "%1$s" with %2$d tile: %3$s', 'Create the dashboard "%1$s" with %2$d tiles: %3$s', count( $proposal['tiles'] ), 'specflux-marketing-analytics-chat' ),
					$proposal['title'],
					count( $proposal['tiles'] ),
					implode( ', ', $labels ) . ( count( $proposal['tiles'] ) > 4 ? '…' : '' )
				),
				'payload'    => array(
					'title'  => $proposal['title'],
					'layout' => $proposal['layout'],
				),
				'capability' => Permission_Manager::get_capability(),
			)
		);

		$out = array(
			'proposal' => array(
				'title' => $proposal['title'],
				'range' => $proposal['range'],
				'tiles' => $proposal['tiles'],
			),
			'message'  => 'Nothing has been created. The user must click Create dashboard to make it.',
		);

		if ( ! empty( $action['id'] ) ) {
			$out['proposed_action'] = $action;
		} else {
			$out['message'] = 'This proposal could not be saved for approval, so nothing can be applied. Describe it to the user instead.';
		}

		return $out;
	}

	/**
	 * Create the dashboard when the user clicks Apply.
	 *
	 * Hooked to `specflux_mac_apply_chat_action_create_dashboard`. The payload is the server-side record, never the
	 * browser's, and it is checked again here as if it were untrusted.
	 *
	 * @param array|bool|WP_Error|null $result  Result from an earlier handler.
	 * @param mixed                    $payload Payload stored with the action.
	 * @param array                    $record  Action record.
	 * @return array|bool|WP_Error|null
	 */
	public function apply( $result, $payload, $record = array() ) {
		unset( $record );

		if ( null !== $result ) {
			return $result;
		}

		if ( ! Permission_Manager::can_access_plugin() ) {
			return new WP_Error( 'forbidden', __( 'You do not have permission to change dashboards.', 'specflux-marketing-analytics-chat' ) );
		}

		$title = is_array( $payload ) && isset( $payload['title'] ) && is_string( $payload['title'] ) ? trim( sanitize_text_field( $payload['title'] ) ) : '';
		if ( '' === $title || ! is_array( $payload['layout'] ?? null ) ) {
			return new WP_Error( 'invalid_proposal', __( 'This proposal is not valid, so no dashboard was created.', 'specflux-marketing-analytics-chat' ) );
		}

		// No tile is trusted: each one passes Tile_Service::validate() again, and one bad tile refuses the lot.
		$clean = Dashboard_Layout::sanitize( $payload['layout'], array(), $this->service );
		if ( is_wp_error( $clean ) ) {
			return new WP_Error(
				'invalid_proposal',
				sprintf(
					/* translators: %s: the reason one tile was refused. */
					__( 'No dashboard was created: %s', 'specflux-marketing-analytics-chat' ),
					$clean->get_error_message()
				)
			);
		}

		if ( empty( $clean['tiles'] ) ) {
			return new WP_Error( 'invalid_proposal', __( 'This proposal has no tiles, so no dashboard was created.', 'specflux-marketing-analytics-chat' ) );
		}

		$id = $this->store->create( $title, $clean );
		if ( is_wp_error( $id ) ) {
			return $id;
		}

		return array(
			'message' => sprintf(
				/* translators: %s: dashboard name. */
				__( 'Created "%s".', 'specflux-marketing-analytics-chat' ),
				$title
			),
			'url'     => admin_url( 'admin.php?page=specflux-mac&dashboard=' . (int) $id ),
		);
	}

	/**
	 * Lower-case topic words of a text, with simple plurals folded (sales and sale are one word).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function words( $text ) {
		if ( ! preg_match_all( '/[a-z0-9]+/', strtolower( (string) $text ), $found ) ) {
			return array();
		}

		$out = array();
		foreach ( $found[0] as $word ) {
			if ( strlen( $word ) < 3 || in_array( $word, self::STOP_WORDS, true ) ) {
				continue;
			}
			$folded = ( strlen( $word ) > 3 && 's' === substr( $word, -1 ) && 'ss' !== substr( $word, -2 ) ) ? substr( $word, 0, -1 ) : $word;
			if ( ! in_array( $folded, self::STOP_WORDS, true ) ) {
				$out[] = $folded;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * The period a goal asks for.
	 *
	 * @param string $goal  Goal text.
	 * @param mixed  $range A preset the assistant passed.
	 * @return string A Dashboard_Range preset.
	 */
	public static function range_for( $goal, $range = '' ) {
		if ( is_string( $range ) && in_array( $range, Dashboard_Range::PRESETS, true ) ) {
			return $range;
		}

		$goal = strtolower( (string) $goal );

		if ( preg_match( '/last month|previous month/', $goal ) ) {
			return 'last_month';
		}
		if ( preg_match( '/this month|month to date|month so far/', $goal ) ) {
			return 'mtd';
		}
		if ( preg_match( '/quarter|90 days/', $goal ) ) {
			return '90d';
		}
		if ( preg_match( '/this week|last week|past week|7 days|weekly/', $goal ) ) {
			return '7d';
		}

		return Dashboard_Range::DEFAULT_PRESET;
	}

	/**
	 * Whether a template is about the goal's topic words.
	 *
	 * @param array    $template Template entry.
	 * @param string[] $words    Goal topic words.
	 * @return bool
	 */
	private function template_fits( array $template, array $words ) {
		$keywords = self::TOPICS[ $template['id'] ] ?? self::words( $template['id'] . ' ' . $template['title'] . ' ' . $template['description'] );

		return ! empty( array_intersect( $words, $keywords ) );
	}

	/**
	 * Tiles for available sources whose label or description shares a word with the goal.
	 *
	 * @param string[] $words Goal topic words.
	 * @return array Raw tiles.
	 */
	private function sources_that_fit( array $words ) {
		if ( empty( $words ) ) {
			return array();
		}

		$tiles = array();
		foreach ( Tile_Source_Registry::all() as $source ) {
			if ( ! Tile_Source_Registry::is_available( $source ) ) {
				continue;
			}

			$about = self::words( $source['label'] . ' ' . $source['description'] . ' ' . $source['group'] );
			if ( empty( array_intersect( $words, $about ) ) ) {
				continue;
			}

			$shape   = in_array( Tile_Payload::SHAPE_KPI, $source['shapes'], true ) ? Tile_Payload::SHAPE_KPI : $source['shapes'][0];
			$tile    = array(
				'source'  => $source['id'],
				'shape'   => $shape,
				'args'    => array(),
				'ability' => '',
				'title'   => '',
				'size'    => Dashboard_Layout::default_size( $shape ),
				'range'   => null,
				'compare' => null,
			);
			$tiles[] = $tile;
		}

		return $tiles;
	}

	/**
	 * What the site can build, for an honest "I can't do that, but I can do this".
	 *
	 * @return string[] Template titles that have data to show.
	 */
	private function suggestions() {
		$titles = array();
		foreach ( Dashboard_Templates::all() as $template ) {
			if ( ! Dashboard_Templates::is_ready( $template ) ) {
				continue;
			}

			$built = $this->templates->build( $template['id'], true );
			if ( ! is_wp_error( $built ) ) {
				$titles[] = $template['title'];
			}
		}

		return $titles;
	}

	/**
	 * Name of the dashboard: the goal in the user's words, else the matching template names.
	 *
	 * @param string   $goal    Goal.
	 * @param string[] $matched Titles of the templates used.
	 * @return string
	 */
	private function title( $goal, array $matched ) {
		$title = '' !== $goal ? ucfirst( $goal ) : implode( ' and ', $matched );
		$title = '' !== $title ? $title : __( 'New dashboard', 'specflux-marketing-analytics-chat' );

		return function_exists( 'mb_substr' ) ? mb_substr( $title, 0, Dashboard_Store::MAX_TITLE ) : substr( $title, 0, Dashboard_Store::MAX_TITLE );
	}

	/**
	 * Tiles as the assistant and the user read them.
	 *
	 * @param array $layout Clean layout.
	 * @return array List of { title, source, shape }.
	 */
	private function describe( array $layout ) {
		$out = array();
		foreach ( $layout['tiles'] as $tile ) {
			$source = Tile_Source_Registry::get( (string) $tile['source'] );
			$out[]  = array(
				'title'  => '' !== (string) $tile['title'] ? $tile['title'] : ( null === $source ? (string) $tile['source'] : $source['label'] ),
				'source' => $tile['source'],
				'shape'  => $tile['shape'],
			);
		}

		return $out;
	}
}
