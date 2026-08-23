<?php
/**
 * SenroFlux stage-1 spike: resumable N-round tool loop.
 *
 * LOCAL DEV ONLY (branch spike/senroflux-loop). This is the throwaway
 * prototype behind SPEC-SENROFLUX.md stage 1 / map ticket 10 — its job is to
 * find out what breaks when a multi-round agent loop survives admin-ajax
 * request boundaries inside MAC before anything is built in senroflux/.
 *
 * Design under test (S4 sketch):
 *  - Conversation state = AI Client Message DTOs persisted via toArray() in a
 *    TRANSIENT keyed by conversation id; rehydration via Message::fromArray().
 *  - One admin-ajax request runs UP TO self::MAX_ROUNDS model turns.
 *  - Tools are executed check_permissions()-first so an approval_required
 *    verdict (Agent Safety gate) can PARK the loop instead of being masked by
 *    WP_Ability::execute()'s generic invalid-permissions error.
 *  - A parked loop stores the approval id + the un-run call queue; the next
 *    send_message resumes: re-checks permissions (the human grant now exists),
 *    executes, drains the queue, then continues making model turns.
 *
 * @package Specflux_Marketing_Analytics
 */

namespace Specflux_Marketing_Analytics\Chat;

use WP_Error;
use Specflux_Marketing_Analytics\Utils\Logger;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\UserMessage;
use WordPress\AiClient\Tools\DTO\FunctionResponse;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit;

/**
 * Resumable multi-round loop over the WordPress AI Client.
 */
class Loop_Runner {

	/**
	 * Hard cap on MODEL TURNS per run (across all requests).
	 */
	const MAX_ROUNDS = 5;

	/**
	 * Transient lifetime for loop state.
	 */
	const STATE_TTL = HOUR_IN_SECONDS;

	/**
	 * Transient key prefix.
	 */
	const TRANSIENT_PREFIX = 'senroflux_spike_loop_';

	/**
	 * LLM provider (WP_AI_Provider).
	 *
	 * @var WP_AI_Provider
	 */
	private $provider;

	/**
	 * MCP client (used only for tool listing).
	 *
	 * @var MCP_Client
	 */
	private $mcp_client;

	/**
	 * Constructor.
	 *
	 * @param WP_AI_Provider $provider   AI provider.
	 * @param MCP_Client     $mcp_client Tool source.
	 */
	public function __construct( $provider, $mcp_client ) {
		$this->provider   = $provider;
		$this->mcp_client = $mcp_client;
	}

	/**
	 * Start a fresh loop or resume a parked one for this conversation.
	 *
	 * @param int         $conversation_id Conversation ID.
	 * @param string|null $user_text       New user text (ignored when resuming).
	 * @param array       $tools           Tool definitions for every round.
	 * @return array|WP_Error Status array:
	 *   ['status'=>'completed','content'=>string,'rounds'=>int] or
	 *   ['status'=>'paused','approval_id'=>string,'tool_name'=>string,'rounds'=>int].
	 */
	public function start_or_resume( int $conversation_id, ?string $user_text, array $tools = array() ) {
		$state   = $this->load_state( $conversation_id );
		$resumed = null !== $state;

		if ( ! $resumed ) {
			if ( null === $user_text || '' === $user_text ) {
				return new WP_Error( 'loop_no_input', __( 'No user text to start the loop.', 'specflux-marketing-analytics-chat' ) );
			}
			$state = array(
				'messages' => array(
					// Round-trip through the DTO contract from the very first message:
					// construct -> toArray() (persisted shape) -> fromArray() (rehydrated).
					Message::fromArray(
						(new UserMessage( array( new MessagePart( $user_text ) ) ))->toArray()
					)->toArray(),
				),
				'rounds'   => 0,
				'pending'  => null,
			);
		}

		$history = array_map(
			static fn( array $a ): Message => Message::fromArray( $a ),
			$state['messages']
		);

		while ( true ) {
			// ---- Drain a parked approval first ---------------------------------
			if ( ! empty( $state['pending'] ) ) {
				$pending = $state['pending'];
				$outcome = $this->execute_tool( $pending['tool_name'], $pending['args'] );

				if ( is_array( $outcome ) && 'approval_required' === $outcome['kind'] ) {
					// Still parked: the human hasn't approved yet (or grant expired).
					$this->save_state( $conversation_id, $history, $state );
					return array(
						'status'      => 'paused',
						'approval_id' => $outcome['approval_id'],
						'tool_name'   => $pending['tool_name'],
						'rounds'      => (int) $state['rounds'],
					);
				}

				// Grant exists (or a terminal denial): append the tool result and drain the queue.
				$history[]        = $this->function_response_message( $pending['tool_call_id'], $pending['tool_name'], $outcome );
				$state['pending'] = null;

				foreach ( (array) ( $pending['remaining'] ?? array() ) as $call ) {
					$step = $this->process_call( $conversation_id, $history, $state, $call );
					if ( null !== $step ) {
						return $step; // re-parked mid-queue.
					}
				}

				$this->save_state( $conversation_id, $history, $state );
			}

			// ---- Next model turn ------------------------------------------------
			if ( ++$state['rounds'] > self::MAX_ROUNDS ) {
				--$state['rounds'];
				$this->save_state( $conversation_id, $history, $state );
				return array(
					'status'  => 'completed',
					/* translators: %d: round cap */
					'content' => sprintf( __( '[senroflux spike] Round cap (%d) reached without a final answer.', 'specflux-marketing-analytics-chat' ), self::MAX_ROUNDS ),
					'rounds'  => (int) $state['rounds'],
				);
			}

			$response = $this->provider->send_message_objects( $history, $tools );
			if ( is_wp_error( $response ) ) {
				return $response;
			}

			$model_message = $response['message'];
			$history[]     = $model_message;
			$this->save_state( $conversation_id, $history, $state );

			$calls = $this->extract_calls( $model_message );

			if ( empty( $calls ) ) {
				$text = implode(
					"\n\n",
					array_filter(
						array_map(
							static function ( $part ) {
								return (string) ( method_exists( $part, 'getText' ) ? ( $part->getText() ?? '' ) : '' );
							},
							$model_message->getParts()
						)
					)
				);
				return array(
					'status'  => 'completed',
					'content' => '' !== $text ? $text : __( '[senroflux spike] Model returned an empty response.', 'specflux-marketing-analytics-chat' ),
					'rounds'  => (int) $state['rounds'],
				);
			}

			// Process this round's calls in order; park on the first approval.
			for ( $i = 0, $n = count( $calls ); $i < $n; $i++ ) {
				$step = $this->process_call( $conversation_id, $history, $state, $calls[ $i ], array_slice( $calls, $i + 1 ) );
				if ( null !== $step ) {
					return $step; // parked on an approval.
				}
			}
		}
	}

	/**
	 * Run one tool call through the permission-first seam.
	 *
	 * Either appends a function-response message to history and returns null,
	 * or parks the call (with any remaining sibling calls) in the loop state
	 * and returns a paused status array.
	 *
	 * @param int                 $conversation_id Conversation ID.
	 * @param list<Message>       $history  Loop history (mutated).
	 * @param array<string,mixed> $state    Loop state (mutated).
	 * @param array<string,mixed> $call     ['id','name','args'].
	 * @param list<array>         $remaining Sibling calls queued after this one.
	 * @return array|null Null to continue, or a paused status array.
	 */
	private function process_call( int $conversation_id, array &$history, array &$state, array $call, array $remaining = array() ) {
		$outcome = $this->execute_tool( $call['name'], $call['args'] );

		if ( is_array( $outcome ) && 'approval_required' === $outcome['kind'] ) {
			$state['pending'] = array(
				'approval_id'  => $outcome['approval_id'],
				'tool_name'    => $call['name'],
				'tool_call_id' => $call['id'],
				'args'         => $call['args'],
				'remaining'    => $remaining,
			);
			$this->save_state( $conversation_id, $history, $state );

			Logger::debug( 'Loop_Runner: parked on approval ' . $outcome['approval_id'] );

			return array(
				'status'      => 'paused',
				'approval_id' => $outcome['approval_id'],
				'tool_name'   => $call['name'],
				'rounds'      => (int) $state['rounds'],
			);
		}

		$history[] = $this->function_response_message( $call['id'] ?? null, $call['name'], $outcome );
		$this->save_state( $conversation_id, $history, $state );

		return null;
	}

	/**
	 * Permission-first execution seam (the whole point of the spike): never
	 * call WP_Ability::execute() blind, because core masks the gate's rich
	 * WP_Error behind a generic ability_invalid_permissions doing-it-wrong.
	 *
	 * @param string     $tool_name Ability name (wpab__ form or raw).
	 * @param mixed|null $args      Call arguments.
	 * @return array ['kind'=>'result'|'error'|'approval_required', ...]
	 */
	private function execute_tool( string $tool_name, $args ) {
		$ability_name = $this->ability_name_from_function( $tool_name );
		$ability      = function_exists( 'wp_get_ability' ) ? wp_get_ability( $ability_name ) : null;

		if ( ! $ability instanceof \WP_Ability ) {
			return array(
				'kind'    => 'error',
				'content' => 'Error: unknown tool ' . $ability_name,
			);
		}

		$input = ( is_array( $args ) && ! empty( $args ) ) ? $args : null;

		$permission = $ability->check_permissions( $input );

		if ( true !== $permission ) {
			if ( is_wp_error( $permission ) && 'approval_required' === $permission->get_error_code() ) {
				$data = $permission->get_error_data();
				return array(
					'kind'        => 'approval_required',
					'approval_id' => (string) ( is_array( $data ) ? ( $data['approval_id'] ?? '' ) : '' ),
				);
			}

			$message = is_wp_error( $permission )
				? $permission->get_error_message()
				: __( 'Permission denied.', 'specflux-marketing-analytics-chat' );

			return array(
				'kind'    => 'error',
				'content' => 'Error: permission denied for ' . $ability_name . ': ' . $message,
			);
		}

		$result = $ability->execute( $input );

		if ( is_wp_error( $result ) ) {
			return array(
				'kind'    => 'error',
				'content' => 'Error: ' . $result->get_error_message(),
			);
		}

		return array(
			'kind'    => 'result',
			'content' => is_string( $result ) ? $result : wp_json_encode( $result ),
		);
	}

	/**
	 * Build one UserMessage carrying a FunctionResponse part.
	 *
	 * @param string|null $call_id Function call id.
	 * @param string      $name    Ability name (raw).
	 * @param array       $outcome execute_tool() outcome.
	 * @return UserMessage
	 */
	private function function_response_message( ?string $call_id, string $name, array $outcome ): UserMessage {
		$content = 'result' === $outcome['kind']
			? (array) json_decode( (string) $outcome['content'], true )
			: $outcome['content'];

		return new UserMessage(
			array(
				new MessagePart(
					new FunctionResponse(
						$call_id ?? 'unknown',
						$name,
						is_array( $content ) ? $content : (string) $content
					)
				),
			)
		);
	}

	/**
	 * Pull function-call parts out of a model message.
	 *
	 * @param object $message ModelMessage.
	 * @return list<array{id:?string,name:string,args:mixed}>
	 */
	private function extract_calls( $message ): array {
		$calls = array();
		foreach ( $message->getParts() as $part ) {
			$function_call = $part->getFunctionCall();
			if ( $function_call instanceof \WordPress\AiClient\Tools\DTO\FunctionCall ) {
				$calls[] = array(
					'id'   => $function_call->getId(),
					'name' => (string) $function_call->getName(),
					'args' => $function_call->getArgs(),
				);
			}
		}
		return $calls;
	}

	/**
	 * Map a provider function name back onto an ability name.
	 *
	 * @param string $function_name e.g. wpab__agsafe-smoke__blocked.
	 * @return string e.g. agsafe-smoke/blocked.
	 */
	private function ability_name_from_function( string $function_name ): string {
		if ( str_starts_with( $function_name, WP_AI_Provider::FUNCTION_PREFIX ) ) {
			$function_name = substr( $function_name, strlen( WP_AI_Provider::FUNCTION_PREFIX ) );
		}
		return str_replace( '__', '/', $function_name );
	}

	/**
	 * Load loop state for a conversation.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @return array<string,mixed>|null
	 */
	private function load_state( int $conversation_id ): ?array {
		$raw = get_transient( self::TRANSIENT_PREFIX . $conversation_id );
		if ( ! is_array( $raw ) || empty( $raw['messages'] ) || ! is_array( $raw['messages'] ) ) {
			return null;
		}
		return $raw;
	}

	/**
	 * Persist loop state (DTO arrays) keyed by conversation.
	 *
	 * @param int                 $conversation_id Conversation ID.
	 * @param list<Message>       $history         History objects.
	 * @param array<string,mixed> $state           Rest of the state.
	 * @return void
	 */
	private function save_state( int $conversation_id, array $history, array $state ): void {
		$state['messages'] = array_map(
			static fn( Message $m ): array => $m->toArray(),
			$history
		);
		set_transient( self::TRANSIENT_PREFIX . $conversation_id, $state, self::STATE_TTL );
	}
}
