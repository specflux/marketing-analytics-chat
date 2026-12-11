<?php
/**
 * Dashboard Abilities
 *
 * Registers `marketing-analytics/propose-dashboard`: the assistant's way to suggest a
 * dashboard for a goal. It is annotated read-only because it creates nothing: it returns
 * the proposed tiles and a pending action the chat shows as a "Create dashboard" button.
 * The dashboard exists only after the user clicks it (see Dashboard_Proposer::apply()).
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Abilities;

use Specflux_Marketing_Analytics\Dashboard\Dashboard_Proposer;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Range;
use Specflux_Marketing_Analytics\Utils\Permission_Manager;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Registers the dashboard abilities.
 */
class Dashboard_Abilities {

	/**
	 * Proposer.
	 *
	 * @var Dashboard_Proposer
	 */
	private $proposer;

	/**
	 * Constructor.
	 *
	 * @param Dashboard_Proposer|null $proposer Proposer.
	 */
	public function __construct( ?Dashboard_Proposer $proposer = null ) {
		$this->proposer = $proposer ?? new Dashboard_Proposer();
	}

	/**
	 * Register the abilities.
	 */
	public function register() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		wp_register_ability(
			'marketing-analytics/propose-dashboard',
			array(
				'label'               => __( 'Propose Dashboard', 'specflux-marketing-analytics-chat' ),
				'description'         => __( 'Proposes a dashboard of tiles for a goal such as "ad spend" or "my store this month", using only the data sources connected on this site. Use it when the user asks you to build, make or set up a dashboard. It creates nothing: the user sees a Create dashboard button and nothing exists until they click it. If no connected source can answer the goal it says so and lists what could be built instead; relay that plainly and do not invent tiles.', 'specflux-marketing-analytics-chat' ),
				'category'            => 'marketing-analytics',
				'input_schema'        => array(
					'type'       => 'object',
					'properties' => array(
						'goal'  => array(
							'type'        => 'string',
							'description' => 'What the dashboard is for, in the user\'s words, for example "ad spend" or "my store this month".',
							'maxLength'   => 200,
						),
						'range' => array(
							'type'        => 'string',
							'description' => 'Optional period for every tile: 7d, 30d, 90d, mtd (this month so far) or last_month. Default: taken from the goal, else 30d.',
							'enum'        => Dashboard_Range::PRESETS,
						),
					),
					'required'   => array( 'goal' ),
				),
				'execute_callback'    => array( $this, 'execute_propose_dashboard' ),
				'permission_callback' => array( Abilities_Registrar::class, 'can_access' ),
				'meta'                => array(
					'annotations' => array(
						'readonly'    => true,
						'destructive' => false,
						'idempotent'  => false,
					),
				),
			)
		);
	}

	/**
	 * Execute propose-dashboard.
	 *
	 * @param array $args Tool arguments.
	 * @return array Tool result.
	 */
	public function execute_propose_dashboard( $args = array() ) {
		return Ability_Response::tool(
			function () use ( $args ) {
				if ( ! Permission_Manager::can_access_plugin() ) {
					throw new \Exception( esc_html__( 'Insufficient permissions.', 'specflux-marketing-analytics-chat' ) );
				}

				$args = (array) $args;
				$goal = isset( $args['goal'] ) && is_string( $args['goal'] ) ? $args['goal'] : '';
				if ( '' === trim( $goal ) ) {
					throw new \Exception( esc_html__( 'Say what the dashboard is for.', 'specflux-marketing-analytics-chat' ) );
				}

				return $this->proposer->propose_for_chat( $goal, $args['range'] ?? '' );
			}
		);
	}
}
