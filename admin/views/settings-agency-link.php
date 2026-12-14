<?php
/**
 * Settings tab: share totals with an agency
 *
 * Variables from Site_Link_Settings::render(): $links, $dashboards, $notice, $secret, $insecure, $site_url, $nonce.
 *
 * @package Specflux_Marketing_Analytics
 */

use Specflux_Marketing_Analytics\Admin\Form_Ui;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$specflux_mac_titles = array();
foreach ( $dashboards as $specflux_mac_row ) {
	$specflux_mac_titles[ (int) $specflux_mac_row['id'] ] = (string) $specflux_mac_row['title'];
}
?>
<?php if ( is_array( $notice ) ) : ?>
	<?php echo Form_Ui::notice( $notice['type'], $notice['text'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Form_Ui::notice(). ?>
<?php endif; ?>

<?php if ( '' !== $secret ) : ?>
	<section class="aui-card" aria-live="polite">
		<div class="aui-card-h">
			<div>
				<h2 class="aui-card-t"><?php esc_html_e( 'Copy this secret now', 'specflux-marketing-analytics-chat' ); ?></h2>
				<p class="aui-card-d"><?php esc_html_e( 'It is shown once. We keep only a fingerprint of it, so it cannot be shown again. If it is lost, revoke this link and make a new one.', 'specflux-marketing-analytics-chat' ); ?></p>
			</div>
		</div>
		<div class="aui-card-b smac-fields">
			<div class="aui-field">
				<span class="aui-label" id="smac-link-site-label"><?php esc_html_e( 'Site address', 'specflux-marketing-analytics-chat' ); ?></span>
				<div class="smac-actions">
					<code id="smac-link-site" class="smac-mono" aria-labelledby="smac-link-site-label"><?php echo esc_html( $site_url ); ?></code>
					<?php Form_Ui::copy_button( 'smac-link-site' ); ?>
				</div>
			</div>
			<div class="aui-field">
				<span class="aui-label" id="smac-link-secret-label"><?php esc_html_e( 'Secret', 'specflux-marketing-analytics-chat' ); ?></span>
				<div class="smac-actions">
					<code id="smac-link-secret" class="smac-mono smac-secret is-revealed" aria-labelledby="smac-link-secret-label"><?php echo esc_html( $secret ); ?></code>
					<?php Form_Ui::copy_button( 'smac-link-secret' ); ?>
				</div>
			</div>
			<p class="aui-help"><?php esc_html_e( 'Give both to the agency. It adds them under Client sites in Specflux Marketing Analytics Chat Pro.', 'specflux-marketing-analytics-chat' ); ?></p>
		</div>
	</section>
<?php endif; ?>

<section class="aui-card">
	<div class="aui-card-h">
		<div>
			<h2 class="aui-card-t"><?php esc_html_e( 'Share totals with an agency', 'specflux-marketing-analytics-chat' ); ?></h2>
			<p class="aui-card-d"><?php esc_html_e( 'Let an agency see the saved totals of dashboards you choose, on its own site. It only gets single figures such as revenue or sessions with their change. It never gets customer details, tables, passwords or API keys, and you can stop it at any time. Off until you make a link.', 'specflux-marketing-analytics-chat' ); ?></p>
		</div>
	</div>
	<div class="aui-card-b smac-fields">
		<?php if ( $insecure ) : ?>
			<?php echo Form_Ui::notice( 'warning', __( 'This site is not on HTTPS, so a link will refuse every request until it is.', 'specflux-marketing-analytics-chat' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Form_Ui::notice(). ?>
		<?php endif; ?>

		<?php if ( empty( $dashboards ) ) : ?>
			<p class="aui-help"><?php esc_html_e( 'Make a dashboard first, then come back to share its totals.', 'specflux-marketing-analytics-chat' ); ?></p>
		<?php else : ?>
			<form method="post" action="" class="smac-form smac-fields">
				<?php wp_nonce_field( $nonce, 'specflux_mac_site_link_nonce' ); ?>
				<input type="hidden" name="specflux_mac_site_link_action" value="create" />

				<div class="aui-field">
					<label class="aui-label" for="smac-link-label"><?php esc_html_e( 'Agency name', 'specflux-marketing-analytics-chat' ); ?></label>
					<input type="text" id="smac-link-label" name="link_label" class="aui-input" maxlength="60" />
				</div>

				<fieldset class="smac-fieldset">
					<legend class="aui-label"><?php esc_html_e( 'Dashboards to share', 'specflux-marketing-analytics-chat' ); ?></legend>
					<div class="smac-checklist">
						<?php foreach ( $dashboards as $specflux_mac_row ) : ?>
							<label class="smac-check">
								<input type="checkbox" name="dashboards[]" value="<?php echo esc_attr( (string) $specflux_mac_row['id'] ); ?>" />
								<span><?php echo esc_html( $specflux_mac_row['title'] ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
					<p class="aui-help"><?php esc_html_e( 'Only single-figure tiles are shared. Charts and tables are left out.', 'specflux-marketing-analytics-chat' ); ?></p>
				</fieldset>

				<div class="smac-actions">
					<button type="submit" class="aui-btn aui-btn--primary"><?php esc_html_e( 'Create link', 'specflux-marketing-analytics-chat' ); ?></button>
				</div>
			</form>
		<?php endif; ?>
	</div>
</section>

<?php if ( ! empty( $links ) ) : ?>
	<section class="aui-card">
		<div class="aui-card-h">
			<div>
				<h2 class="aui-card-t"><?php esc_html_e( 'Links', 'specflux-marketing-analytics-chat' ); ?></h2>
			</div>
		</div>
		<div class="aui-card-b">
			<div class="smac-table-wrap" tabindex="0" role="region" aria-label="<?php esc_attr_e( 'Links', 'specflux-marketing-analytics-chat' ); ?>">
				<table class="aui-table smac-table">
					<thead>
						<tr>
							<th scope="col"><?php esc_html_e( 'Agency', 'specflux-marketing-analytics-chat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Shares', 'specflux-marketing-analytics-chat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Last used', 'specflux-marketing-analytics-chat' ); ?></th>
							<th scope="col"><?php esc_html_e( 'Status', 'specflux-marketing-analytics-chat' ); ?></th>
							<th scope="col"><span class="aui-sr"><?php esc_html_e( 'Actions', 'specflux-marketing-analytics-chat' ); ?></span></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $links as $specflux_mac_link ) : ?>
							<?php
							$specflux_mac_names = array();
							foreach ( $specflux_mac_link['dashboards'] as $specflux_mac_dash_id ) {
								if ( isset( $specflux_mac_titles[ $specflux_mac_dash_id ] ) ) {
									$specflux_mac_names[] = $specflux_mac_titles[ $specflux_mac_dash_id ];
								}
							}
							$specflux_mac_revoked = $specflux_mac_link['revoked_at'] > 0;
							?>
							<tr>
								<td><?php echo esc_html( $specflux_mac_link['label'] ); ?></td>
								<td><?php echo esc_html( implode( ', ', $specflux_mac_names ) ); ?></td>
								<td>
									<?php
									if ( $specflux_mac_link['last_used_at'] > 0 ) {
										/* translators: %s: how long ago, for example "2 hours". */
										echo esc_html( sprintf( __( '%s ago', 'specflux-marketing-analytics-chat' ), human_time_diff( $specflux_mac_link['last_used_at'] ) ) );
									} else {
										esc_html_e( 'Never', 'specflux-marketing-analytics-chat' );
									}
									?>
								</td>
								<td>
									<?php if ( $specflux_mac_revoked ) : ?>
										<span class="aui-badge aui-badge--bad"><?php esc_html_e( 'Revoked', 'specflux-marketing-analytics-chat' ); ?></span>
									<?php else : ?>
										<span class="aui-badge aui-badge--ok"><?php esc_html_e( 'Active', 'specflux-marketing-analytics-chat' ); ?></span>
									<?php endif; ?>
								</td>
								<td>
									<form method="post" action="">
										<?php wp_nonce_field( $nonce, 'specflux_mac_site_link_nonce' ); ?>
										<input type="hidden" name="link_id" value="<?php echo esc_attr( $specflux_mac_link['id'] ); ?>" />
										<input type="hidden" name="specflux_mac_site_link_action" value="<?php echo esc_attr( $specflux_mac_revoked ? 'remove' : 'revoke' ); ?>" />
										<button type="submit" class="aui-btn aui-btn--secondary aui-btn--sm"><?php echo $specflux_mac_revoked ? esc_html__( 'Remove', 'specflux-marketing-analytics-chat' ) : esc_html__( 'Revoke', 'specflux-marketing-analytics-chat' ); ?></button>
									</form>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
		</div>
	</section>
<?php endif; ?>
