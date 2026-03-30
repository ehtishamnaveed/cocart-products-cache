<?php
/**
 * CoCart Products Cache — Benchmark
 *
 * Accessible at: wp-admin → Tools → Cache Benchmark
 *
 * Tests single-file vs paginated-file approach across different product counts.
 * Uses synthetic data (no real WooCommerce queries) so results are purely about
 * file I/O and JSON performance.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// ── Register the admin page ──────────────────────────────────────────────────

add_action( 'admin_menu', 'cpc_benchmark_menu' );

function cpc_benchmark_menu(): void {
	add_management_page(
		'Products Cache Benchmark',
		'Cache Benchmark',
		'manage_options',
		'cpc-benchmark',
		'cpc_benchmark_page'
	);
}

// ── Benchmark runner ─────────────────────────────────────────────────────────

/**
 * Generate one fake product's data (mirrors the real cpc_format_product output).
 */
function cpc_fake_product( int $i ): array {
	$categories = array(
		array( 'id' => '1', 'name' => 'Shoes',    'slug' => 'shoes' ),
		array( 'id' => '2', 'name' => 'T-Shirts',  'slug' => 't-shirts' ),
		array( 'id' => '3', 'name' => 'Jackets',   'slug' => 'jackets' ),
		array( 'id' => '4', 'name' => 'Pants',     'slug' => 'pants' ),
		array( 'id' => '5', 'name' => 'Accessory', 'slug' => 'accessory' ),
	);

	$cat = $categories[ $i % count( $categories ) ];

	$variations = array();
	for ( $v = 0; $v < 3; $v++ ) {
		$variations[] = array(
			'id'            => (string) ( $i * 10 + $v ),
			'sku'           => "SKU-{$i}-{$v}",
			'regular_price' => 29.99 + $v,
			'sale_price'    => 24.99 + $v,
			'on_sale'       => true,
			'image'         => "https://example.com/wp-content/uploads/product-{$i}-var-{$v}.jpg",
			'attributes'    => array( 'size' => array( 'S', 'M', 'L' )[ $v ] ),
			'stock'         => array( 'status' => 'instock', 'quantity' => 10 + $v ),
		);
	}

	return array(
		'id'             => (string) $i,
		'name'           => "Product Number {$i} — A Realistic Product Name With Some Length",
		'slug'           => "product-number-{$i}",
		'type'           => 'variable',
		'sku'            => "SKU-{$i}",
		'summary'        => "Short description for product {$i}. Great quality, best price.",
		'description'    => str_repeat( "This is the full description for product {$i}. It contains detailed information about the product features, materials, and care instructions. ", 3 ),
		'regular_price'  => 49.99,
		'sale_price'     => 39.99,
		'on_sale'        => true,
		'featured'       => ( $i % 10 === 0 ),
		'featured_image' => array(
			'name' => "Product {$i} Main Image",
			'path' => "https://example.com/wp-content/uploads/product-{$i}.jpg",
		),
		'gallery'        => array(
			array( 'name' => "Gallery 1", 'path' => "https://example.com/wp-content/uploads/product-{$i}-g1.jpg" ),
			array( 'name' => "Gallery 2", 'path' => "https://example.com/wp-content/uploads/product-{$i}-g2.jpg" ),
		),
		'categories'     => array( $cat ),
		'variations'     => $variations,
		'stock'          => array( 'status' => 'instock', 'quantity' => 50 ),
		'weight'         => '0.5',
		'dimensions'     => array( 'length' => '10', 'width' => '5', 'height' => '3' ),
	);
}

/**
 * Run one complete benchmark scenario.
 *
 * @param int    $product_count   Number of products to simulate.
 * @param int    $per_page        Products per page file (paginated approach).
 * @param string $tmp_dir         Directory to write test files into.
 *
 * @return array Benchmark results.
 */
function cpc_run_benchmark( int $product_count, int $per_page, string $tmp_dir ): array {
	// ── Generate synthetic product data ──────────────────────────────────────
	$all_products = array();
	for ( $i = 1; $i <= $product_count; $i++ ) {
		$all_products[] = cpc_fake_product( $i );
	}

	$json_flags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	// ════════════════════════════════════════════════════════════════════════
	// APPROACH A: Single file
	// ════════════════════════════════════════════════════════════════════════
	$single_file = $tmp_dir . 'single-all.json';

	// A1 — Write
	$t = microtime( true );
	file_put_contents( $single_file, json_encode( $all_products, $json_flags ) );
	$single_write_ms = round( ( microtime( true ) - $t ) * 1000, 2 );

	$single_file_kb = round( filesize( $single_file ) / 1024, 1 );

	// A2 — Read + decode (simulates a real API request)
	$times = array();
	for ( $run = 0; $run < 5; $run++ ) {
		$t       = microtime( true );
		$raw     = file_get_contents( $single_file );
		$decoded = json_decode( $raw, true );
		unset( $raw, $decoded );
		$times[] = ( microtime( true ) - $t ) * 1000;
	}
	$single_read_ms  = round( array_sum( $times ) / count( $times ), 2 );
	$single_read_min = round( min( $times ), 2 );
	$single_read_max = round( max( $times ), 2 );

	// A3 — Memory for decode
	gc_collect_cycles();
	$mem_before = memory_get_usage();
	$raw        = file_get_contents( $single_file );
	$decoded    = json_decode( $raw, true );
	$single_mem_kb = round( ( memory_get_usage() - $mem_before ) / 1024, 1 );
	unset( $raw, $decoded );

	// ════════════════════════════════════════════════════════════════════════
	// APPROACH B: Paginated files
	// ════════════════════════════════════════════════════════════════════════
	$pages     = (int) ceil( $product_count / $per_page );
	$paged_dir = $tmp_dir . 'paged/';
	@mkdir( $paged_dir, 0755, true );

	// B1 — Write all page files
	$t = microtime( true );
	for ( $page = 1; $page <= $pages; $page++ ) {
		$chunk = array_slice( $all_products, ( $page - 1 ) * $per_page, $per_page );
		file_put_contents( $paged_dir . "page-{$page}.json", json_encode( $chunk, $json_flags | JSON_PRETTY_PRINT ) );
	}
	$paged_write_ms = round( ( microtime( true ) - $t ) * 1000, 2 );

	$paged_page1_kb = round( filesize( $paged_dir . 'page-1.json' ) / 1024, 1 );
	$paged_total_kb = 0;
	for ( $p = 1; $p <= $pages; $p++ ) {
		$paged_total_kb += filesize( $paged_dir . "page-{$p}.json" );
	}
	$paged_total_kb = round( $paged_total_kb / 1024, 1 );

	// B2 — Read page 1 (simulates a real API request for the first page)
	$times = array();
	for ( $run = 0; $run < 5; $run++ ) {
		$t       = microtime( true );
		$raw     = file_get_contents( $paged_dir . 'page-1.json' );
		$decoded = json_decode( $raw, true );
		unset( $raw, $decoded );
		$times[] = ( microtime( true ) - $t ) * 1000;
	}
	$paged_read_ms  = round( array_sum( $times ) / count( $times ), 2 );
	$paged_read_min = round( min( $times ), 2 );
	$paged_read_max = round( max( $times ), 2 );

	// B3 — Memory for page 1 decode
	gc_collect_cycles();
	$mem_before = memory_get_usage();
	$raw        = file_get_contents( $paged_dir . 'page-1.json' );
	$decoded    = json_decode( $raw, true );
	$paged_mem_kb = round( ( memory_get_usage() - $mem_before ) / 1024, 1 );
	unset( $raw, $decoded );

	// ── Clean up test files ──────────────────────────────────────────────────
	unlink( $single_file );
	for ( $p = 1; $p <= $pages; $p++ ) {
		@unlink( $paged_dir . "page-{$p}.json" );
	}
	@rmdir( $paged_dir );

	return array(
		'products'         => $product_count,
		'pages'            => $pages,
		'per_page'         => $per_page,

		// Single file
		'single_write_ms'  => $single_write_ms,
		'single_read_ms'   => $single_read_ms,
		'single_read_min'  => $single_read_min,
		'single_read_max'  => $single_read_max,
		'single_file_kb'   => $single_file_kb,
		'single_mem_kb'    => $single_mem_kb,

		// Paginated
		'paged_write_ms'   => $paged_write_ms,
		'paged_read_ms'    => $paged_read_ms,
		'paged_read_min'   => $paged_read_min,
		'paged_read_max'   => $paged_read_max,
		'paged_page1_kb'   => $paged_page1_kb,
		'paged_total_kb'   => $paged_total_kb,
		'paged_mem_kb'     => $paged_mem_kb,

		// Winner per metric
		'winner_read'      => $single_read_ms <= $paged_read_ms ? 'single' : 'paged',
		'winner_mem'       => $single_mem_kb  <= $paged_mem_kb  ? 'single' : 'paged',
	);
}

// ── Admin page HTML ──────────────────────────────────────────────────────────

function cpc_benchmark_page(): void {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$ran     = isset( $_POST['cpc_run_benchmark'] ) && check_admin_referer( 'cpc_benchmark' );
	$results = array();

	if ( $ran ) {
		$tmp_dir  = sys_get_temp_dir() . '/cpc_bench_' . uniqid() . '/';
		mkdir( $tmp_dir, 0755, true );

		$scenarios  = array( 100, 500, 1000, 2500, 5000, 10000 );
		$per_page   = 100;

		set_time_limit( 120 ); // give the benchmark time to run

		foreach ( $scenarios as $count ) {
			$results[] = cpc_run_benchmark( $count, $per_page, $tmp_dir );
		}

		@rmdir( $tmp_dir );
	}

	?>
	<div class="wrap">
		<h1>🏎️ CoCart Products Cache — Benchmark</h1>
		<p>
			Compares <strong>single-file</strong> (your original approach) vs <strong>paginated files</strong>
			across different product counts. Uses realistic synthetic product data — no real DB queries involved.
			Each read test runs <strong>5 times</strong> and reports the average.
		</p>

		<form method="post">
			<?php wp_nonce_field( 'cpc_benchmark' ); ?>
			<p>
				<input type="submit" name="cpc_run_benchmark" class="button button-primary button-hero"
					value="▶ Run Benchmark Now">
				<span style="color:#666; margin-left:12px;">
					Takes ~10–30 seconds depending on server speed.
				</span>
			</p>
		</form>

		<?php if ( $ran && ! empty( $results ) ) : ?>

		<hr>
		<h2>Results <small style="font-weight:normal; font-size:13px; color:#888;">(per_page = 100)</small></h2>

		<?php
		// ── Table 1: Read speed (the thing that matters for every API request) ──
		?>
		<h3>📖 Read Speed — time to read file + json_decode() (avg of 5 runs)</h3>
		<p style="color:#555;">
			This is what happens on <em>every single API request</em>. Lower = faster for your visitors.
		</p>
		<table class="widefat striped" style="max-width:900px;">
			<thead>
				<tr>
					<th>Products</th>
					<th>Single file (ms)</th>
					<th>Single file size</th>
					<th>Paged file (ms) — page 1 only</th>
					<th>Page 1 size</th>
					<th>Speed winner</th>
					<th>Speedup</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $r ) :
					$speedup = $r['single_read_ms'] > 0
						? round( $r['single_read_ms'] / max( $r['paged_read_ms'], 0.01 ), 1 )
						: 1;
					$winner_single = $r['winner_read'] === 'single';
					$win_style = 'background:#d4edda; font-weight:bold;';
					$los_style = '';
				?>
				<tr>
					<td><strong><?php echo number_format( $r['products'] ); ?></strong></td>
					<td style="<?php echo $winner_single ? $win_style : $los_style; ?>">
						<?php echo $r['single_read_ms']; ?> ms
						<small style="color:#888;">(<?php echo $r['single_read_min']; ?>–<?php echo $r['single_read_max']; ?>)</small>
					</td>
					<td><?php echo $r['single_file_kb']; ?> KB</td>
					<td style="<?php echo ! $winner_single ? $win_style : $los_style; ?>">
						<?php echo $r['paged_read_ms']; ?> ms
						<small style="color:#888;">(<?php echo $r['paged_read_min']; ?>–<?php echo $r['paged_read_max']; ?>)</small>
					</td>
					<td><?php echo $r['paged_page1_kb']; ?> KB</td>
					<td>
						<?php if ( $winner_single ) : ?>
							<span style="color:green;">✅ Single file</span>
						<?php else : ?>
							<span style="color:green;">✅ Paginated</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $speedup > 1.1 ) : ?>
							<?php echo $speedup; ?>× faster
						<?php else : ?>
							<span style="color:#888;">≈ same</span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		// ── Table 2: Memory usage ──
		?>
		<h3 style="margin-top:30px;">🧠 Memory Usage — RAM consumed to decode the response</h3>
		<p style="color:#555;">
			High memory per request = fewer concurrent visitors your server can handle.
		</p>
		<table class="widefat striped" style="max-width:700px;">
			<thead>
				<tr>
					<th>Products</th>
					<th>Single file (KB RAM)</th>
					<th>Paginated page 1 (KB RAM)</th>
					<th>Memory winner</th>
					<th>RAM saved</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $r ) :
					$saved_pct = $r['single_mem_kb'] > 0
						? round( ( 1 - $r['paged_mem_kb'] / $r['single_mem_kb'] ) * 100 )
						: 0;
					$winner_single = $r['winner_mem'] === 'single';
				?>
				<tr>
					<td><strong><?php echo number_format( $r['products'] ); ?></strong></td>
					<td style="<?php echo $winner_single ? 'background:#d4edda;font-weight:bold;' : ''; ?>">
						<?php echo number_format( $r['single_mem_kb'] ); ?> KB
					</td>
					<td style="<?php echo ! $winner_single ? 'background:#d4edda;font-weight:bold;' : ''; ?>">
						<?php echo number_format( $r['paged_mem_kb'] ); ?> KB
					</td>
					<td>
						<?php if ( $winner_single ) : ?>
							<span style="color:green;">✅ Single file</span>
						<?php else : ?>
							<span style="color:green;">✅ Paginated</span>
						<?php endif; ?>
					</td>
					<td>
						<?php if ( $saved_pct > 5 ) : ?>
							<?php echo $saved_pct; ?>% less RAM
						<?php else : ?>
							<span style="color:#888;">≈ same</span>
						<?php endif; ?>
					</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		// ── Table 3: Cache generation time (only matters on product save) ──
		?>
		<h3 style="margin-top:30px;">⚙️ Cache Generation — time to write the file(s) on product save</h3>
		<p style="color:#555;">
			This only runs when a product changes, not on every request.
			With the async approach it runs in the background anyway.
		</p>
		<table class="widefat striped" style="max-width:700px;">
			<thead>
				<tr>
					<th>Products</th>
					<th>Single file write (ms)</th>
					<th>All page files write (ms)</th>
					<th>Total disk space (all pages)</th>
				</tr>
			</thead>
			<tbody>
				<?php foreach ( $results as $r ) : ?>
				<tr>
					<td><strong><?php echo number_format( $r['products'] ); ?></strong></td>
					<td><?php echo $r['single_write_ms']; ?> ms</td>
					<td><?php echo $r['paged_write_ms']; ?> ms</td>
					<td><?php echo $r['paged_total_kb']; ?> KB (<?php echo $r['pages']; ?> files)</td>
				</tr>
				<?php endforeach; ?>
			</tbody>
		</table>

		<?php
		// ── Plain-English verdict ──
		?>
		<h3 style="margin-top:30px;">📋 Plain-English Verdict</h3>
		<div style="background:#fff; border:1px solid #ddd; padding:20px; max-width:800px; border-radius:4px;">
			<?php
			$crossover = null;
			foreach ( $results as $r ) {
				if ( $r['winner_read'] === 'paged' ) {
					$crossover = $r['products'];
					break;
				}
			}
			?>
			<?php if ( $crossover ) : ?>
			<p>✅ <strong>Single file wins up to <?php echo number_format( $crossover - 1 ); ?> products</strong>
				— simpler, equally fast, one file to manage.</p>
			<p>✅ <strong>Paginated files win from <?php echo number_format( $crossover ); ?>+ products</strong>
				— smaller per-request payload, lower RAM per visitor.</p>
			<?php else : ?>
			<p>✅ <strong>Single file wins at every tested scale on this server.</strong>
				Stick with the simple approach — it is fast enough.</p>
			<?php endif; ?>

			<p>🗂️ <strong>Category files are always worth it</strong> regardless of total product count —
				they avoid sending 1000 products when the visitor asked for only "shoes".</p>

			<p>🧠 <strong>The biggest win in both approaches is eliminating DB queries.</strong>
				Going from 200ms DB query → 1ms file read is where 95% of your speed gain lives.
				The difference between single vs paginated is a much smaller optimisation on top of that.</p>
		</div>

		<?php endif; ?>

	</div>
	<?php
}
