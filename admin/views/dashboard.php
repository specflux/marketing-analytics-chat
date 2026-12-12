<?php
/**
 * Dashboard Page Template
 *
 * @package Specflux_Marketing_Analytics
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Specflux_Marketing_Analytics\Admin\Connection_Promoter;
use Specflux_Marketing_Analytics\Admin\Dashboard_Data;
use Specflux_Marketing_Analytics\Admin\Ui_Kit;
use Specflux_Marketing_Analytics\Chat\Chat_Manager;
use Specflux_Marketing_Analytics\Credentials\Credential_Manager;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_First_Visit;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Page;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Strings;
use Specflux_Marketing_Analytics\Prompts\Prompt_Manager;

$specflux_mac_credentials = new Credential_Manager();
$specflux_mac_chat        = new Chat_Manager();
$specflux_mac_user_id     = get_current_user_id();
$specflux_mac_chat_url    = admin_url( 'admin.php?page=specflux-mac-ai-assistant' );

// Setup progress, from real state.
$specflux_mac_onboarding_complete = (bool) get_option( 'specflux_mac_onboarding_complete' );
$specflux_mac_setup               = Dashboard_Data::setup_steps(
	Dashboard_Data::setup_state( $specflux_mac_credentials, $specflux_mac_chat, new Prompt_Manager(), $specflux_mac_user_id )
);

// Platforms (a platform that needs no credentials counts as connected while its plugin is active) and recent questions.
$specflux_mac_platforms = Dashboard_Data::platform_rows( $specflux_mac_credentials );
$specflux_mac_card      = Dashboard_Data::connection_card_rows( $specflux_mac_platforms );
$specflux_mac_recent    = Dashboard_Data::recent_questions( $specflux_mac_chat, $specflux_mac_user_id, wp_create_nonce( 'specflux_mac_conversation' ), 5 );

// The first time a site opens this screen with no dashboards, make the starter ones (once per site).
( new Dashboard_First_Visit() )->maybe_run( $specflux_mac_user_id );

// Which dashboard to show: the one named in the URL, else the one this user opened last. Answers come from the cache only.
// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only choice of what to display.
$specflux_mac_requested = isset( $_GET['dashboard'] ) ? absint( wp_unslash( $_GET['dashboard'] ) ) : 0;
$specflux_mac_requested = $specflux_mac_requested > 0 ? $specflux_mac_requested : null;
$specflux_mac_ctx       = ( new Dashboard_Page() )->context( $specflux_mac_requested, $specflux_mac_user_id );
wp_localize_script( 'specflux-mac-dashboard-builder', 'specfluxMacBuilder', Dashboard_Strings::builder_data( $specflux_mac_ctx ) );

$specflux_mac_suggestions = array(
	__( 'Which pages lost traffic last week?', 'specflux-marketing-analytics-chat' ),
	__( 'What did people search for before buying?', 'specflux-marketing-analytics-chat' ),
	__( 'Compare this month with last month', 'specflux-marketing-analytics-chat' ),
);
?>

<div class="aui" data-brand="specflux">
<?php Ui_Kit::render_header( 'specflux-mac' ); ?>

<div class="wrap specflux-marketing-analytics-chat-dashboard">
<div class="aui-layout">
	<div class="aui-stack">

		<?php
		if ( ! $specflux_mac_onboarding_complete && ! $specflux_mac_setup['complete'] ) {
			require SPECFLUX_MAC_PATH . 'admin/views/onboarding/wizard.php';
		}

		require SPECFLUX_MAC_PATH . 'admin/views/partials/dashboard-builder.php';

		// Cards other plugins add through these two hooks (for example Quick Wins) show below the tiles.
		ob_start();
		/**
		 * Fires below the dashboard tiles, in "More from your plugins".
		 *
		 * Used by the premium add-on to inject AI Insight Cards and other dashboard widgets.
		 *
		 * @since 1.5.0
		 */
		do_action( 'specflux_mac_dashboard_cards' );
		/**
		 * Fires after the cards above, before the "Ask about your data" card.
		 *
		 * Used by the pro add-on to inject additional dashboard cards (for example Quick Wins, AI Insights summary).
		 */
		do_action( 'specflux_mac_dashboard_cards_after_insights' );
		$specflux_mac_plugin_cards = trim( ob_get_clean() );
		?>
		<?php if ( '' !== $specflux_mac_plugin_cards ) : ?>
			<h2 class="smac-section-t"><?php esc_html_e( 'More from your plugins', 'specflux-marketing-analytics-chat' ); ?></h2>
			<?php echo $specflux_mac_plugin_cards; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Markup printed by the plugins that hook these actions, each responsible for its own escaping. ?>
		<?php endif; ?>

		<section class="aui-card" aria-labelledby="smac-ask-title">
			<div class="aui-card-h"><h2 class="aui-card-t" id="smac-ask-title"><?php esc_html_e( 'Ask about your data', 'specflux-marketing-analytics-chat' ); ?></h2></div>
			<div class="aui-card-b smac-stack">
				<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="aui-composer" id="smac-ask-form">
					<input type="hidden" name="page" value="specflux-mac-ai-assistant">
					<label class="aui-sr" for="smac-ask"><?php esc_html_e( 'Your question', 'specflux-marketing-analytics-chat' ); ?></label>
					<textarea id="smac-ask" name="prompt" rows="1" maxlength="500" placeholder="<?php echo esc_attr( $specflux_mac_suggestions[0] ); ?>"></textarea>
					<button type="submit" class="aui-btn aui-btn--primary"><?php echo Ui_Kit::icon( 'send' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><?php esc_html_e( 'Ask', 'specflux-marketing-analytics-chat' ); ?></button>
				</form>
				<div class="aui-suggest smac-suggest">
					<?php foreach ( $specflux_mac_suggestions as $specflux_mac_suggestion ) : ?>
						<a href="<?php echo esc_url( add_query_arg( 'prompt', rawurlencode( $specflux_mac_suggestion ), $specflux_mac_chat_url ) ); ?>"><?php echo esc_html( $specflux_mac_suggestion ); ?></a>
					<?php endforeach; ?>
				</div>
				<div class="smac-row smac-quick">
					<span class="aui-muted"><?php esc_html_e( 'Ready-made analyses', 'specflux-marketing-analytics-chat' ); ?></span>
					<a class="aui-btn aui-btn--secondary aui-btn--sm" href="<?php echo esc_url( add_query_arg( 'prompt', rawurlencode( 'Give me a weekly report of my website analytics for the past 7 days.' ), $specflux_mac_chat_url ) ); ?>"><?php esc_html_e( 'Weekly Report', 'specflux-marketing-analytics-chat' ); ?></a>
					<a class="aui-btn aui-btn--secondary aui-btn--sm" href="<?php echo esc_url( add_query_arg( 'prompt', rawurlencode( 'Run an SEO health check on my website. Check search console for any issues, top queries, and indexing status.' ), $specflux_mac_chat_url ) ); ?>"><?php esc_html_e( 'SEO Health', 'specflux-marketing-analytics-chat' ); ?></a>
				</div>
			</div>
		</section>

		<section class="aui-card" aria-labelledby="smac-connections-title">
			<div class="aui-card-h">
				<h2 class="aui-card-t" id="smac-connections-title"><?php esc_html_e( 'Connections', 'specflux-marketing-analytics-chat' ); ?></h2>
			</div>
			<ul class="aui-groups smac-platforms">
				<?php foreach ( $specflux_mac_card['rows'] as $specflux_mac_platform ) : ?>
					<li class="aui-item" data-platform="<?php echo esc_attr( $specflux_mac_platform['slug'] ); ?>">
						<span class="aui-tile aui-tile--sm"><?php echo Ui_Kit::icon( $specflux_mac_platform['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?></span>
						<div class="aui-grow">
							<div class="aui-item-name"><?php echo esc_html( $specflux_mac_platform['label'] ); ?></div>
							<?php if ( '' !== $specflux_mac_platform['description'] ) : ?>
								<div class="aui-muted"><?php echo esc_html( $specflux_mac_platform['description'] ); ?></div>
							<?php endif; ?>
						</div>
						<?php if ( $specflux_mac_platform['connected'] ) : ?>
							<span class="aui-badge aui-badge--ok"><?php echo Ui_Kit::icon( 'check' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><?php esc_html_e( 'Connected', 'specflux-marketing-analytics-chat' ); ?></span>
							<a class="aui-btn aui-btn--secondary aui-btn--sm" href="<?php echo esc_url( $specflux_mac_platform['url'] ); ?>"><?php esc_html_e( 'Manage', 'specflux-marketing-analytics-chat' ); ?><span class="aui-sr"> <?php echo esc_html( $specflux_mac_platform['label'] ); ?></span></a>
						<?php else : ?>
							<span class="aui-badge"><?php esc_html_e( 'Not connected', 'specflux-marketing-analytics-chat' ); ?></span>
							<a class="aui-btn aui-btn--secondary aui-btn--sm" href="<?php echo esc_url( $specflux_mac_platform['url'] ); ?>"><?php esc_html_e( 'Connect', 'specflux-marketing-analytics-chat' ); ?><span class="aui-sr"> <?php echo esc_html( $specflux_mac_platform['label'] ); ?></span></a>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
			<div class="smac-platforms-more">
				<a class="aui-btn aui-btn--ghost aui-btn--sm" href="<?php echo esc_url( Dashboard_Data::connections_url() ); ?>"><?php esc_html_e( 'See all connections', 'specflux-marketing-analytics-chat' ); ?></a>
			</div>
		</section>

		<?php
		// Once every registered platform is connected, let the premium add-on suggest more.
		( new Connection_Promoter() )->maybe_fire_all_connected();
		?>

		<section class="aui-card smac-advanced">
			<div class="aui-group">
				<div class="aui-group-h">
					<button type="button" class="aui-group-toggle" aria-expanded="false" aria-controls="smac-mcp">
						<span class="aui-group-name"><?php esc_html_e( 'Advanced: Connect External AI Assistants', 'specflux-marketing-analytics-chat' ); ?></span>
						<span class="aui-leader"></span>
						<?php echo Ui_Kit::icon( 'caret-down' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?>
					</button>
				</div>
				<div class="aui-group-b smac-mcp" id="smac-mcp" hidden>
					<p><?php esc_html_e( 'You can also connect external AI assistants like Claude Desktop using the MCP endpoint below:', 'specflux-marketing-analytics-chat' ); ?></p>
					<div class="aui-copy">
						<label class="aui-sr" for="smac-mcp-url"><?php esc_html_e( 'MCP endpoint URL', 'specflux-marketing-analytics-chat' ); ?></label>
						<input type="text" class="aui-input" id="smac-mcp-url" readonly value="<?php echo esc_url( rest_url( 'mcp/mcp-adapter-default-server' ) ); ?>">
						<button type="button" class="aui-btn aui-btn--secondary" data-aui-copy data-aui-target="#smac-mcp-url" data-copied-label="<?php echo esc_attr__( 'Copied', 'specflux-marketing-analytics-chat' ); ?>"><?php echo Ui_Kit::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span data-aui-copy-label><?php esc_html_e( 'Copy URL', 'specflux-marketing-analytics-chat' ); ?></span></button>
					</div>
					<p class="aui-muted">
						<?php
						printf(
							/* translators: %s: link to documentation */
							esc_html__( 'Learn how to configure Claude Desktop and other MCP clients in our %s.', 'specflux-marketing-analytics-chat' ),
							'<a href="https://github.com/specflux/marketing-analytics-chat#configuration" target="_blank" rel="noopener noreferrer">' . esc_html__( 'documentation', 'specflux-marketing-analytics-chat' ) . '</a>'
						);
						?>
					</p>
				</div>
			</div>
		</section>
	</div>

	<aside class="aui-rail" aria-label="<?php echo esc_attr__( 'Sidebar', 'specflux-marketing-analytics-chat' ); ?>">
		<section class="aui-card" aria-labelledby="smac-recent-title">
			<div class="aui-card-h"><h2 class="aui-card-t" id="smac-recent-title"><?php esc_html_e( 'Recent questions', 'specflux-marketing-analytics-chat' ); ?></h2></div>
			<div class="aui-card-b">
				<?php if ( empty( $specflux_mac_recent ) ) : ?>
					<div class="aui-empty smac-empty"><p><?php esc_html_e( 'No questions yet. Your last five show up here.', 'specflux-marketing-analytics-chat' ); ?></p></div>
				<?php else : ?>
					<ul class="aui-links smac-recent">
						<?php foreach ( $specflux_mac_recent as $specflux_mac_item ) : ?>
							<li><a href="<?php echo esc_url( $specflux_mac_item['url'] ); ?>"><?php echo Ui_Kit::icon( 'chat' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span><?php echo esc_html( $specflux_mac_item['title'] ); ?></span></a></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</div>
		</section>
		<section class="aui-card" aria-labelledby="smac-help-title">
			<div class="aui-card-h"><h2 class="aui-card-t" id="smac-help-title"><?php esc_html_e( 'Help', 'specflux-marketing-analytics-chat' ); ?></h2></div>
			<div class="aui-card-b">
				<ul class="aui-links">
					<li><a href="https://github.com/specflux/marketing-analytics-chat#configuration" target="_blank" rel="noopener noreferrer"><?php echo Ui_Kit::icon( 'book' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span><?php esc_html_e( 'Getting started', 'specflux-marketing-analytics-chat' ); ?></span><?php echo Ui_Kit::icon( 'arrow-square-out', 'aui-end' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span class="aui-sr"> <?php esc_html_e( '(opens in a new tab)', 'specflux-marketing-analytics-chat' ); ?></span></a></li>
					<li><a href="<?php echo esc_url( Dashboard_Data::connections_url() ); ?>"><?php echo Ui_Kit::icon( 'lifebuoy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span><?php esc_html_e( 'Fix a connection', 'specflux-marketing-analytics-chat' ); ?></span></a></li>
					<li><a href="<?php echo esc_url( admin_url( 'admin.php?page=specflux-mac-prompts' ) ); ?>"><?php echo Ui_Kit::icon( 'pencil' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span><?php esc_html_e( 'Manage prompts', 'specflux-marketing-analytics-chat' ); ?></span></a></li>
				</ul>
			</div>
		</section>
	</aside>
</div>
</div>
</div>
