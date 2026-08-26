<?php
/**
 * A1-WooBay - Description Templates Page - Free Plan Upsell
 *
 * Shown instead of the real templates page when this isn't the Pro build (or
 * the site doesn't have an active Pro license). Keeps the same page chrome
 * so the upgrade path feels like part of the same page, not a dead end.
 *
 * @package A1_WooBay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$upgrade_url = admin_url( 'admin.php?page=a1woobay-settings-pricing' );
?>
<div class="wrap">
	<h1><?php esc_html_e( 'Description Templates', 'a1-marketplace-sync-with-ebay-for-woocommerce' ); ?></h1>

	<div class="notice notice-info inline" style="padding:20px;max-width:600px;">
		<p style="font-size:14px;"><?php esc_html_e( 'Description Templates are a Pro feature. Upgrade to A1 Marketplace Sync with eBay for WooCommerce Pro to build reusable, token-driven eBay listing descriptions with custom styling.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ); ?></p>
		<p>
			<a href="<?php echo esc_url( $upgrade_url ); ?>" class="button button-primary">
				<?php esc_html_e( 'Upgrade to Pro', 'a1-marketplace-sync-with-ebay-for-woocommerce' ); ?>
			</a>
		</p>
	</div>
</div>
