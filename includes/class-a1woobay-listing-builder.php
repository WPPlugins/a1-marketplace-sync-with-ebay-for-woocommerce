<?php

/**
 * A1-WooBay - Listing builder
 *
 * Single place that turns a WooCommerce product + eBay profile into the
 * eBay Inventory API payloads (inventory item + offer), and that owns the
 * small helpers every listing path shares: the eBay SKU for a product, the
 * eBay quantity for a product, price calculation, title trimming, aspects,
 * description and image URLs.
 *
 * Before 1.3.0 this logic was copy-pasted in A1WooBay_Ajax::verify_product()
 * and A1WooBay_Ajax::do_revise(). A1WooBay_Variations reuses the same pieces
 * to build one inventory item per variation of a variable product.
 *
 * Freemius note: the Pro-only blocks below (image sync, description
 * templates) are isolated `aw_fs()->is__premium_only()` conditions - the
 * only form the Freemius build step strips from the free zip. Do not
 * combine them with && / || or negate them.
 *
 * @package A1_WooBay
 * @since   1.3.0
 */
if ( !defined( 'ABSPATH' ) ) {
    exit;
}
class A1WooBay_Listing_Builder {
    /** Prefix for the SKU used on eBay when a WooCommerce product has none. */
    const GENERATED_SKU_PREFIX = 'a1wb-';

    // -------------------------------------------------------------------------
    // SKU helpers
    // -------------------------------------------------------------------------
    /**
     * The SKU this plugin uses for a product on eBay: the WooCommerce SKU if
     * set, otherwise a deterministic generated one (a1wb-<product id>).
     *
     * The generated SKU is never written to WooCommerce - it only exists on
     * eBay - so find_product_by_ebay_sku() must be used to map it back.
     */
    public static function get_ebay_sku( $product ) : string {
        $sku = (string) $product->get_sku();
        return ( '' !== $sku ? $sku : self::GENERATED_SKU_PREFIX . $product->get_id() );
    }

    /**
     * The eBay SKU for a product that should already exist on eBay, or ''
     * when we cannot know it.
     *
     * A real WooCommerce SKU is always trusted. A generated a1wb-<id> SKU is
     * only trusted if this plugin has an offer saved for the product (i.e. it
     * created the listing); otherwise an adopted listing with an unknown eBay
     * SKU would cause a failed eBay lookup on every sync.
     */
    public static function get_known_ebay_sku( $product ) : string {
        $sku = (string) $product->get_sku();
        if ( '' !== $sku ) {
            return $sku;
        }
        return ( A1WooBay_Product_Meta::get_offer_id( $product->get_id() ) ? self::get_ebay_sku( $product ) : '' );
    }

    /**
     * Map an eBay SKU back to a WooCommerce product (or variation).
     *
     * 1. A real WooCommerce SKU (also matches variation SKUs).
     * 2. A generated "a1wb-<id>" SKU, if that product or variation exists.
     */
    public static function find_product_by_ebay_sku( string $sku ) {
        if ( '' === $sku ) {
            return null;
        }
        $product_id = wc_get_product_id_by_sku( $sku );
        if ( $product_id ) {
            $product = wc_get_product( $product_id );
            return ( $product ? $product : null );
        }
        $prefix = preg_quote( self::GENERATED_SKU_PREFIX, '/' );
        if ( preg_match( '/^' . $prefix . '(\\d+)$/', $sku, $m ) ) {
            $product = wc_get_product( (int) $m[1] );
            if ( $product ) {
                return $product;
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Quantity
    // -------------------------------------------------------------------------
    /**
     * Quantity to send to eBay for a product.
     *
     * - Stock managed: the real stock, never below 0.
     * - Stock not managed: 1 if in stock, 0 if WooCommerce says out of stock.
     *
     * Previously this was max(1, stock ?: 1), which listed out-of-stock
     * products with a quantity of 1. A quantity of 0 cannot be published, so
     * callers refuse to verify/revise a product that returns 0 here.
     */
    public static function get_ebay_quantity( $product ) : int {
        if ( $product->get_manage_stock() ) {
            return max( 0, (int) $product->get_stock_quantity() );
        }
        return ( 'outofstock' === $product->get_stock_status() ? 0 : 1 );
    }

    // -------------------------------------------------------------------------
    // Price and title
    // -------------------------------------------------------------------------
    /**
     * @param WC_Product $product      Product whose price is used (a variation for variants).
     * @param array      $profile_meta Profile meta.
     * @param int        $meta_id      Post that holds the per-product price override
     *                                 (_a1wb_price_type/_value). Defaults to $product itself;
     *                                 for variations it is the parent product.
     */
    public static function calculate_price( $product, $profile_meta, int $meta_id = 0 ) : float {
        $meta_id = ( $meta_id ? $meta_id : $product->get_id() );
        // Product-level override takes priority over profile setting.
        $prod_type = get_post_meta( $meta_id, '_a1wb_price_type', true );
        if ( $prod_type ) {
            $type = $prod_type;
            $val = (float) get_post_meta( $meta_id, '_a1wb_price_value', true );
        } else {
            $type = $profile_meta['price_type'] ?? 'none';
            $val = (float) ($profile_meta['price_value'] ?? 0);
        }
        switch ( $type ) {
            case 'sale_price':
                $price = (float) (( $product->get_sale_price() ?: $product->get_price() ));
                break;
            case 'regular_price':
                $price = (float) $product->get_regular_price();
                break;
            case 'percent':
                $price = (float) $product->get_price() * (1 + $val / 100);
                break;
            case 'fixed':
                $price = $val;
                break;
            default:
                $price = (float) $product->get_price();
        }
        return round( $price, 2 );
    }

    public static function truncate_title( $title ) : string {
        if ( mb_strlen( $title ) <= 80 ) {
            return $title;
        }
        $trimmed = mb_substr( $title, 0, 80 );
        $last_space = mb_strrpos( $trimmed, ' ' );
        if ( $last_space > 50 ) {
            $trimmed = mb_substr( $trimmed, 0, $last_space );
        }
        return rtrim( $trimmed );
    }

    /** Listing title: per-product custom title > product name (both trimmed to 80). */
    public static function title( $product, int $meta_id = 0 ) : string {
        $meta_id = ( $meta_id ? $meta_id : $product->get_id() );
        $custom_title = A1WooBay_Product_Meta::get_custom_title( $meta_id );
        return ( $custom_title ? self::truncate_title( $custom_title ) : self::truncate_title( $product->get_name() ) );
    }

    // -------------------------------------------------------------------------
    // Images, aspects, description
    // -------------------------------------------------------------------------
    /**
     * Image URLs for a product (Pro only - see A1WooBay_License::allow_image_sync()).
     *
     * The block below is stripped entirely from the free/wp.org build
     * (WordPress.org Guideline 5) by Freemius's code-stripping build step.
     * It must be an isolated is__premium_only() condition (no && / || in the
     * same expression) - confirmed against an actual Freemius-generated free
     * zip that a compound condition does NOT get stripped, only this exact
     * documented form does.
     *
     * @param bool $include_gallery False for a variation: its own main image only.
     */
    public static function image_urls( $product, bool $include_gallery = true ) : array {
        $image_urls = array();
        return $image_urls;
    }

    /**
     * Aspects (item specifics) for a product, as eBay expects: name => [values].
     * Sources, lowest to highest priority: the profile's item specifics,
     * Brand (default "Unbranded") and MPN, then the product's own specifics.
     *
     * @param int $meta_id Post holding the per-product identifiers/specifics
     *                     (defaults to $product; the parent for variations).
     */
    public static function aspects( $product, array $m, int $meta_id = 0 ) : array {
        $meta_id = ( $meta_id ? $meta_id : $product->get_id() );
        $aspects = array();
        foreach ( $m['item_specifics'] ?? array() as $spec ) {
            if ( empty( $spec['name'] ) ) {
                continue;
            }
            if ( 'attribute' === ($spec['source'] ?? 'custom') ) {
                $val = $product->get_attribute( $spec['value'] ?? '' );
                if ( $val ) {
                    $aspects[$spec['name']] = array($val);
                }
            } elseif ( !empty( $spec['value'] ) ) {
                $aspects[$spec['name']] = array($spec['value']);
            }
        }
        // Per-product identifiers: Brand and MPN override/supplement profile aspects.
        $prod_brand = A1WooBay_Product_Meta::get_brand( $meta_id );
        $prod_mpn = A1WooBay_Product_Meta::get_mpn( $meta_id );
        if ( $prod_brand ) {
            $aspects['Brand'] = array($prod_brand);
        } elseif ( !isset( $aspects['Brand'] ) ) {
            $aspects['Brand'] = array('Unbranded');
        }
        if ( $prod_mpn ) {
            $aspects['MPN'] = array($prod_mpn);
        }
        // Per-product item specifics: merge on top of profile (product wins on conflict).
        foreach ( A1WooBay_Product_Meta::get_item_specifics( $meta_id ) as $pspec ) {
            if ( empty( $pspec['name'] ) ) {
                continue;
            }
            if ( 'attribute' === ($pspec['source'] ?? 'custom') ) {
                $val = $product->get_attribute( $pspec['value'] ?? '' );
                if ( $val ) {
                    $aspects[$pspec['name']] = array($val);
                }
            } elseif ( !empty( $pspec['value'] ) ) {
                $aspects[$pspec['name']] = array($pspec['value']);
            }
        }
        return $aspects;
    }

    /**
     * Listing description: the Pro description template if one is assigned,
     * otherwise the product's own description.
     *
     * Description Templates are a Pro-only feature (WordPress.org Guideline 5)
     * - physically absent from the free/wp.org build.
     */
    public static function description( $product, int $template_id = 0 ) : string {
        $description = '';
        if ( !$description ) {
            $description = '<p>' . wp_kses_post( ( $product->get_description() ?: $product->get_short_description() ) ) . '</p>';
        }
        return $description;
    }

    /** WooCommerce weight -> eBay packageWeightAndSize block, or null if no weight. */
    public static function package_weight( $product ) : ?array {
        $weight = (float) $product->get_weight();
        if ( $weight <= 0 ) {
            return null;
        }
        $wc_weight_unit = get_option( 'woocommerce_weight_unit', 'lbs' );
        $ebay_weight_unit_map = array(
            'lbs' => 'POUND',
            'oz'  => 'OUNCE',
            'kg'  => 'KILOGRAM',
            'g'   => 'GRAM',
        );
        return array(
            'weight' => array(
                'value' => $weight,
                'unit'  => $ebay_weight_unit_map[$wc_weight_unit] ?? 'POUND',
            ),
        );
    }

    /**
     * WooCommerce length/width/height -> eBay packageWeightAndSize.dimensions block,
     * or null unless all three are set. eBay needs dimensions (as well as weight)
     * for calculated shipping and rejects the publish with "invalid shipping package
     * details" without them.
     */
    public static function package_dimensions( $product ) : ?array {
        $length = (float) $product->get_length();
        $width = (float) $product->get_width();
        $height = (float) $product->get_height();
        if ( $length <= 0 || $width <= 0 || $height <= 0 ) {
            return null;
        }
        // eBay accepts INCH, FEET, CENTIMETER, METER. factor converts from the WooCommerce unit.
        $units = array(
            'in' => array('INCH', 1),
            'yd' => array('FEET', 3),
            'cm' => array('CENTIMETER', 1),
            'mm' => array('CENTIMETER', 0.1),
            'm'  => array('METER', 1),
        );
        list( $ebay_unit, $factor ) = $units[get_option( 'woocommerce_dimension_unit', 'in' )] ?? array('INCH', 1);
        return array(
            'dimensions' => array(
                'length' => round( $length * $factor, 2 ),
                'width'  => round( $width * $factor, 2 ),
                'height' => round( $height * $factor, 2 ),
                'unit'   => $ebay_unit,
            ),
        );
    }

    /** Weight and dimensions together: the packageWeightAndSize block, or null if neither is set. */
    public static function package_info( $product ) : ?array {
        $package = array_merge( ( self::package_weight( $product ) ?: array() ), ( self::package_dimensions( $product ) ?: array() ) );
        return ( $package ?: null );
    }

    /**
     * The offer fields that are identical for every offer of a listing
     * (everything except sku, quantity, price and description).
     */
    public static function offer_base( array $m, string $category_id, int $meta_id ) : array {
        $offer = array(
            'marketplaceId'       => A1WooBay_API::MARKETPLACE,
            'format'              => 'FIXED_PRICE',
            'categoryId'          => $category_id,
            'listingDuration'     => ( get_post_meta( $meta_id, '_a1wb_prod_duration', true ) ?: (( $m['duration'] ?: 'GTC' )) ),
            'listingPolicies'     => array(
                'fulfillmentPolicyId' => $m['policy_ship'] ?? '',
                'returnPolicyId'      => $m['policy_return'] ?? '',
            ),
            'merchantLocationKey' => A1WooBay_API::LOCATION_KEY,
        );
        if ( !empty( $m['policy_pay'] ) ) {
            $offer['listingPolicies']['paymentPolicyId'] = $m['policy_pay'];
        }
        if ( !empty( $m['category2_id'] ) ) {
            $offer['secondaryCategoryId'] = $m['category2_id'];
        }
        return $offer;
    }

    // -------------------------------------------------------------------------
    // Payload builder (simple products)
    // -------------------------------------------------------------------------
    /**
     * Build the eBay inventory item + offer payloads for a simple product.
     *
     * No validation happens here (missing category, policies, price, stock):
     * callers decide what is an error for their flow. Nothing is sent to eBay.
     *
     * @param WC_Product $product     The product to list.
     * @param array      $m           Profile meta (A1WooBay_Profiles::get_meta()).
     * @param string     $category_id Effective eBay category ID.
     * @param string     $condition   Effective eBay condition enum.
     * @param int        $template_id Description template ID (Pro), 0 for none.
     * @return array{sku:string,quantity:int,price:float,inventory_item:array,offer:array}
     */
    public static function build(
        $product,
        array $m,
        string $category_id,
        string $condition,
        int $template_id = 0
    ) : array {
        $product_id = $product->get_id();
        $sku = self::get_ebay_sku( $product );
        $quantity = self::get_ebay_quantity( $product );
        $prod_upc = A1WooBay_Product_Meta::get_upc( $product_id );
        $cond_desc = ( A1WooBay_Product_Meta::get_condition_desc( $product_id ) ?: $m['condition_desc'] ?? '' );
        $inventory_item = array(
            'availability'         => array(
                'shipToLocationAvailability' => array(
                    'quantity' => $quantity,
                ),
            ),
            'condition'            => $condition,
            'conditionDescription' => $cond_desc,
            'product'              => array(
                'title'   => self::title( $product ),
                'aspects' => self::aspects( $product, $m ),
            ),
        );
        // eBay rejects an empty imageUrls array ("imageUrls cannot be null or
        // empty"), so only send the key when there are photos (Pro).
        $image_urls = self::image_urls( $product );
        if ( $image_urls ) {
            $inventory_item['product']['imageUrls'] = $image_urls;
        }
        // UPC if set (eBay uses GTINs for catalog matching).
        if ( $prod_upc ) {
            $inventory_item['product']['upc'] = array($prod_upc);
        }
        $package = self::package_info( $product );
        if ( $package ) {
            $inventory_item['packageWeightAndSize'] = $package;
        }
        $price = self::calculate_price( $product, $m );
        $offer = array_merge( array(
            'sku'                => $sku,
            'availableQuantity'  => $quantity,
            'listingDescription' => self::description( $product, $template_id ),
            'pricingSummary'     => array(
                'price' => array(
                    'currency' => ( $m['currency'] ?: 'USD' ),
                    'value'    => number_format(
                        $price,
                        2,
                        '.',
                        ''
                    ),
                ),
            ),
        ), self::offer_base( $m, $category_id, $product_id ) );
        return array(
            'sku'            => $sku,
            'quantity'       => $quantity,
            'price'          => $price,
            'inventory_item' => $inventory_item,
            'offer'          => $offer,
        );
    }

}
