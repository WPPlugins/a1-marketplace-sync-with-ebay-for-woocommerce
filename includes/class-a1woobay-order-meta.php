<?php
/**
 * A1-WooBay - Order Meta Keys
 *
 * Small constants-only holder for order meta keys that are needed by both
 * the Pro-only order-import feature (includes/class-a1woobay-orders__premium_only.php)
 * and the free/mandatory eBay Marketplace Account Deletion webhook
 * (includes/class-a1woobay-compliance.php). Kept in its own always-loaded
 * file so the compliance webhook doesn't depend on a class that's stripped
 * from the free build.
 *
 * @package A1_WooBay
 * @since   1.2.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class A1WooBay_Order_Meta {

	const META_EBAY_BUYER_USERNAME = '_a1wb_ebay_buyer_username';
}
