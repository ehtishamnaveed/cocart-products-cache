<?php
/**
 * Plugin Name:       CoCart Products Cache
 * Description:       Serves /cocart/v2/products and /cocart/v2/products/{id} from a static JSON file. Zero DB queries per request. Incremental updates — only changed products are rewritten in the cache.
 * Version:           4.1.1
 * Requires at least: 6.3
 * Requires PHP:      7.4
 * License:           GPL-2.0-or-later
 * Requires Plugins:  cart-rest-api-for-woocommerce, woocommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ── Config ────────────────────────────────────────────────────────────────────

define( 'CPC_FILE',          WP_CONTENT_DIR . '/uploads/cocart-products-cache.json' );
define( 'CPC_PENDING',       'cpc_pending_changes' ); // transient key
define( 'CPC_MAX_AGE',       300 );

// ── Intercept /cocart/v2/products ─────────────────────────────────────────────

add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {

	if ( null !== $result )                                return $result;
	if ( 'GET' !== $request->get_method() )                return $result;
	if ( '/cocart/v2/products' !== $request->get_route() ) return $result;

	$live_params = [ 'search', 'sku', 'min_price', 'max_price', 'attribute', 'attribute_term' ];
	foreach ( $live_params as $p ) {
		if ( ! empty( $request->get_query_params()[ $p ] ) ) return $result;
	}

	if ( ! file_exists( CPC_FILE ) ) cpc_full_build();
	if ( ! file_exists( CPC_FILE ) ) return $result;

	$data = json_decode( file_get_contents( CPC_FILE ), true );
	if ( ! is_array( $data ) ) return $result;

	// Category filter in PHP — no DB query needed.
	$category = $request->get_param( 'category' );
	if ( ! empty( $category ) ) {
		$data = array_values( array_filter( $data, function ( $p ) use ( $category ) {
			foreach ( $p['categories'] as $cat ) {
				if ( $cat['slug'] === $category || (string) $cat['id'] === (string) $category ) {
					return true;
				}
			}
			return false;
		} ) );
	}

	$total    = count( $data );
	$response = rest_ensure_response( $data );
	$mtime    = (int) filemtime( CPC_FILE );

	$response->header( 'X-WP-Total',                   $total );
	$response->header( 'X-CoCart-Cache',                'HIT' );
	$response->header( 'X-Cache-Generated',             gmdate( 'Y-m-d H:i:s', $mtime ) . ' UTC' );
	$response->header( 'Last-Modified',                 gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
	$response->header( 'Cache-Control',                 'public, max-age=' . CPC_MAX_AGE );
	$response->header( 'Access-Control-Allow-Origin',   '*' );
	$response->header( 'Access-Control-Allow-Methods',  'GET, OPTIONS' );
	$response->header( 'Access-Control-Expose-Headers', 'X-WP-Total, X-CoCart-Cache, X-Cache-Generated' );

	return $response;

}, 5, 3 );

// ── Intercept /cocart/v2/products/{id} ────────────────────────────────────────

add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {

	if ( null !== $result )               return $result;
	if ( 'GET' !== $request->get_method() ) return $result;

	// Match /cocart/v2/products/{id} — digits only (simple products).
	$route = $request->get_route();
	if ( ! preg_match( '#^/cocart/v2/products/(\d+)$#', $route, $m ) ) return $result;
	$product_id = (int) $m[1];

	if ( ! file_exists( CPC_FILE ) ) cpc_full_build();
	if ( ! file_exists( CPC_FILE ) ) return $result;

	$data = json_decode( file_get_contents( CPC_FILE ), true );
	if ( ! is_array( $data ) ) return $result;

	// Find the product in the cache array.
	$found = null;
	foreach ( $data as $item ) {
		if ( isset( $item['id'] ) && (int) $item['id'] === $product_id ) {
			$found = $item;
			break;
		}
	}

	// Product not in cache yet (e.g. just published) — fall through to live CoCart.
	if ( null === $found ) return $result;

	$mtime    = (int) filemtime( CPC_FILE );
	$response = rest_ensure_response( $found );

	$response->header( 'X-CoCart-Cache',                'HIT' );
	$response->header( 'X-Cache-Generated',             gmdate( 'Y-m-d H:i:s', $mtime ) . ' UTC' );
	$response->header( 'Last-Modified',                 gmdate( 'D, d M Y H:i:s', $mtime ) . ' GMT' );
	$response->header( 'Cache-Control',                 'public, max-age=' . CPC_MAX_AGE );
	$response->header( 'Access-Control-Allow-Origin',   '*' );
	$response->header( 'Access-Control-Allow-Methods',  'GET, OPTIONS' );
	$response->header( 'Access-Control-Expose-Headers', 'X-CoCart-Cache, X-Cache-Generated' );

	return $response;

}, 5, 3 );

// ── Format a single product into the cache shape ──────────────────────────────

function cpc_format_product( int $product_id ): ?array {
	$product = wc_get_product( $product_id );
	if ( ! $product || $product->get_status() !== 'publish' ) return null;

	// Currency — matches what CoCart uses for price formatting.
	$decimals   = wc_get_price_decimals();
	$multiplier = (int) pow( 10, $decimals );

	/**
	 * Convert a WooCommerce price string (e.g. "49.99") to a minor-unit string
	 * (e.g. "4999") — the same format CoCart uses so the SDK's toDecimal() works.
	 */
	$to_minor = static function ( string $price ) use ( $multiplier ): string {
		return $price !== '' ? (string) (int) round( (float) $price * $multiplier ) : '';
	};

	// ── Images ────────────────────────────────────────────────────────────────
	$images   = [];
	$image_id = $product->get_image_id();

	if ( $image_id ) {
		$src = wp_get_attachment_image_url( $image_id, 'full' );
		if ( $src ) {
			$images[] = [
				'id'  => $image_id,
				'src' => $src,
				'alt' => get_post_meta( $image_id, '_wp_attachment_image_alt', true ) ?: $product->get_name(),
			];
		}
	}
	foreach ( $product->get_gallery_image_ids() as $gid ) {
		$src = wp_get_attachment_image_url( $gid, 'full' );
		if ( $src ) {
			$images[] = [
				'id'  => $gid,
				'src' => $src,
				'alt' => get_post_meta( $gid, '_wp_attachment_image_alt', true ) ?: $product->get_name(),
			];
		}
	}

	// ── Categories ────────────────────────────────────────────────────────────
	$raw_terms  = get_the_terms( $product->get_id(), 'product_cat' ) ?: [];
	$categories = array_map( static fn( WP_Term $t ) => [
		'id'   => $t->term_id,
		'name' => $t->name,
		'slug' => $t->slug,
	], $raw_terms );

	// ── Prices ────────────────────────────────────────────────────────────────
	$currency = [
		'currency_code'       => get_woocommerce_currency(),
		'currency_symbol'     => get_woocommerce_currency_symbol(),
		'currency_minor_unit' => $decimals,
	];

	$prices = [
		'price'         => $to_minor( $product->get_price() ),
		'regular_price' => $to_minor( $product->get_regular_price() ),
		'sale_price'    => $to_minor( $product->get_sale_price() ),
		'on_sale'       => $product->is_on_sale(),
		'currency'      => $currency,
	];

	// ── Variations ────────────────────────────────────────────────────────────
	$variations = [];
	if ( $product->is_type( 'variable' ) ) {
		foreach ( $product->get_children() as $vid ) {
			$v = wc_get_product( $vid );
			if ( ! $v ) continue;

			$vi       = $v->get_image_id();
			$v_images = [];
			if ( $vi ) {
				$v_images[] = [
					'id'  => $vi,
					'src' => wp_get_attachment_image_url( $vi, 'full' ),
					'alt' => get_post_meta( $vi, '_wp_attachment_image_alt', true ) ?: $v->get_name(),
				];
			}

			$variations[] = [
				'id'         => $vid,
				'sku'        => $v->get_sku(),
				'prices'     => [
					'price'         => $to_minor( $v->get_price() ),
					'regular_price' => $to_minor( $v->get_regular_price() ),
					'sale_price'    => $to_minor( $v->get_sale_price() ),
					'on_sale'       => $v->is_on_sale(),
					'currency'      => $currency,
				],
				'images'     => $v_images,
				'attributes' => wc_get_product_variation_attributes( $vid ),
				'stock'      => [
					'stock_status'   => $v->get_stock_status(),
					'is_in_stock'    => $v->is_in_stock(),
					'stock_quantity' => $v->get_stock_quantity(),
				],
			];
			$v = null;
		}
	}

	// ── Final shape — identical to CoCart's native response ───────────────────
	return [
		'id'                => $product->get_id(),
		'name'              => $product->get_name(),
		'slug'              => $product->get_slug(),
		'type'              => $product->get_type(),
		'sku'               => $product->get_sku(),
		'description'       => $product->get_description(),
		'short_description' => $product->get_short_description(),
		'prices'            => $prices,
		'images'            => $images,
		'categories'        => $categories,
		'variations'        => $variations,
		'stock'             => [
			'stock_status'   => $product->get_stock_status(),
			'is_in_stock'    => $product->is_in_stock(),
			'stock_quantity' => $product->get_stock_quantity(),
		],
		'weight'            => $product->get_weight(),
		'dimensions'        => [
			'length' => $product->get_length(),
			'width'  => $product->get_width(),
			'height' => $product->get_height(),
		],
		'featured'          => $product->is_featured(),
		'related'           => [],
	];
}

// ── Incremental update (the smart part) ──────────────────────────────────────

/**
 * Apply only the pending changes to the existing cache file.
 * Called asynchronously via WP-Cron so it never blocks wp-admin.
 *
 * Pending changes are stored in a transient:
 *   'full'   → true/false  (do a full rebuild instead)
 *   'update' → [id, id, …] (add or replace these products)
 *   'remove' → [id, id, …] (delete these products)
 */
function cpc_apply_changes(): void {
	$pending = get_transient( CPC_PENDING );
	if ( ! $pending ) return;
	delete_transient( CPC_PENDING );

	// If a full rebuild was requested (e.g. sale price transition), do that.
	if ( ! empty( $pending['full'] ) ) {
		cpc_full_build();
		return;
	}

	// If no cache file exists yet, full build is the only option.
	if ( ! file_exists( CPC_FILE ) ) {
		cpc_full_build();
		return;
	}

	// Load existing cache into an ID-indexed map for O(1) lookup.
	$raw = file_get_contents( CPC_FILE );
	$all = json_decode( $raw, true );
	if ( ! is_array( $all ) ) {
		cpc_full_build();
		return;
	}

	$indexed = [];
	foreach ( $all as $item ) {
		$indexed[ $item['id'] ] = $item;
	}

	// ── Remove deleted products ───────────────────────────────────────────────
	foreach ( $pending['remove'] ?? [] as $id ) {
		unset( $indexed[ (string) $id ] );
	}

	// ── Update / add changed products ─────────────────────────────────────────
	foreach ( $pending['update'] ?? [] as $id ) {
		$formatted = cpc_format_product( (int) $id );

		if ( $formatted === null ) {
			// Product no longer published (trashed/drafted) — remove it.
			unset( $indexed[ (string) $id ] );
		} else {
			// Add new or overwrite existing entry.
			$indexed[ (string) $id ] = $formatted;
		}
	}

	// Write back — preserve original date-DESC order, new products go to front.
	$output = array_values( $indexed );

	$tmp = CPC_FILE . '.tmp';
	if ( file_put_contents( $tmp, wp_json_encode( $output, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ) !== false ) {
		rename( $tmp, CPC_FILE );
	}
}
add_action( 'cpc_async_apply', 'cpc_apply_changes' );

// ── Full build (chunked, memory-safe) ─────────────────────────────────────────

function cpc_full_build(): void {
	if ( ! function_exists( 'wc_get_products' ) ) return;

	$all_ids = wc_get_products( [
		'status'  => 'publish',
		'limit'   => -1,
		'orderby' => 'date',
		'order'   => 'DESC',
		'return'  => 'ids',
	] );

	if ( empty( $all_ids ) ) {
		file_put_contents( CPC_FILE, '[]' );
		return;
	}

	$tmp    = CPC_FILE . '.tmp';
	$handle = fopen( $tmp, 'w' );
	if ( ! $handle ) return;

	fwrite( $handle, '[' );
	$first = true;

	foreach ( array_chunk( $all_ids, 50 ) as $chunk ) {
		foreach ( $chunk as $product_id ) {
			$formatted = cpc_format_product( $product_id );
			if ( ! $formatted ) continue;

			fwrite( $handle, ( $first ? '' : ',' ) . wp_json_encode( $formatted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
			$first = false;
			clean_post_cache( $product_id );
		}
	}

	fwrite( $handle, ']' );
	fclose( $handle );
	rename( $tmp, CPC_FILE );
}
add_action( 'cpc_async_full', 'cpc_full_build' );

// ── Schedule helpers ──────────────────────────────────────────────────────────

function cpc_queue_update( int $product_id ): void {
	// If it's a variation, track the parent product instead.
	$product = wc_get_product( $product_id );
	if ( $product && $product->get_parent_id() ) {
		$product_id = $product->get_parent_id();
	}

	$pending             = get_transient( CPC_PENDING ) ?: [ 'full' => false, 'update' => [], 'remove' => [] ];
	if ( $pending['full'] ) return; // full rebuild already scheduled, no need to track individual IDs
	$pending['update']   = array_unique( array_merge( $pending['update'], [ $product_id ] ) );
	set_transient( CPC_PENDING, $pending, MINUTE_IN_SECONDS );
	cpc_schedule_async();
}

function cpc_queue_remove( int $product_id ): void {
	$pending           = get_transient( CPC_PENDING ) ?: [ 'full' => false, 'update' => [], 'remove' => [] ];
	if ( $pending['full'] ) return;
	$pending['remove'] = array_unique( array_merge( $pending['remove'], [ $product_id ] ) );
	$pending['update'] = array_diff( $pending['update'], [ $product_id ] ); // cancel any pending update for it
	set_transient( CPC_PENDING, $pending, MINUTE_IN_SECONDS );
	cpc_schedule_async();
}

function cpc_queue_full_rebuild(): void {
	// Wipe any incremental tracking — full rebuild covers everything.
	set_transient( CPC_PENDING, [ 'full' => true, 'update' => [], 'remove' => [] ], MINUTE_IN_SECONDS );
	cpc_schedule_async();
}

function cpc_schedule_async(): void {
	if ( ! wp_next_scheduled( 'cpc_async_apply' ) ) {
		wp_schedule_single_event( time() + 5, 'cpc_async_apply' );
	}
}

// ── Triggers ──────────────────────────────────────────────────────────────────

// Product saved or updated → update just that product.
add_action( 'save_post_product', function ( $id ) {
	cpc_queue_update( (int) $id );
} );

// Variation saved → update the parent product.
add_action( 'save_post_product_variation', function ( $id ) {
	cpc_queue_update( (int) $id ); // cpc_queue_update resolves to parent automatically
} );

// Stock changes → update just that product.
add_action( 'woocommerce_product_set_stock', function ( $product ) {
	cpc_queue_update( (int) $product->get_id() );
} );
add_action( 'woocommerce_variation_set_stock', function ( $variation ) {
	cpc_queue_update( (int) $variation->get_id() ); // resolves to parent
} );
add_action( 'woocommerce_product_set_stock_status', function ( $product_id ) {
	cpc_queue_update( (int) $product_id );
} );

// Sale price transitions — WooCommerce doesn't tell us which products changed,
// so a full rebuild is the only safe option here.
add_action( 'wc_after_products_starting_sales', 'cpc_queue_full_rebuild' );
add_action( 'wc_after_products_ending_sales',   'cpc_queue_full_rebuild' );

// Product deleted → remove from cache.
add_action( 'before_delete_post', function ( $id ) {
	if ( get_post_type( $id ) === 'product' ) cpc_queue_remove( (int) $id );
} );

// Product trashed or unpublished → remove from cache.
add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( $post->post_type !== 'product' || $new === $old ) return;
	if ( $new === 'publish' ) {
		cpc_queue_update( (int) $post->ID );   // became visible → add/update
	} elseif ( $old === 'publish' ) {
		cpc_queue_remove( (int) $post->ID );   // was visible, now isn't → remove
	}
}, 10, 3 );

// ── Admin: Flush & Rebuild ─────────────────────────────────────────────────────

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	$url     = wp_nonce_url( add_query_arg( 'cpc_flush', '1', admin_url( 'plugins.php' ) ), 'cpc_flush' );
	$links[] = '<a href="' . esc_url( $url ) . '">Flush Cache</a>';
	return $links;
} );

add_action( 'admin_init', function () {
	if ( empty( $_GET['cpc_flush'] ) ) return;
	check_admin_referer( 'cpc_flush' );
	if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'No permission.' );
	delete_transient( CPC_PENDING );
	if ( file_exists( CPC_FILE ) ) unlink( CPC_FILE );
	cpc_full_build();
	wp_safe_redirect( add_query_arg( 'cpc_flushed', '1', admin_url( 'plugins.php' ) ) );
	exit;
} );

add_action( 'admin_notices', function () {
	if ( empty( $_GET['cpc_flushed'] ) ) return;
	echo '<div class="notice notice-success is-dismissible"><p>Products cache rebuilt.</p></div>';
} );

register_activation_hook( __FILE__, function () {
	if ( ! file_exists( CPC_FILE ) ) cpc_full_build();
} );

if ( is_admin() ) {
	require_once __DIR__ . '/benchmark.php';
}
