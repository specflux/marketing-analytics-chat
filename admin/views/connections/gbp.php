<?php
/**
 * Connections page panel: Google Business Profile (Beta)
 *
 * Included by connections.php, which provides $oauth_handler, $credential_manager
 * and the page-level state variables.
 *
 * Uses the site's own Google Cloud OAuth client only. The Specflux hosted client's
 * consent screen is verified for Google Analytics and Search Console, so the
 * Business Profile scope is never requested through it.
 *
 * @package Specflux_Marketing_Analytics
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Specflux_Marketing_Analytics\Admin\Form_Ui;
use Specflux_Marketing_Analytics\Admin\Ui_Kit;
use Specflux_Marketing_Analytics\API_Clients\GBP_Client;
use Specflux_Marketing_Analytics\Credentials\Connection_Tester;

$has_oauth_credentials = $oauth_handler->has_oauth_credentials();
$is_connected          = $credential_manager->has_credentials( 'gbp' );
$gbp_selection         = GBP_Client::get_selection();
$panel_state           = Form_Ui::connection_state( $is_connected, $is_connected ? Connection_Tester::get_last_result( 'gbp' ) : null );
$gbp_hosted_ok         = ! empty( Specflux_Marketing_Analytics\Credentials\Platform_Registry::get( 'gbp' )['hosted'] );
$gbp_form_url          = 'https://support.google.com/business/contact/api_default';
$gbp_library_url       = 'https://console.cloud.google.com/apis/library';
$gbp_settings_url      = admin_url( 'admin.php?page=specflux-mac-settings&tab=google-api' );
?>
	<section class="aui-card smac-connection-card" data-platform="gbp">
		<div class="aui-card-h">
			<span class="aui-tile" aria-hidden="true"><?php echo Ui_Kit::icon( 'storefront' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?></span>
			<div>
				<h2 class="aui-card-t"><?php esc_html_e( 'Google Business Profile', 'specflux-marketing-analytics-chat' ); ?> <span class="aui-badge aui-badge--warn"><?php esc_html_e( 'Beta', 'specflux-marketing-analytics-chat' ); ?></span></h2>
				<p class="aui-card-d"><?php esc_html_e( 'See how people find and contact your business on Google Search and Maps: views, website clicks, calls, direction requests and the searches that showed you.', 'specflux-marketing-analytics-chat' ); ?></p>
			</div>
			<?php echo Form_Ui::status_badge( $panel_state['state'], $panel_state['label'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Form_Ui::status_badge(). ?>
		</div>

		<?php if ( ! $is_connected ) : ?>
			<div class="aui-card-b smac-fields">
				<?php if ( ! $has_oauth_credentials && ! $gbp_hosted_ok ) : ?>
					<div class="aui-notice aui-notice--info" role="status" data-smac-gbp-needs-own-client>
						<?php echo Ui_Kit::icon( 'info' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?>
						<div>
							<?php esc_html_e( 'Google Business Profile needs your own Google Cloud OAuth client for now. The one-click Specflux sign-in used for Google Analytics and Search Console does not cover it yet.', 'specflux-marketing-analytics-chat' ); ?>
							<a href="<?php echo esc_url( $gbp_settings_url ); ?>"><?php esc_html_e( 'Add your own client in Settings > Google API (Advanced)', 'specflux-marketing-analytics-chat' ); ?></a>
						</div>
					</div>
				<?php endif; ?>

				<div>
					<h3 class="smac-subhead"><?php esc_html_e( 'Before you connect: get Google\'s approval', 'specflux-marketing-analytics-chat' ); ?></h3>
					<p class="smac-copy"><?php esc_html_e( 'Google gives the Business Profile APIs to approved Google Cloud projects only. It is free and done once.', 'specflux-marketing-analytics-chat' ); ?></p>
					<ol class="smac-copy smac-steps">
						<li><?php esc_html_e( 'Your Business Profile must be verified for 60 days or more and have a website.', 'specflux-marketing-analytics-chat' ); ?></li>
						<li>
							<?php esc_html_e( 'In Google Cloud Console, copy your project number, then send the access form and choose "Application for Basic API Access". Use an email that owns or manages the profile.', 'specflux-marketing-analytics-chat' ); ?>
							<a href="<?php echo esc_url( $gbp_form_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Google\'s access form', 'specflux-marketing-analytics-chat' ); ?></a>
						</li>
						<li><?php esc_html_e( 'When Google emails you, its quota page shows 300 requests a minute instead of 0.', 'specflux-marketing-analytics-chat' ); ?></li>
						<li>
							<?php esc_html_e( 'In APIs & Services > Library, enable: My Business Account Management API, My Business Business Information API, Business Profile Performance API and Google My Business API (used for review counts).', 'specflux-marketing-analytics-chat' ); ?>
							<a href="<?php echo esc_url( $gbp_library_url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the API Library', 'specflux-marketing-analytics-chat' ); ?></a>
						</li>
						<li><?php esc_html_e( 'On your OAuth consent screen, add the scope business.manage, and add yourself as a test user if the app is in Testing.', 'specflux-marketing-analytics-chat' ); ?></li>
					</ol>
				</div>

				<?php if ( $has_oauth_credentials || $gbp_hosted_ok ) : ?>
					<div class="smac-actions">
						<button type="button" class="aui-btn aui-btn--primary aui-btn--lg smac-google-connect" data-service="gbp">
							<?php echo Ui_Kit::icon( 'plug' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?>
							<?php esc_html_e( 'Connect with Google', 'specflux-marketing-analytics-chat' ); ?>
						</button>
						<span class="smac-google-connect-status aui-help" role="status" style="display: none;"></span>
					</div>
				<?php endif; ?>
			</div>

		<?php else : ?>
			<div class="aui-card-b smac-fields">
				<?php if ( '' !== $panel_state['message'] ) : ?>
					<?php echo Form_Ui::notice( 'error', $panel_state['message'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Form_Ui::notice(). ?>
				<?php else : ?>
					<?php echo Form_Ui::notice( 'success', array() === $gbp_selection['locations'] ? __( 'Connected! Choose the location or locations to read.', 'specflux-marketing-analytics-chat' ) : __( 'Connected! Your Google Business Profile account is ready to use.', 'specflux-marketing-analytics-chat' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Form_Ui::notice(). ?>
				<?php endif; ?>

				<div>
					<h3 class="smac-subhead"><?php esc_html_e( 'Choose locations', 'specflux-marketing-analytics-chat' ); ?></h3>
					<p class="smac-copy"><?php esc_html_e( 'Figures are added up across the locations you tick (up to 20).', 'specflux-marketing-analytics-chat' ); ?></p>
				</div>

				<div id="gbp-loading" class="aui-help" role="status" style="display: none;">
					<span class="spinner is-active" style="float: none; margin: 0 8px 0 0;"></span>
					<?php esc_html_e( 'Loading from Google...', 'specflux-marketing-analytics-chat' ); ?>
				</div>

				<div id="gbp-error" class="aui-notice aui-notice--error" role="alert" style="display: none;">
					<?php echo Ui_Kit::icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?>
					<p></p>
				</div>

				<div class="aui-field" id="gbp-account-field" style="display: none;">
					<label class="aui-label" for="gbp_account"><?php esc_html_e( 'Account', 'specflux-marketing-analytics-chat' ); ?></label>
					<select id="gbp_account" class="aui-select"></select>
				</div>

				<div class="smac-checklist" id="gbp-locations" style="display: none;"></div>

				<?php if ( array() !== $gbp_selection['locations'] ) : ?>
					<p class="aui-help" id="gbp-current">
						<?php
						printf(
							/* translators: %s: comma-separated location names. */
							esc_html__( 'Currently reading: %s', 'specflux-marketing-analytics-chat' ),
							'<strong>' . esc_html( implode( ', ', array_column( $gbp_selection['locations'], 'title' ) ) ) . '</strong>'
						);
						?>
					</p>
				<?php else : ?>
					<p class="aui-help" id="gbp-current"><?php esc_html_e( 'No location chosen yet.', 'specflux-marketing-analytics-chat' ); ?></p>
				<?php endif; ?>

				<div class="smac-actions">
					<button type="button" id="load-gbp" class="aui-btn aui-btn--secondary"<?php echo array() === $gbp_selection['locations'] ? ' data-auto="1"' : ''; ?>>
						<?php echo array() === $gbp_selection['locations'] ? esc_html__( 'Load my locations', 'specflux-marketing-analytics-chat' ) : esc_html__( 'Change locations', 'specflux-marketing-analytics-chat' ); ?>
					</button>
					<button type="button" id="save-gbp" class="aui-btn aui-btn--primary" style="display: none;">
						<?php esc_html_e( 'Save locations', 'specflux-marketing-analytics-chat' ); ?>
					</button>
				</div>

				<p class="aui-help"><?php esc_html_e( 'Google publishes these figures a few days late and reports unique people per day. Review counts and ratings are read as totals only; reviewer names and text are never read.', 'specflux-marketing-analytics-chat' ); ?></p>
			</div>

			<form method="post" action="" class="smac-disconnect-form">
				<?php wp_nonce_field( 'specflux_mac_disconnect_oauth', 'disconnect_oauth_nonce' ); ?>
				<input type="hidden" name="service" value="gbp" />

				<div class="aui-card-f">
					<button type="button" class="aui-btn aui-btn--secondary test-connection" data-platform="gbp">
						<?php esc_html_e( 'Test Connection', 'specflux-marketing-analytics-chat' ); ?>
					</button>
					<button type="button" class="aui-btn aui-btn--danger-outline aui-end" data-aui-open="smac-disconnect-gbp">
						<?php esc_html_e( 'Disconnect', 'specflux-marketing-analytics-chat' ); ?>
					</button>
				</div>

				<div class="aui-backdrop" id="smac-disconnect-gbp" hidden>
					<div class="aui-dialog" role="dialog" aria-modal="true" aria-labelledby="smac-disconnect-gbp-title">
						<h2 id="smac-disconnect-gbp-title"><?php esc_html_e( 'Disconnect Google Business Profile?', 'specflux-marketing-analytics-chat' ); ?></h2>
						<p><?php esc_html_e( 'This revokes the sign-in and forgets the chosen locations.', 'specflux-marketing-analytics-chat' ); ?></p>
						<div class="aui-dialog-f">
							<button type="button" class="aui-btn aui-btn--secondary" data-aui-close><?php esc_html_e( 'Keep connected', 'specflux-marketing-analytics-chat' ); ?></button>
							<button type="submit" name="disconnect_oauth" value="1" class="aui-btn aui-btn--danger" data-aui-close><?php esc_html_e( 'Disconnect', 'specflux-marketing-analytics-chat' ); ?></button>
						</div>
					</div>
				</div>
			</form>
		<?php endif; ?>
	</section>
