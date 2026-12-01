<?php
/**
 * A1-WooBay - Variation (multi-SKU) listings
 *
 * Lists a variable WooCommerce product as ONE eBay listing with variations.
 *
 * eBay model (Sell Inventory API):
 *   - one inventory ITEM per variation (its own SKU, quantity, aspects),
 *   - one inventory item GROUP that ties the variation SKUs together and says
 *     which aspects vary (e.g. Letter Grade),
 *   - one OFFER per variation (its own price/quantity),
 *   - a single publish / withdraw call against the GROUP KEY.
 *
 * Which products use this: a variable product whose assigned eBay profile has
 * Variation Mode = "List as item with variations". Everything else keeps the
 * existing single-SKU flow in A1WooBay_Ajax.
 *
 * Plan split: this file (create/revise/end, per-variation price and stock,
 * stock pull-sync) is part of the free plugin. Variation photos reuse
 * A1WooBay_Listing_Builder::image_urls(), which is already Pro-only and
 * physically stripped from the free build, and variation ORDERS reuse the
 * Pro order import - so no new license check is needed in this file. Do not
 * add runtime license checks here; anything Pro-only must go in a
 * __premium_only file behind an isolated aw_fs()->is__premium_only().
 *
 * @package A1_WooBay
 * @since   1.3.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class A1WooBay_Variations {

	/** Parent product meta: the eBay inventory item group key. */
	const META_GROUP_KEY = '_a1wb_group_key';

	/** Cron hook that pushes a sold-out variation's quantity (0) to eBay. */
	const CRON_STOCK = 'a1woobay_variant_stock';

	/**
	 * Variation meta: set to '1' while eBay is believed to show this variation at
	 * quantity 0 (we pushed 0 when it sold out, or the pull sync read 0). A later
	 * restock in WooCommerce is pushed to eBay only while this is set, so ordinary
	 * stock changes are not pushed one by one.
	 */
	const META_EBAY_ZERO = '_a1wb_ebay_qty_zero';

	/**
	 * Parent product meta: ids of variations whose stock change is the ONLY reason
	 * the "Verification needed" notice is showing. The background stock push sends
	 * those changes to eBay itself, so the notice is cleared once the last of them
	 * lands. Any other edit (or a failed push) leaves the notice up.
	 */
	const META_STOCK_PENDING = '_a1wb_stock_pending';

	/** True while we are writing stock pulled FROM eBay, to avoid pushing it back. */
	private static $syncing = false;

	/** Variation ids whose save in progress is a stock-only change the background push will send. */
	private static $auto_pushed = array();

	/** Variable-parent ids WooCommerce is re-syncing from their variations (not a user edit of the parent). */
	private static $sync_parents = array();

	/** Variation ids whose stock change this request is one the background push sends (see on_variation_stock()). */
	private static $stock_events = array();

	/** Variation ids saved this request with a change other than stock. */
	private static $other_edits = array();

	/** Variation ids saved this request with nothing changed (e.g. the untouched rows of a Save changes). */
	private static $unchanged_saves = array();

	/** True while WooCommerce handles the Variations panel's "Save changes" request. */
	private static $variations_ajax = false;

	public static function init(): void {
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'note_stock_only_save' ) );
		add_action( 'wp_ajax_woocommerce_save_variations', array( __CLASS__, 'begin_variations_ajax' ), 1 );
		add_action( 'woocommerce_variable_product_sync_data', array( __CLASS__, 'note_parent_sync' ) );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'forget_parent_sync' ) );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_variation_stock' ) );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_variation_updated' ) );
		add_action( self::CRON_STOCK, array( __CLASS__, 'process_variant_stock' ) );
	}

	// -------------------------------------------------------------------------
	// Detection and keys
	// -------------------------------------------------------------------------

	/** True when this product should be listed as a variation listing. */
	public static function applies( $product, array $m ): bool {
		return $product
			&& $product->is_type( 'variable' )
			&& 'variations' === ( $m['variations'] ?? 'single' );
	}

	/** Existing group key for a product ('' if it has none yet). */
	public static function get_group_key( $product_id ): string {
		return (string) get_post_meta( (int) $product_id, self::META_GROUP_KEY, true );
	}

	private static function new_group_key( $product_id ): string {
		$key = self::get_group_key( $product_id );
		return '' !== $key ? $key : 'a1wb-g' . (int) $product_id;
	}

	/** Enabled (published) variations of a variable product. */
	public static function enabled_variations( $parent ): array {
		$out = array();
		foreach ( $parent->get_children() as $child_id ) {
			$v = wc_get_product( $child_id );
			if ( $v && $v->is_type( 'variation' ) && 'publish' === $v->get_status() ) {
				$out[] = $v;
			}
		}
		return $out;
	}

	// -------------------------------------------------------------------------
	// Attribute -> eBay aspect mapping
	// -------------------------------------------------------------------------

	private static function norm( $s ): string {
		return strtolower( trim( preg_replace( '/\s+/', ' ', (string) $s ) ) );
	}

	/**
	 * Parse the profile's Variation Mapping text.
	 *
	 *   Quality => Letter Grade                 (rename attribute -> eBay aspect)
	 *   Quality: AAAA / Near Mint => AAAA       (rename one value)
	 *
	 * Blank lines and lines starting with # are ignored. Names and values are
	 * matched case-insensitively.
	 *
	 * @return array{aspects: array<string,string>, values: array<string,array<string,string>>}
	 */
	public static function parse_map( string $text ): array {
		$out = array( 'aspects' => array(), 'values' => array() );
		foreach ( preg_split( '/\r\n|\r|\n/', $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line || '#' === $line[0] ) {
				continue;
			}
			$pos = strpos( $line, '=>' );
			if ( false === $pos ) {
				continue;
			}
			$left  = trim( substr( $line, 0, $pos ) );
			$right = trim( substr( $line, $pos + 2 ) );
			if ( '' === $left || '' === $right ) {
				continue;
			}
			$colon = strpos( $left, ':' );
			if ( false !== $colon ) {
				$attr = self::norm( substr( $left, 0, $colon ) );
				$from = self::norm( substr( $left, $colon + 1 ) );
				if ( '' !== $attr && '' !== $from ) {
					$out['values'][ $attr ][ $from ] = $right;
				}
			} else {
				$out['aspects'][ self::norm( $left ) ] = $right;
			}
		}
		return $out;
	}

	/**
	 * The eBay aspects (name => [value]) that identify one variation.
	 *
	 * @return array|WP_Error
	 */
	private static function variant_aspects( $parent, $variation, array $map ) {
		$aspects = array();
		foreach ( $variation->get_attributes() as $key => $value ) {
			$label = wc_attribute_label( $key, $parent );

			if ( '' === (string) $value ) {
				return new WP_Error(
					'any_attribute',
					sprintf(
						/* translators: 1: variation SKU, 2: attribute name */
						__( 'Variation %1$s is set to "Any %2$s". Give every variation a specific value before listing it on eBay.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ),
						A1WooBay_Listing_Builder::get_ebay_sku( $variation ),
						$label
					)
				);
			}

			// Taxonomy attributes store the term slug; show the term name.
			$value_label = (string) $value;
			if ( taxonomy_exists( $key ) ) {
				$term = get_term_by( 'slug', $value, $key );
				if ( $term && ! is_wp_error( $term ) ) {
					$value_label = $term->name;
				}
			}

			$names  = array_unique( array( self::norm( $key ), self::norm( $label ) ) );
			$aspect = $label;
			foreach ( $names as $n ) {
				if ( isset( $map['aspects'][ $n ] ) ) {
					$aspect = $map['aspects'][ $n ];
					break;
				}
			}

			$final = $value_label;
			foreach ( $names as $n ) {
				foreach ( array( self::norm( $value_label ), self::norm( $value ) ) as $vn ) {
					if ( isset( $map['values'][ $n ][ $vn ] ) ) {
						$final = $map['values'][ $n ][ $vn ];
						break 2;
					}
				}
			}

			$aspects[ $aspect ] = array( $final );
		}
		return $aspects;
	}

	// -------------------------------------------------------------------------
	// Payload builder
	// -------------------------------------------------------------------------

	/**
	 * Build everything eBay needs for a variation listing. Nothing is sent.
	 *
	 * @return array{group_key:string,group:array,variants:array,in_stock:int}|WP_Error
	 */
	public static function build_group( $parent, array $m, string $category_id, string $condition, int $template_id = 0 ) {
		$parent_id = $parent->get_id();
		$map       = self::parse_map( (string) ( $m['variation_map'] ?? '' ) );
		$variants  = self::enabled_variations( $parent );

		if ( ! $variants ) {
			return new WP_Error( 'no_variations', __( 'This variable product has no enabled variations to list.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ) );
		}

		$rows       = array();
		$specs      = array(); // aspect name => [values in order of appearance]
		$signatures = array();
		foreach ( $variants as $v ) {
			$va = self::variant_aspects( $parent, $v, $map );
			if ( is_wp_error( $va ) ) {
				return $va;
			}
			if ( ! $va ) {
				return new WP_Error( 'no_attributes', __( 'The variations of this product have no attributes, so eBay cannot tell them apart.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ) );
			}

			$sig = wp_json_encode( $va );
			if ( isset( $signatures[ $sig ] ) ) {
				return new WP_Error(
					'duplicate_variation',
					sprintf(
						/* translators: 1: first SKU, 2: second SKU */
						__( 'Variations %1$s and %2$s end up with identical options on eBay. Each variation needs a unique combination (check the Variation Mapping in the profile).', 'a1-marketplace-sync-with-ebay-for-woocommerce' ),
						$signatures[ $sig ],
						A1WooBay_Listing_Builder::get_ebay_sku( $v )
					)
				);
			}
			$signatures[ $sig ] = A1WooBay_Listing_Builder::get_ebay_sku( $v );

			foreach ( $va as $name => $vals ) {
				foreach ( $vals as $val ) {
					if ( ! in_array( $val, $specs[ $name ] ?? array(), true ) ) {
						$specs[ $name ][] = $val;
					}
				}
			}
			$rows[] = array( 'variation' => $v, 'aspects' => $va );
		}

		// Aspects shared by every variation live on the group; the ones that
		// vary must not also appear there.
		$varying = array_map( array( __CLASS__, 'norm' ), array_keys( $specs ) );
		$common  = array();
		foreach ( A1WooBay_Listing_Builder::aspects( $parent, $m ) as $name => $vals ) {
			if ( ! in_array( self::norm( $name ), $varying, true ) ) {
				$common[ $name ] = $vals;
			}
		}

		$description = A1WooBay_Listing_Builder::description( $parent, $template_id );
		$title       = A1WooBay_Listing_Builder::title( $parent );
		$cond_desc   = A1WooBay_Product_Meta::get_condition_desc( $parent_id ) ?: ( $m['condition_desc'] ?? '' );
		$base_offer  = A1WooBay_Listing_Builder::offer_base( $m, $category_id, $parent_id );
		$parent_pkg  = A1WooBay_Listing_Builder::package_info( $parent );

		$built    = array();
		$skus     = array();
		$in_stock = 0;
		foreach ( $rows as $row ) {
			$v     = $row['variation'];
			$sku   = A1WooBay_Listing_Builder::get_ebay_sku( $v );
			$qty   = A1WooBay_Listing_Builder::get_ebay_quantity( $v );
			$price = A1WooBay_Listing_Builder::calculate_price( $v, $m, $parent_id );

			if ( $price <= 0 ) {
				return new WP_Error(
					'variation_price',
					sprintf(
						/* translators: %s: variation SKU */
						__( 'Variation %s has no price. Set a price on every variation before listing on eBay.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ),
						$sku
					)
				);
			}
			if ( $qty > 0 ) {
				$in_stock++;
			}

			// Variation's own photo, else the parent's main photo (Pro only;
			// both are empty on the free plan).
			$images = A1WooBay_Listing_Builder::image_urls( $v, false );
			if ( ! $images ) {
				$images = A1WooBay_Listing_Builder::image_urls( $parent, false );
			}

			$item = array(
				'availability'         => array(
					'shipToLocationAvailability' => array( 'quantity' => $qty ),
				),
				'condition'            => $condition,
				'conditionDescription' => $cond_desc,
				'product'              => array(
					'title'   => $title,
					'aspects' => $row['aspects'],
				),
			);
			// eBay rejects an empty imageUrls array, so only send it with photos (Pro).
			if ( $images ) {
				$item['product']['imageUrls'] = $images;
			}
			// The variation's own weight/size win; anything it leaves blank comes from the parent.
			$package = array_merge( $parent_pkg ?: array(), A1WooBay_Listing_Builder::package_info( $v ) ?: array() ) ?: null;
			if ( $package ) {
				$item['packageWeightAndSize'] = $package;
			}

			$offer = array_merge(
				array(
					'sku'                => $sku,
					'availableQuantity'  => $qty,
					'listingDescription' => $description,
					'pricingSummary'     => array(
						'price' => array(
							'currency' => $m['currency'] ?: 'USD',
							'value'    => number_format( $price, 2, '.', '' ),
						),
					),
				),
				$base_offer
			);

			$skus[]  = $sku;
			$built[] = array(
				'id'             => $v->get_id(),
				'sku'            => $sku,
				'quantity'       => $qty,
				'price'          => $price,
				'aspects'        => $row['aspects'],
				'inventory_item' => $item,
				'offer'          => $offer,
			);
		}

		$specifications = array();
		foreach ( $specs as $name => $vals ) {
			$specifications[] = array( 'name' => $name, 'values' => $vals );
		}

		$group = array(
			'title'       => $title,
			'description' => $description,
			'aspects'     => $common,
			'variantSKUs' => $skus,
			'variesBy'    => array( 'specifications' => $specifications ),
		);
		$group_images = A1WooBay_Listing_Builder::image_urls( $parent );
		if ( $group_images ) {
			$group['imageUrls'] = $group_images;
		}

		return array(
			'group_key' => self::new_group_key( $parent_id ),
			'group'     => $group,
			'variants'  => $built,
			'in_stock'  => $in_stock,
		);
	}

	// -------------------------------------------------------------------------
	// eBay operations. Each returns array{success:bool,message:string,...}.
	// -------------------------------------------------------------------------

	private static function fail( string $message ): array {
		return array( 'success' => false, 'message' => $message );
	}

	/**
	 * Push every variation's inventory item, the group, and every offer.
	 * Does not publish and does not change the listing status - callers do.
	 */
	public static function verify( $parent, array $m, string $category_id, string $condition, int $template_id = 0 ): array {
		$parent_id = $parent->get_id();

		$built = self::build_group( $parent, $m, $category_id, $condition, $template_id );
		if ( is_wp_error( $built ) ) {
			return self::fail( $built->get_error_message() );
		}
		if ( $built['in_stock'] < 1 ) {
			return self::fail( __( 'None of the variations are in stock. eBay needs at least one variation with a quantity of 1 or more to publish.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ) );
		}

		$api = A1WooBay_API::get_instance();

		foreach ( $built['variants'] as $variant ) {
			$res = $api->create_or_update_inventory_item( $variant['sku'], $variant['inventory_item'] );
			if ( is_wp_error( $res ) ) {
				A1WooBay_Product_Meta::set_listing_error( $parent_id, $res->get_error_message() );
				/* translators: 1: variation SKU, 2: eBay error message */
				return self::fail( sprintf( __( 'Inventory item error for %1$s: %2$s', 'a1-marketplace-sync-with-ebay-for-woocommerce' ), $variant['sku'], $res->get_error_message() ) );
			}
			$pushed = (int) ( $variant['inventory_item']['availability']['shipToLocationAvailability']['quantity'] ?? 0 );
			self::set_ebay_zero( (int) $variant['id'], $pushed <= 0 );
		}

		$res = $api->create_or_replace_inventory_item_group( $built['group_key'], $built['group'] );
		if ( is_wp_error( $res ) ) {
			A1WooBay_Product_Meta::set_listing_error( $parent_id, $res->get_error_message() );
			/* translators: %s: eBay error message */
			return self::fail( sprintf( __( 'Variation group error: %s', 'a1-marketplace-sync-with-ebay-for-woocommerce' ), $res->get_error_message() ) );
		}

		foreach ( $built['variants'] as $variant ) {
			$res = $api->create_or_update_offer( $variant['sku'], $variant['offer'] );
			if ( is_wp_error( $res ) ) {
				A1WooBay_Product_Meta::set_listing_error( $parent_id, $res->get_error_message() );
				/* translators: 1: variation SKU, 2: eBay error message */
				return self::fail( sprintf( __( 'Offer error for %1$s: %2$s', 'a1-marketplace-sync-with-ebay-for-woocommerce' ), $variant['sku'], $res->get_error_message() ) );
			}
			A1WooBay_Product_Meta::set_offer_id( $variant['id'], $res['offerId'] );
		}

		// The group key doubles as the parent's "offer id" so the existing
		// "verify first" checks keep working.
		update_post_meta( $parent_id, self::META_GROUP_KEY, $built['group_key'] );
		A1WooBay_Product_Meta::set_offer_id( $parent_id, $built['group_key'] );
		A1WooBay_Product_Meta::clear_needs_revision( $parent_id );

		return array(
			'success'   => true,
			'message'   => 'ok',
			'group_key' => $built['group_key'],
			'variants'  => count( $built['variants'] ),
		);
	}

	/** Publish the whole group as one multi-variation listing. */
	public static function publish( int $parent_id ): array {
		$key = self::get_group_key( $parent_id );
		if ( '' === $key ) {
			return self::fail( __( 'No eBay variation group found. Verify this listing first.', 'a1-marketplace-sync-with-ebay-for-woocommerce' ) );
		}

		$res = A1WooBay_API::get_instance()->publish_offer_by_inventory_item_group( $key );
		if ( is_wp_error( $res ) ) {
			A1WooBay_Product_Meta::set_listing_error( $parent_id, $res->get_error_message() );
			/* translators: %s: eBay error message */
			return self::fail( sprintf( __( 'Publish failed: %s', 'a1-marketplace-sync-with-ebay-for-woocommerce' ), $res->get_error_message() ) );
		}

		$listing_id = $res['listingId'] ?? '';
		A1WooBay_Product_Meta::set_listing_active( $parent_id, $listing_id );

		return array( 'success' => true, 'message' => 'ok', 'listing_id' => $listing_id );
	}

	/** Push the latest data for every variation, then publish the group again. */
	public static function revise( $parent, array $m, string $category_id, string $condition, int $template_id = 0 ): array {
		$res = self::verify( $parent, $m, $category_id, $condition, $template_id );
		if ( ! $res['success'] ) {
			return $res;
		}
		return self::publish( $parent->get_id() );
	}

	/** End the whole variation listing on eBay. */
	public static function end( int $parent_id ): array {
		$key = self::get_group_key( $parent_id );
		if ( '' !== $key ) {
			$res = A1WooBay_API::get_instance()->withdraw_offer_by_inventory_item_group( $key );
			if ( is_wp_error( $res ) ) {
				/* translators: %s: eBay error message */
				return self::fail( sprintf( __( 'End listing failed: %s', 'a1-marketplace-sync-with-ebay-for-woocommerce' ), $res->get_error_message() ) );
			}
		}
		A1WooBay_Product_Meta::set_listing_ended( $parent_id );
		return array( 'success' => true, 'message' => 'Listing ended.' );
	}

	// -------------------------------------------------------------------------
	// Stock
	// -------------------------------------------------------------------------

	/**
	 * The profile/category/condition/template saved for a parent product, as
	 * used by revise, or null if the product is not fully set up.
	 */
	private static function saved_context( int $parent_id ): ?array {
		$profile_id = A1WooBay_Product_Meta::get_profile_id( $parent_id );
		if ( ! $profile_id ) {
			return null;
		}
		$m    = A1WooBay_Profiles::get_meta( $profile_id );
		$cat  = A1WooBay_Product_Meta::get_product_category_id( $parent_id ) ?: ( $m['category_id'] ?? '' );
		$cond = get_post_meta( $parent_id, '_a1wb_ebay_condition', true ) ?: ( $m['condition'] ?? '' );
		if ( '' === (string) $cat || '' === (string) $cond ) {
			return null;
		}
		return array(
			'm'    => $m,
			'cat'  => (string) $cat,
			'cond' => (string) $cond,
			'tpl'  => A1WooBay_Product_Meta::get_template_id( $parent_id ),
		);
	}

	/** Remember whether eBay is believed to show this variation at quantity 0. */
	private static function set_ebay_zero( int $variation_id, bool $zero ): void {
		if ( $zero ) {
			update_post_meta( $variation_id, self::META_EBAY_ZERO, '1' );
		} else {
			delete_post_meta( $variation_id, self::META_EBAY_ZERO );
		}
	}

	/**
	 * woocommerce_variation_set_stock: when a variation of a LIVE variation
	 * listing sells out, schedule a background push of its quantity (0) so
	 * eBay stops selling it. When a variation that eBay shows at 0 is restocked
	 * in WooCommerce, schedule the same push so the new quantity reaches eBay
	 * (otherwise the next pull sync would copy eBay's 0 back). Other stock
	 * changes are reconciled by the regular pull sync, which matches how
	 * simple products behave.
	 *
	 * The eBay call runs from WP-Cron so a storefront checkout never waits
	 * on the eBay API.
	 */
	public static function on_variation_stock( $variation ): void {
		if ( ! self::stock_push_applies( $variation ) ) {
			return;
		}

		// Remember this request's stock change, for on_variation_updated(): a sale
		// reduces stock without a normal save, so note_stock_only_save() never sees it.
		self::$stock_events[ $variation->get_id() ] = true;

		$args = array( $variation->get_id() );
		if ( ! wp_next_scheduled( self::CRON_STOCK, $args ) ) {
			wp_schedule_single_event( time() + 10, self::CRON_STOCK, $args );
		}
	}

	/**
	 * Whether a stock change on this variation is sent to eBay by the background
	 * push: its listing is live and the variation is at zero, or eBay is believed
	 * to show it at zero (a restock).
	 */
	private static function stock_push_applies( $variation ): bool {
		if ( self::$syncing || ! $variation ) {
			return false;
		}
		$qty       = $variation->get_stock_quantity();
		$zero      = ( null !== $qty && (int) $qty <= 0 ) || 'outofstock' === $variation->get_stock_status();
		$ebay_zero = '1' === (string) get_post_meta( $variation->get_id(), self::META_EBAY_ZERO, true );
		if ( ! $zero && ! $ebay_zero ) {
			return false;
		}

		$parent_id = $variation->get_parent_id();
		return $parent_id
			&& A1WooBay_Product_Meta::STATUS_ACTIVE === A1WooBay_Product_Meta::get_status( $parent_id )
			&& '' !== self::get_group_key( $parent_id );
	}

	/**
	 * woocommerce_before_product_object_save: spot a variation save that changes
	 * nothing but stock AND that the background push will send, so
	 * on_variation_updated() can clear the "Verification needed" notice again
	 * once the push succeeds.
	 */
	public static function note_stock_only_save( $product ): void {
		if ( ! $product || ! $product->get_id() || ! $product->is_type( 'variation' ) ) {
			return;
		}
		// Which real changes does this save make? The Variations panel posts every
		// row on "Save changes", including values WooCommerce treats as changed only
		// because of formatting (menu order, shipping class, an empty image id), so
		// only the values that feed the eBay listing count, and only if they differ.
		$id      = $product->get_id();
		$old     = $product->get_data();
		$stock   = false;
		$listing = false;
		foreach ( $product->get_changes() as $key => $new ) {
			if ( ! array_key_exists( $key, $old ) || self::prop_str( $old[ $key ] ) === self::prop_str( $new ) ) {
				continue;
			}
			if ( in_array( $key, array( 'stock_quantity', 'stock_status', 'manage_stock' ), true ) ) {
				$stock = true;
			} elseif ( in_array( $key, self::LISTING_PROPS, true ) ) {
				$listing = true;
			}
		}

		if ( $listing ) {
			self::$other_edits[ $id ] = true;
		} elseif ( ! $stock ) {
			// Nothing that matters changed: an untouched row of "Save changes".
			self::$unchanged_saves[ $id ] = true;
		} elseif ( self::stock_push_applies( $product ) ) {
			self::$auto_pushed[ $id ] = true;
		}
	}

	/** Variation properties that end up on the eBay listing (other than stock). */
	const LISTING_PROPS = array(
		'regular_price', 'sale_price', 'price', 'date_on_sale_from', 'date_on_sale_to',
		'attributes', 'sku', 'global_unique_id', 'description', 'weight', 'length',
		'width', 'height', 'image_id', 'status', 'name',
	);

	/** A comparable string for a property value ('' and 0 and null are the same "empty"). */
	private static function prop_str( $value ): string {
		if ( $value instanceof WC_DateTime ) {
			return (string) $value->getTimestamp();
		}
		if ( is_array( $value ) ) {
			ksort( $value );
			return (string) wp_json_encode( $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}
		$value = null === $value ? '' : trim( (string) $value );
		return ( is_numeric( $value ) && 0.0 === (float) $value ) ? '' : $value;
	}

	/**
	 * woocommerce_variable_product_sync_data: WooCommerce is about to re-save a
	 * variable parent only to refresh its price range and stock status from its
	 * variations. This happens after every variation save in the admin and after
	 * a sale. It is not an edit of the parent, so it must not raise the
	 * "Verification needed" notice for a stock change the background push sends.
	 */
	public static function note_parent_sync( $product ): void {
		if ( $product && $product->get_id() ) {
			self::$sync_parents[ $product->get_id() ] = true;
		}
	}

	/** wp_ajax_woocommerce_save_variations (priority 1): the Variations panel's "Save changes" is starting. */
	public static function begin_variations_ajax(): void {
		self::$variations_ajax = true;
	}

	/** woocommerce_after_product_object_save: the sync save (if any) is over. */
	public static function forget_parent_sync( $product ): void {
		if ( $product && $product->get_id() ) {
			unset( self::$sync_parents[ $product->get_id() ] );
		}
	}

	/**
	 * Called when a variable parent is saved: true if this save is WooCommerce's
	 * own sync AND a stock push for one of its variations is already waiting (so
	 * that push, not the notice, is what brings eBay up to date). Any other
	 * parent save, or a sync with nothing queued, still raises the notice.
	 */
	public static function skip_parent_sync_flag( int $parent_id ): bool {
		// "Save changes" in the Variations panel re-saves the parent (default
		// attributes) before it saves the variations, then again to sync. Neither
		// is an edit of the parent; the variation saves decide what to flag.
		if ( self::$variations_ajax ) {
			return true;
		}
		if ( empty( self::$sync_parents[ $parent_id ] ) ) {
			return false;
		}
		unset( self::$sync_parents[ $parent_id ] );
		if ( self::pending_ids( $parent_id ) ) {
			return true;
		}
		$parent = wc_get_product( $parent_id );
		if ( ! $parent ) {
			return false;
		}
		foreach ( $parent->get_children() as $variation_id ) {
			if ( wp_next_scheduled( self::CRON_STOCK, array( (int) $variation_id ) ) ) {
				return true;
			}
		}
		return false;
	}

	/** @return int[] Variation ids with an unsent stock-only change (see META_STOCK_PENDING). */
	private static function pending_ids( int $parent_id ): array {
		$ids = get_post_meta( $parent_id, self::META_STOCK_PENDING, true );
		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}

	/** Forget pending stock-only changes: the notice now has some other reason to show, or was cleared. */
	public static function clear_stock_pending( int $parent_id ): void {
		delete_post_meta( $parent_id, self::META_STOCK_PENDING );
	}

	/** Cron callback for on_variation_stock(). */
	public static function process_variant_stock( $variation_id ): void {
		$variation = wc_get_product( (int) $variation_id );
		if ( ! $variation ) {
			return;
		}
		$parent_id = $variation->get_parent_id();
		$parent    = $parent_id ? wc_get_product( $parent_id ) : null;
		if ( ! $parent
			|| A1WooBay_Product_Meta::STATUS_ACTIVE !== A1WooBay_Product_Meta::get_status( $parent_id ) ) {
			return;
		}

		// This variation's change is being handled now; if the push fails the
		// notice simply stays up (it is only cleared on success, below).
		$pending     = self::pending_ids( $parent_id );
		$was_pending = in_array( (int) $variation_id, $pending, true );
		if ( $was_pending ) {
			$pending = array_values( array_diff( $pending, array( (int) $variation_id ) ) );
			if ( $pending ) {
				update_post_meta( $parent_id, self::META_STOCK_PENDING, $pending );
			} else {
				self::clear_stock_pending( $parent_id );
			}
		}

		$ctx = self::saved_context( $parent_id );
		if ( ! $ctx ) {
			return;
		}
		$built = self::build_group( $parent, $ctx['m'], $ctx['cat'], $ctx['cond'], $ctx['tpl'] );
		if ( is_wp_error( $built ) ) {
			return;
		}

		// Last variation gone: end the whole listing, like a simple product.
		if ( $built['in_stock'] < 1 ) {
			self::end( $parent_id );
			return;
		}

		$api = A1WooBay_API::get_instance();
		foreach ( $built['variants'] as $variant ) {
			if ( (int) $variant['id'] === (int) $variation_id ) {
				$res = $api->create_or_update_inventory_item( $variant['sku'], $variant['inventory_item'] );
				if ( ! is_wp_error( $res ) ) {
					$pushed = (int) ( $variant['inventory_item']['availability']['shipToLocationAvailability']['quantity'] ?? 0 );
					self::set_ebay_zero( (int) $variation_id, $pushed <= 0 );

					// The offer carries its own availableQuantity, and Verify sends it
					// too. Sending only the inventory item took a sell-out through, but
					// a restock from zero stayed at 0 on the live listing until a
					// Verify, so send the variation's offer as well.
					$offer_res = $api->create_or_update_offer( $variant['sku'], $variant['offer'] );

					// The last stock-only change is on eBay: nothing left to verify.
					if ( ! is_wp_error( $offer_res ) && $was_pending && ! self::pending_ids( $parent_id ) ) {
						A1WooBay_Product_Meta::clear_needs_revision( $parent_id );
					}
				}
				return;
			}
		}
	}

	/** woocommerce_update_product_variation: a live listing needs re-verifying. */
	public static function on_variation_updated( $variation_id ): void {
		if ( self::$syncing ) {
			return;
		}
		$variation_id = (int) $variation_id;
		// Stock-only: either a save we saw (note_stock_only_save) or a stock change
		// that bypasses save(), such as a sale, with nothing else edited.
		$auto = ! empty( self::$auto_pushed[ $variation_id ] )
			|| ( ! empty( self::$stock_events[ $variation_id ] ) && empty( self::$other_edits[ $variation_id ] ) );
		$unchanged = ! empty( self::$unchanged_saves[ $variation_id ] ) && empty( self::$stock_events[ $variation_id ] );
		unset( self::$auto_pushed[ $variation_id ], self::$stock_events[ $variation_id ], self::$other_edits[ $variation_id ], self::$unchanged_saves[ $variation_id ] );
		if ( $unchanged ) {
			return;
		}

		$parent_id = wp_get_post_parent_id( $variation_id );
		if ( ! $parent_id || A1WooBay_Product_Meta::STATUS_ACTIVE !== A1WooBay_Product_Meta::get_status( $parent_id ) ) {
			return;
		}

		if ( $auto ) {
			// Stock-only change that the background push sends. Keep the notice up
			// until it lands, but remember it is the only reason for it - unless
			// the notice is already showing for some other edit.
			$pending = self::pending_ids( $parent_id );
			if ( ! A1WooBay_Product_Meta::needs_revision( $parent_id ) ) {
				A1WooBay_Product_Meta::flag_needs_revision( $parent_id );
				$pending = array();
			} elseif ( ! $pending ) {
				return;
			}
			$pending[] = $variation_id;
			update_post_meta( $parent_id, self::META_STOCK_PENDING, array_values( array_unique( $pending ) ) );
			return;
		}

		A1WooBay_Product_Meta::flag_needs_revision( $parent_id );
	}

	/**
	 * Pull quantity (and optionally price) from eBay into each variation.
	 * Called per parent product by A1WooBay_Sync::run_pull_sync().
	 *
	 * @return array{updated:int,errors:int,log:string[]}
	 */
	public static function pull_sync( $parent, bool $pull_price ): array {
		$api     = A1WooBay_API::get_instance();
		$updated = 0;
		$errors  = 0;
		$log     = array();

		self::$syncing = true;
		try {
			foreach ( self::enabled_variations( $parent ) as $v ) {
				$sku     = A1WooBay_Listing_Builder::get_ebay_sku( $v );
				$changed = false;

				$inv = $api->get_inventory_item( $sku );
				if ( ! is_wp_error( $inv ) && isset( $inv['availability']['shipToLocationAvailability']['quantity'] ) ) {
					$ebay_qty = (int) $inv['availability']['shipToLocationAvailability']['quantity'];
					self::set_ebay_zero( $v->get_id(), $ebay_qty <= 0 );
					$wc_qty   = (int) $v->get_stock_quantity();
					if ( $ebay_qty !== $wc_qty ) {
						$v->set_manage_stock( true );
						$v->set_stock_quantity( $ebay_qty );
						$v->set_stock_status( $ebay_qty > 0 ? 'instock' : 'outofstock' );
						$changed = true;
						$log[]   = "#{$v->get_id()} qty {$wc_qty}→{$ebay_qty}";
					}
				} else {
					$errors++;
				}

				$offer_id = A1WooBay_Product_Meta::get_offer_id( $v->get_id() );
				if ( $pull_price && $offer_id ) {
					$offer = $api->get_offer( $offer_id );
					if ( ! is_wp_error( $offer ) && isset( $offer['pricingSummary']['price']['value'] ) ) {
						$ebay_price = (float) $offer['pricingSummary']['price']['value'];
						$wc_price   = (float) $v->get_regular_price();
						if ( abs( $ebay_price - $wc_price ) > 0.001 ) {
							$v->set_regular_price( (string) $ebay_price );
							$changed = true;
							$log[]   = "#{$v->get_id()} price {$wc_price}→{$ebay_price}";
						}
					}
				}

				if ( $changed ) {
					$v->save();
					$updated++;
				}

				usleep( 150000 ); // Avoid hammering the API.
			}
		} finally {
			self::$syncing = false;
		}

		return array( 'updated' => $updated, 'errors' => $errors, 'log' => $log );
	}
}
