<?php
/**
 * Dashboard builder: switcher, controls, tile grid and dialogs
 *
 * Expects $specflux_mac_ctx (Dashboard_Page::context()) from admin/views/dashboard.php.
 * The tiles themselves are drawn in the browser (admin/js/dashboard-builder.js) from the
 * cached answers in the page data; nothing here calls an ability.
 *
 * @package Specflux_Marketing_Analytics
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Specflux_Marketing_Analytics\Admin\Ui_Kit;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Range;
use Specflux_Marketing_Analytics\Dashboard\Dashboard_Templates;

$specflux_mac_saved     = ! $specflux_mac_ctx['empty'];
$specflux_mac_range     = $specflux_mac_ctx['layout']['range'];
$specflux_mac_is_custom = 'custom' === $specflux_mac_range['preset'];
$specflux_mac_compare   = ! empty( $specflux_mac_ctx['layout']['compare'] );
$specflux_mac_empty     = $specflux_mac_saved && empty( $specflux_mac_ctx['layout']['tiles'] );
$specflux_mac_templates = Dashboard_Templates::for_picker();
?>
<section class="aui-card smac-bar" id="smac-builder" aria-label="<?php echo esc_attr__( 'Dashboards', 'specflux-marketing-analytics-chat' ); ?>" data-empty="<?php echo $specflux_mac_empty ? '1' : '0'; ?>">
	<div class="smac-bar-row">
		<?php if ( $specflux_mac_saved ) : ?>
			<label class="aui-sr" for="smac-switcher"><?php esc_html_e( 'Dashboard', 'specflux-marketing-analytics-chat' ); ?></label>
			<select id="smac-switcher" class="aui-select smac-switcher">
				<?php foreach ( $specflux_mac_ctx['dashboards'] as $specflux_mac_dash ) : ?>
					<option value="<?php echo esc_attr( $specflux_mac_dash['id'] ); ?>"<?php selected( $specflux_mac_ctx['active'], $specflux_mac_dash['id'] ); ?>><?php echo esc_html( $specflux_mac_dash['title'] ); ?></option>
				<?php endforeach; ?>
			</select>

			<div class="smac-bar-actions">
				<button type="button" class="aui-btn aui-btn--ghost aui-btn--sm" id="smac-rename"><?php echo Ui_Kit::icon( 'pencil' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><?php esc_html_e( 'Rename', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="button" class="aui-btn aui-btn--ghost aui-btn--sm" id="smac-duplicate"><?php echo Ui_Kit::icon( 'copy' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><?php esc_html_e( 'Duplicate', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="button" class="aui-btn aui-btn--ghost aui-btn--sm" id="smac-delete" data-aui-open="smac-delete-dialog"><?php echo Ui_Kit::icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><?php esc_html_e( 'Delete', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="button" class="aui-btn aui-btn--secondary aui-btn--sm" id="smac-new"><?php esc_html_e( 'New dashboard', 'specflux-marketing-analytics-chat' ); ?></button>
			</div>
			<span class="smac-add-group aui-end">
				<button type="button" class="aui-btn aui-btn--secondary" id="smac-add-formula"><?php esc_html_e( 'Add formula tile', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="button" class="aui-btn aui-btn--primary smac-add" id="smac-add" data-aui-open="smac-picker"><?php esc_html_e( 'Add tile', 'specflux-marketing-analytics-chat' ); ?></button>
			</span>
		<?php else : ?>
			<h2 class="aui-card-t smac-bar-t"><?php esc_html_e( 'Dashboards', 'specflux-marketing-analytics-chat' ); ?></h2>
		<?php endif; ?>
	</div>

	<?php if ( $specflux_mac_saved ) : ?>
		<div class="smac-bar-row smac-bar-row--controls">
			<label class="aui-sr" for="smac-range"><?php esc_html_e( 'Date range', 'specflux-marketing-analytics-chat' ); ?></label>
			<select id="smac-range" class="aui-select smac-range">
				<?php foreach ( Dashboard_Range::labels() as $specflux_mac_preset => $specflux_mac_preset_label ) : ?>
					<option value="<?php echo esc_attr( $specflux_mac_preset ); ?>"<?php selected( $specflux_mac_range['preset'], $specflux_mac_preset ); ?>><?php echo esc_html( $specflux_mac_preset_label ); ?></option>
				<?php endforeach; ?>
			</select>
			<span class="smac-custom-range" id="smac-custom-range"<?php echo $specflux_mac_is_custom ? '' : ' hidden'; ?>>
				<label class="aui-sr" for="smac-range-start"><?php esc_html_e( 'From', 'specflux-marketing-analytics-chat' ); ?></label>
				<input type="date" class="aui-input smac-date" id="smac-range-start" value="<?php echo esc_attr( $specflux_mac_is_custom ? $specflux_mac_range['start'] : '' ); ?>">
				<label class="aui-sr" for="smac-range-end"><?php esc_html_e( 'To', 'specflux-marketing-analytics-chat' ); ?></label>
				<input type="date" class="aui-input smac-date" id="smac-range-end" value="<?php echo esc_attr( $specflux_mac_is_custom ? $specflux_mac_range['end'] : '' ); ?>">
			</span>
			<button type="button" class="aui-switch" id="smac-compare" aria-pressed="<?php echo $specflux_mac_compare ? 'true' : 'false'; ?>" data-aui-ui>
				<span class="aui-switch-track"></span><?php esc_html_e( 'Compare to previous period', 'specflux-marketing-analytics-chat' ); ?>
			</button>
			<span class="smac-bar-end">
				<button type="button" class="aui-btn aui-btn--ghost aui-btn--sm" id="smac-refresh-all"><?php echo Ui_Kit::icon( 'undo' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><?php esc_html_e( 'Refresh all', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="button" class="aui-btn aui-btn--secondary aui-btn--sm" id="smac-edit" aria-pressed="false"><?php echo Ui_Kit::icon( 'grid' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?><span id="smac-edit-label"><?php esc_html_e( 'Edit layout', 'specflux-marketing-analytics-chat' ); ?></span></button>
			</span>
		</div>
	<?php endif; ?>
	<p class="aui-sr" role="status" aria-live="polite" id="smac-builder-status"></p>
</section>

<div class="aui-notice aui-notice--error smac-notice" id="smac-builder-error" role="alert" hidden>
	<?php echo Ui_Kit::icon( 'warning' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?>
	<span id="smac-builder-error-text"></span>
</div>

<?php if ( $specflux_mac_saved ) : ?>
	<?php
	/**
	 * Fires above the tiles of the open dashboard.
	 *
	 * An add-on can print a card here (for example a short summary of the week). Print aggregates only
	 * and never call an external API: this runs on every page load.
	 *
	 * @param int $dashboard_id Open dashboard (post ID).
	 */
	do_action( 'specflux_mac_dashboard_top', (int) $specflux_mac_ctx['active'] );
	?>
	<div class="smac-tiles" id="smac-tiles" role="list" aria-label="<?php echo esc_attr( $specflux_mac_ctx['title'] ); ?>"></div>

	<div class="aui-empty aui-empty--dashed smac-blank" id="smac-blank"<?php echo $specflux_mac_empty ? '' : ' hidden'; ?>>
		<span class="aui-tile"><?php echo Ui_Kit::icon( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?></span>
		<h2 class="aui-card-t"><?php esc_html_e( 'This dashboard is empty', 'specflux-marketing-analytics-chat' ); ?></h2>
		<p><?php esc_html_e( 'Pick the numbers you want to watch: traffic, sales, search queries, form entries. Each one becomes a tile.', 'specflux-marketing-analytics-chat' ); ?></p>
		<button type="button" class="aui-btn aui-btn--primary" data-aui-open="smac-picker"><?php esc_html_e( 'Add your first tile', 'specflux-marketing-analytics-chat' ); ?></button>
	</div>
<?php endif; ?>

<?php if ( ! $specflux_mac_saved ) : ?>
	<div class="aui-empty aui-empty--dashed smac-blank" id="smac-none">
		<span class="aui-tile"><?php echo Ui_Kit::icon( 'chart' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?></span>
		<h2 class="aui-card-t"><?php esc_html_e( 'You have no dashboards', 'specflux-marketing-analytics-chat' ); ?></h2>
		<p><?php esc_html_e( 'Start from a template (Overview, Store, Leads and more) or from a blank dashboard.', 'specflux-marketing-analytics-chat' ); ?></p>
		<button type="button" class="aui-btn aui-btn--primary" data-smac-new><?php esc_html_e( 'New dashboard', 'specflux-marketing-analytics-chat' ); ?></button>
	</div>
<?php endif; ?>

<?php // Name dialog: used to create (blank or from a template) and to rename. ?>
<div class="aui-backdrop" id="smac-name-dialog" hidden>
	<form class="aui-dialog" role="dialog" aria-modal="true" aria-labelledby="smac-name-title" id="smac-name-form">
		<h2 id="smac-name-title"><?php esc_html_e( 'Name this dashboard', 'specflux-marketing-analytics-chat' ); ?></h2>
		<fieldset class="smac-tpls" id="smac-tpls">
			<legend class="aui-label"><?php esc_html_e( 'Start from', 'specflux-marketing-analytics-chat' ); ?></legend>
			<div class="smac-tpl-grid">
				<label class="smac-tpl">
					<input type="radio" name="smac-template" value="" checked data-title="">
					<span class="smac-tpl-b">
						<span class="smac-tpl-t"><?php esc_html_e( 'Blank', 'specflux-marketing-analytics-chat' ); ?></span>
						<span class="smac-tpl-d aui-muted"><?php esc_html_e( 'Pick your own tiles.', 'specflux-marketing-analytics-chat' ); ?></span>
					</span>
				</label>
				<?php foreach ( $specflux_mac_templates as $specflux_mac_template ) : ?>
					<label class="smac-tpl">
						<input type="radio" name="smac-template" value="<?php echo esc_attr( $specflux_mac_template['id'] ); ?>" data-title="<?php echo esc_attr( $specflux_mac_template['title'] ); ?>">
						<span class="smac-tpl-b">
							<span class="smac-tpl-t"><?php echo esc_html( $specflux_mac_template['title'] ); ?></span>
							<span class="smac-tpl-d aui-muted"><?php echo esc_html( $specflux_mac_template['description'] ); ?></span>
							<?php if ( ! $specflux_mac_template['ready'] ) : ?>
								<span class="smac-tpl-n"><?php echo esc_html( $specflux_mac_template['needs'] ); ?></span>
							<?php endif; ?>
						</span>
					</label>
				<?php endforeach; ?>
			</div>
		</fieldset>
		<div class="aui-field smac-name-field">
			<label class="aui-label" for="smac-name-input"><?php esc_html_e( 'Name', 'specflux-marketing-analytics-chat' ); ?></label>
			<input type="text" class="aui-input" id="smac-name-input" maxlength="80" autocomplete="off" required>
		</div>
		<div class="aui-dialog-f">
			<button type="button" class="aui-btn aui-btn--secondary" data-aui-close><?php esc_html_e( 'Cancel', 'specflux-marketing-analytics-chat' ); ?></button>
			<button type="submit" class="aui-btn aui-btn--primary" id="smac-name-save"><?php esc_html_e( 'Save', 'specflux-marketing-analytics-chat' ); ?></button>
		</div>
	</form>
</div>

<?php // Delete confirmation. ?>
<div class="aui-backdrop" id="smac-delete-dialog" hidden>
	<div class="aui-dialog" role="dialog" aria-modal="true" aria-labelledby="smac-delete-title">
		<h2 id="smac-delete-title"><?php esc_html_e( 'Delete this dashboard?', 'specflux-marketing-analytics-chat' ); ?></h2>
		<p><?php esc_html_e( 'The dashboard and its tile layout are removed for good. Your data and connections are not touched.', 'specflux-marketing-analytics-chat' ); ?></p>
		<div class="aui-dialog-f">
			<button type="button" class="aui-btn aui-btn--secondary" data-aui-close><?php esc_html_e( 'Keep it', 'specflux-marketing-analytics-chat' ); ?></button>
			<button type="button" class="aui-btn aui-btn--danger" id="smac-delete-confirm"><?php esc_html_e( 'Delete dashboard', 'specflux-marketing-analytics-chat' ); ?></button>
		</div>
	</div>
</div>

<?php if ( $specflux_mac_saved ) : ?>
	<?php // Add tile picker: filled in by the browser from the registered sources. ?>
	<div class="aui-backdrop" id="smac-picker" hidden>
		<div class="aui-dialog smac-picker" role="dialog" aria-modal="true" aria-labelledby="smac-picker-title">
			<div class="smac-picker-h">
				<h2 id="smac-picker-title"><?php esc_html_e( 'Add a tile', 'specflux-marketing-analytics-chat' ); ?></h2>
				<button type="button" class="aui-btn aui-btn--ghost aui-btn--icon aui-btn--sm" data-aui-close aria-label="<?php echo esc_attr__( 'Close', 'specflux-marketing-analytics-chat' ); ?>"><?php echo Ui_Kit::icon( 'x' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped inside Ui_Kit::icon(). ?></button>
			</div>
			<label class="aui-sr" for="smac-picker-search"><?php esc_html_e( 'Search tiles', 'specflux-marketing-analytics-chat' ); ?></label>
			<input type="search" class="aui-input" id="smac-picker-search" placeholder="<?php echo esc_attr__( 'Search tiles, for example sessions or revenue', 'specflux-marketing-analytics-chat' ); ?>" autocomplete="off">
			<div class="smac-picker-list" id="smac-picker-list" tabindex="-1"></div>
			<p class="aui-muted smac-picker-live" id="smac-picker-live" role="status" aria-live="polite"></p>
			<div class="aui-dialog-f">
				<button type="button" class="aui-btn aui-btn--primary" data-aui-close><?php esc_html_e( 'Done', 'specflux-marketing-analytics-chat' ); ?></button>
			</div>
		</div>
	</div>

	<?php // Target dialog: set or remove the target of a KPI tile. ?>
	<div class="aui-backdrop" id="smac-target-dialog" hidden>
		<form class="aui-dialog smac-target-dialog" role="dialog" aria-modal="true" aria-labelledby="smac-target-title" id="smac-target-form" novalidate>
			<h2 id="smac-target-title"><?php esc_html_e( 'Set a target', 'specflux-marketing-analytics-chat' ); ?></h2>
			<p class="aui-muted smac-target-for" id="smac-target-for"></p>
			<div class="aui-field">
				<label class="aui-label" for="smac-target-value"><?php esc_html_e( 'Target', 'specflux-marketing-analytics-chat' ); ?></label>
				<input type="text" inputmode="decimal" class="aui-input" id="smac-target-value" autocomplete="off" aria-describedby="smac-target-msg" placeholder="<?php echo esc_attr__( 'For example 1500', 'specflux-marketing-analytics-chat' ); ?>">
			</div>
			<div class="aui-field">
				<label class="aui-label" for="smac-target-direction"><?php esc_html_e( 'Better means', 'specflux-marketing-analytics-chat' ); ?></label>
				<select class="aui-select" id="smac-target-direction">
					<option value="higher"><?php esc_html_e( 'Higher is better', 'specflux-marketing-analytics-chat' ); ?></option>
					<option value="lower"><?php esc_html_e( 'Lower is better', 'specflux-marketing-analytics-chat' ); ?></option>
				</select>
			</div>
			<div class="aui-field">
				<label class="aui-label" for="smac-target-basis"><?php esc_html_e( 'This figure is', 'specflux-marketing-analytics-chat' ); ?></label>
				<select class="aui-select" id="smac-target-basis" aria-describedby="smac-target-basis-help">
					<option value="total"><?php esc_html_e( 'A total for the period (orders, revenue)', 'specflux-marketing-analytics-chat' ); ?></option>
					<option value="rate"><?php esc_html_e( 'An average or rate (conversion rate, order value)', 'specflux-marketing-analytics-chat' ); ?></option>
				</select>
				<p class="aui-muted smac-help" id="smac-target-basis-help"><?php esc_html_e( 'For a total, a period that is still going (This month so far, or a custom range that ends later) also shows the pace: target × days passed ÷ days in the period.', 'specflux-marketing-analytics-chat' ); ?></p>
			</div>
			<p class="smac-form-msg" id="smac-target-msg" role="alert"></p>
			<div class="aui-dialog-f">
				<button type="button" class="aui-btn aui-btn--ghost smac-target-remove" id="smac-target-remove" hidden><?php esc_html_e( 'Remove target', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="button" class="aui-btn aui-btn--secondary" data-aui-close><?php esc_html_e( 'Cancel', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="submit" class="aui-btn aui-btn--primary" id="smac-target-save"><?php esc_html_e( 'Save target', 'specflux-marketing-analytics-chat' ); ?></button>
			</div>
		</form>
	</div>

	<?php // Formula dialog: build or edit a tile worked out from other tiles. ?>
	<div class="aui-backdrop" id="smac-formula-dialog" hidden>
		<form class="aui-dialog smac-formula-dialog" role="dialog" aria-modal="true" aria-labelledby="smac-formula-title" id="smac-formula-form" novalidate>
			<h2 id="smac-formula-title"><?php esc_html_e( 'Add a formula tile', 'specflux-marketing-analytics-chat' ); ?></h2>
			<p class="aui-muted"><?php esc_html_e( 'Work out one figure from other tiles on this dashboard, using the numbers they already show. For example Revenue ÷ Paid orders.', 'specflux-marketing-analytics-chat' ); ?></p>
			<div class="aui-field">
				<label class="aui-label" for="smac-formula-name"><?php esc_html_e( 'Name', 'specflux-marketing-analytics-chat' ); ?></label>
				<input type="text" class="aui-input" id="smac-formula-name" maxlength="80" autocomplete="off" placeholder="<?php echo esc_attr__( 'For example: Revenue per order', 'specflux-marketing-analytics-chat' ); ?>">
			</div>
			<fieldset class="smac-formula-inputs" id="smac-formula-inputs">
				<legend class="aui-label"><?php esc_html_e( 'Tiles to use', 'specflux-marketing-analytics-chat' ); ?></legend>
				<div id="smac-formula-rows"></div>
				<button type="button" class="aui-btn aui-btn--ghost aui-btn--sm" id="smac-formula-more"><?php esc_html_e( 'Add another tile', 'specflux-marketing-analytics-chat' ); ?></button>
				<p class="aui-muted smac-help" id="smac-formula-none" hidden><?php esc_html_e( 'This dashboard has no single-figure (KPI) tiles yet. Add one first, then build a formula from it.', 'specflux-marketing-analytics-chat' ); ?></p>
			</fieldset>
			<div class="aui-field">
				<label class="aui-label" for="smac-formula-expr"><?php esc_html_e( 'Formula', 'specflux-marketing-analytics-chat' ); ?></label>
				<input type="text" class="aui-input smac-formula-expr" id="smac-formula-expr" autocomplete="off" spellcheck="false" maxlength="200" placeholder="<?php echo esc_attr__( 'A ÷ B', 'specflux-marketing-analytics-chat' ); ?>" aria-describedby="smac-formula-help smac-formula-msg">
				<p class="aui-muted smac-help" id="smac-formula-help"><?php esc_html_e( 'Use the letters above, numbers, + − × ÷ and brackets. Percent figures count as fractions (50% is 0.5).', 'specflux-marketing-analytics-chat' ); ?></p>
				<p class="smac-form-msg" id="smac-formula-msg" role="status" aria-live="polite"></p>
			</div>
			<div class="aui-field">
				<label class="aui-label" for="smac-formula-unit"><?php esc_html_e( 'Show the result as', 'specflux-marketing-analytics-chat' ); ?></label>
				<select class="aui-select" id="smac-formula-unit">
					<option value="auto"><?php esc_html_e( 'Automatic (money stays money)', 'specflux-marketing-analytics-chat' ); ?></option>
					<option value="number"><?php esc_html_e( 'Number', 'specflux-marketing-analytics-chat' ); ?></option>
					<option value="currency"><?php esc_html_e( 'Currency', 'specflux-marketing-analytics-chat' ); ?></option>
					<option value="percent"><?php esc_html_e( 'Percent (result × 100)', 'specflux-marketing-analytics-chat' ); ?></option>
					<option value="ratio"><?php esc_html_e( 'Ratio, such as 3.2×', 'specflux-marketing-analytics-chat' ); ?></option>
				</select>
			</div>
			<div class="aui-dialog-f">
				<button type="button" class="aui-btn aui-btn--secondary" data-aui-close><?php esc_html_e( 'Cancel', 'specflux-marketing-analytics-chat' ); ?></button>
				<button type="submit" class="aui-btn aui-btn--primary" id="smac-formula-save"><?php esc_html_e( 'Save formula', 'specflux-marketing-analytics-chat' ); ?></button>
			</div>
		</form>
	</div>
<?php endif; ?>
