<?php
/**
 * Local AI-shopping readiness scanner. Runs entirely on the site; free.
 *
 * Rules follow what AI shopping channels (OpenAI product feeds, Google
 * Merchant Center / Gemini, Perplexity) need to show and recommend a product.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scores products and the store.
 */
class CitedShelf_Scanner {

	const META_SCORE  = '_citedshelf_score';
	const META_ISSUES = '_citedshelf_issues';
	const SUMMARY     = 'citedshelf_scan_summary';
	const BATCH       = 40;

	/**
	 * Meta keys commonly used by GTIN plugins.
	 *
	 * @var string[]
	 */
	private static $gtin_meta_keys = array( '_global_unique_id', '_gtin', '_ean', '_upc', '_isbn', 'hwp_product_gtin', '_wpm_gtin_code', '_alg_ean', '_ts_gtin', '_wc_gtin' );

	/**
	 * Score one product.
	 *
	 * @param WC_Product $product Product.
	 * @return array { score:int, issues:array }
	 */
	public static function score_product( $product ) {
		$issues = array();
		$score  = 0;

		// Title: 10 points.
		$title = trim( wp_strip_all_tags( $product->get_name() ) );
		$len   = function_exists( 'mb_strlen' ) ? mb_strlen( $title ) : strlen( $title );
		if ( $len >= 20 && $len <= 150 ) {
			$score += 10;
		} elseif ( $len >= 8 ) {
			$score   += 5;
			$issues[] = self::issue( 'title_length', 'medium', __( 'Title is too short or too long to describe the product well.', 'citedshelf' ), __( 'Use 20–150 characters: brand + product type + key detail (size, material, colour).', 'citedshelf' ) );
		} else {
			$issues[] = self::issue( 'title_missing', 'high', __( 'Title is missing or very short.', 'citedshelf' ), __( 'Write a descriptive title of 20–150 characters.', 'citedshelf' ) );
		}

		// Description: 15 points.
		$desc     = $product->get_description() ? $product->get_description() : $product->get_short_description();
		$plain    = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( strip_shortcodes( (string) $desc ) ) ) );
		$desc_len = function_exists( 'mb_strlen' ) ? mb_strlen( $plain ) : strlen( $plain );
		if ( $desc_len >= 300 ) {
			$score += 15;
		} elseif ( $desc_len >= 100 ) {
			$score   += 8;
			$issues[] = self::issue( 'description_short', 'medium', __( 'Description is short. AI assistants need details to match shopper questions.', 'citedshelf' ), __( 'Aim for 300+ characters covering use, material, size and who it is for.', 'citedshelf' ) );
		} else {
			$issues[] = self::issue( 'description_missing', 'high', __( 'Description is missing or under 100 characters.', 'citedshelf' ), __( 'Add a plain-language description of at least 300 characters.', 'citedshelf' ) );
		}

		// Main image: 15 points.
		if ( $product->get_image_id() ) {
			$score += 15;
		} else {
			$issues[] = self::issue( 'image_missing', 'high', __( 'No main product image.', 'citedshelf' ), __( 'Add a clear JPEG or PNG product photo.', 'citedshelf' ) );
		}

		// Extra images: 5 points.
		if ( count( $product->get_gallery_image_ids() ) >= 1 ) {
			$score += 5;
		} else {
			$issues[] = self::issue( 'gallery_missing', 'low', __( 'Only one image.', 'citedshelf' ), __( 'Add 2–4 extra images (angles, in use, close-up).', 'citedshelf' ) );
		}

		// Price: 10 points.
		$price = $product->is_type( 'variable' ) ? $product->get_variation_price( 'min' ) : $product->get_price();
		if ( '' !== (string) $price && (float) $price > 0 ) {
			$score += 10;
		} else {
			$issues[] = self::issue( 'price_missing', 'high', __( 'No price set.', 'citedshelf' ), __( 'Products without a price cannot appear in AI shopping results.', 'citedshelf' ) );
		}

		// Availability: 5 points.
		if ( 'outofstock' !== $product->get_stock_status() ) {
			$score += 5;
		} else {
			$issues[] = self::issue( 'out_of_stock', 'low', __( 'Out of stock.', 'citedshelf' ), __( 'Out-of-stock products are rarely recommended. Restock or add a backorder date.', 'citedshelf' ) );
		}

		// Brand: 15 points.
		if ( '' !== self::get_brand( $product ) ) {
			$score += 15;
		} else {
			$issues[] = self::issue( 'brand_missing', 'high', __( 'No brand found.', 'citedshelf' ), __( 'Brand is a required field for ChatGPT shopping. Set it per product or a store-wide default in Settings.', 'citedshelf' ) );
		}

		// Identifier: 15 points (GTIN full, SKU/MPN half).
		if ( '' !== self::get_gtin( $product ) ) {
			$score += 15;
		} elseif ( '' !== (string) $product->get_sku() ) {
			$score   += 7;
			$issues[] = self::issue( 'gtin_missing', 'medium', __( 'No GTIN (barcode). SKU found.', 'citedshelf' ), __( 'Add the GTIN/EAN/UPC from the packaging if the product has one. Handmade or own-brand items without a barcode can rely on brand + SKU.', 'citedshelf' ) );
		} else {
			$issues[] = self::issue( 'identifier_missing', 'medium', __( 'No GTIN and no SKU.', 'citedshelf' ), __( 'Add a SKU at minimum, and the GTIN if the product has a barcode.', 'citedshelf' ) );
		}

		// Category: 5 points.
		$cats = $product->get_category_ids();
		$unc  = (int) get_option( 'default_product_cat' );
		if ( ! empty( $cats ) && ! ( 1 === count( $cats ) && (int) $cats[0] === $unc ) ) {
			$score += 5;
		} else {
			$issues[] = self::issue( 'category_missing', 'low', __( 'Product is uncategorised.', 'citedshelf' ), __( 'Put it in a specific category so assistants understand what it is.', 'citedshelf' ) );
		}

		// Variants: 5 points.
		if ( $product->is_type( 'variable' ) ) {
			$attrs = array_filter(
				$product->get_attributes(),
				function ( $a ) {
					return is_object( $a ) && $a->get_variation();
				}
			);
			if ( ! empty( $attrs ) && count( $product->get_children() ) > 0 ) {
				$score += 5;
			} else {
				$issues[] = self::issue( 'variants_broken', 'medium', __( 'Variable product without usable variations.', 'citedshelf' ), __( 'Create real variations (size, colour) so each option has its own price and stock.', 'citedshelf' ) );
			}
		} else {
			$score += 5;
			if ( preg_match( '/\b(sizes?|tamanhos?|tallas?)\s*[:\-]\s*\w+\s*[,\/|]/iu', $plain ) ) {
				$score   -= 3;
				$issues[] = self::issue( 'options_in_text', 'medium', __( 'Sizes or options appear to be listed in the description text.', 'citedshelf' ), __( 'Turn options into real variations so assistants can tell which option is in stock.', 'citedshelf' ) );
			}
		}

		return array(
			'score'  => max( 0, min( 100, (int) $score ) ),
			'issues' => $issues,
		);
	}

	/**
	 * Store-level checks.
	 *
	 * @return array
	 */
	public static function store_checks() {
		$checks = array();

		$checks[] = array(
			'label' => __( 'Site uses HTTPS', 'citedshelf' ),
			'ok'    => 0 === strpos( home_url(), 'https://' ),
			'fix'   => __( 'Product links must load over HTTPS. Ask your host to enable SSL.', 'citedshelf' ),
		);
		$refund   = (int) get_option( 'woocommerce_refund_returns_page_id' );
		$checks[] = array(
			'label' => __( 'Returns policy page is published', 'citedshelf' ),
			'ok'    => $refund && 'publish' === get_post_status( $refund ),
			'fix'   => __( 'Publish a returns policy page and set it in WooCommerce. AI channels show sellers\' policies.', 'citedshelf' ),
		);
		$privacy  = (int) get_option( 'wp_page_for_privacy_policy' );
		$checks[] = array(
			'label' => __( 'Privacy policy page is published', 'citedshelf' ),
			'ok'    => $privacy && 'publish' === get_post_status( $privacy ),
			'fix'   => __( 'Publish a privacy policy under Settings → Privacy.', 'citedshelf' ),
		);
		$terms    = (int) get_option( 'woocommerce_terms_page_id' );
		$checks[] = array(
			'label' => __( 'Terms and conditions page is set', 'citedshelf' ),
			'ok'    => $terms && 'publish' === get_post_status( $terms ),
			'fix'   => __( 'Set a terms page under WooCommerce → Settings → Advanced.', 'citedshelf' ),
		);
		$checks[] = array(
			'label' => __( 'Store address is filled in', 'citedshelf' ),
			'ok'    => '' !== (string) get_option( 'woocommerce_store_address' ) && '' !== (string) get_option( 'woocommerce_default_country' ),
			'fix'   => __( 'Fill in your store address under WooCommerce → Settings → General.', 'citedshelf' ),
		);
		$zones    = class_exists( 'WC_Shipping_Zones' ) ? WC_Shipping_Zones::get_zones() : array();
		$checks[] = array(
			'label' => __( 'Shipping zones are set up', 'citedshelf' ),
			'ok'    => ! empty( $zones ),
			'fix'   => __( 'Add shipping zones and rates so assistants can show delivery options.', 'citedshelf' ),
		);
		$checks[] = array(
			'label' => __( 'Search engines can index the site', 'citedshelf' ),
			'ok'    => (bool) get_option( 'blog_public' ),
			'fix'   => __( 'Untick "Discourage search engines" under Settings → Reading.', 'citedshelf' ),
		);

		return $checks;
	}

	/**
	 * Scan one batch of published products.
	 *
	 * @param int $page 1-based page.
	 * @return array { done:bool, scanned:int, total:int }
	 */
	public static function scan_batch( $page ) {
		$page  = max( 1, (int) $page );
		$query = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => self::BATCH,
				'paged'          => $page,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		foreach ( $query->posts as $id ) {
			$product = wc_get_product( $id );
			if ( ! $product ) {
				continue;
			}
			$result = self::score_product( $product );
			update_post_meta( $id, self::META_SCORE, $result['score'] );
			update_post_meta( $id, self::META_ISSUES, $result['issues'] );
		}
		$total = (int) $query->found_posts;
		$done  = $page >= (int) $query->max_num_pages;
		if ( $done ) {
			self::build_summary();
		}
		return array(
			'done'    => $done,
			'scanned' => min( $total, $page * self::BATCH ),
			'total'   => $total,
		);
	}

	/**
	 * Scan everything in one go (used by cron).
	 */
	public static function scan_all() {
		$page = 1;
		do {
			$r = self::scan_batch( $page );
			++$page;
		} while ( ! $r['done'] && $page < 500 );
	}

	/**
	 * Aggregate stored per-product results into a summary.
	 *
	 * @return array
	 */
	public static function build_summary() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = %s AND p.post_status = 'publish' AND p.post_type = 'product'",
				self::META_SCORE
			)
		);
		$count  = count( $rows );
		$sum    = 0;
		$bands  = array(
			'good' => 0,
			'fair' => 0,
			'poor' => 0,
		);
		$counts = array();
		foreach ( $rows as $row ) {
			$s    = (int) $row->meta_value;
			$sum += $s;
			if ( $s >= 80 ) {
				++$bands['good'];
			} elseif ( $s >= 50 ) {
				++$bands['fair'];
			} else {
				++$bands['poor'];
			}
			$issues = get_post_meta( $row->post_id, self::META_ISSUES, true );
			if ( is_array( $issues ) ) {
				foreach ( $issues as $i ) {
					$code = $i['code'];
					if ( ! isset( $counts[ $code ] ) ) {
						$counts[ $code ] = array(
							'count'    => 0,
							'severity' => $i['severity'],
							'message'  => $i['message'],
							'fix'      => $i['fix'],
						);
					}
					++$counts[ $code ]['count'];
				}
			}
		}
		$weight = array(
			'high'   => 3,
			'medium' => 2,
			'low'    => 1,
		);
		uasort(
			$counts,
			function ( $a, $b ) use ( $weight ) {
				return ( $weight[ $b['severity'] ] * $b['count'] ) <=> ( $weight[ $a['severity'] ] * $a['count'] );
			}
		);
		$store      = self::store_checks();
		$store_ok   = count( array_filter( wp_list_pluck( $store, 'ok' ) ) );
		$prod_score = $count ? round( $sum / $count ) : 0;
		// Store checks weigh 15% of the overall score.
		$overall = $count ? (int) round( $prod_score * 0.85 + ( $store_ok / max( 1, count( $store ) ) ) * 15 ) : 0;

		$summary = array(
			'time'          => time(),
			'products'      => $count,
			'product_score' => (int) $prod_score,
			'overall'       => $overall,
			'bands'         => $bands,
			'top_issues'    => array_slice( $counts, 0, 8, true ),
			'store'         => $store,
		);
		update_option( self::SUMMARY, $summary, false );
		return $summary;
	}

	/**
	 * Find the brand of a product.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function get_brand( $product ) {
		$id = $product->get_parent_id() ? $product->get_parent_id() : $product->get_id();
		// WooCommerce core brands (9.6+) and common brand plugins.
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$terms = get_the_terms( $id, $tax );
				if ( ! empty( $terms ) && ! is_wp_error( $terms ) ) {
					return $terms[0]->name;
				}
			}
		}
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( $parent ) {
			foreach ( $parent->get_attributes() as $key => $attr ) {
				$name = is_object( $attr ) ? $attr->get_name() : $key;
				if ( preg_match( '/(^|_)(brand|marca|marque|marke)$/i', $name ) ) {
					$value = $parent->get_attribute( $name );
					if ( '' !== trim( (string) $value ) ) {
						return trim( explode( ',', $value )[0] );
					}
				}
			}
		}
		foreach ( array( '_brand', 'brand', '_citedshelf_brand' ) as $key ) {
			$v = get_post_meta( $id, $key, true );
			if ( is_string( $v ) && '' !== trim( $v ) ) {
				return trim( $v );
			}
		}
		$fallback = (string) CitedShelf_Settings::get( 'brand_fallback' );
		return trim( $fallback );
	}

	/**
	 * Find a GTIN/EAN/UPC.
	 *
	 * @param WC_Product $product Product.
	 * @return string
	 */
	public static function get_gtin( $product ) {
		if ( method_exists( $product, 'get_global_unique_id' ) ) {
			$g = (string) $product->get_global_unique_id();
			if ( '' !== $g ) {
				return $g;
			}
		}
		foreach ( self::$gtin_meta_keys as $key ) {
			$v = get_post_meta( $product->get_id(), $key, true );
			if ( is_scalar( $v ) && preg_match( '/^\d{8,14}$/', trim( (string) $v ) ) ) {
				return trim( (string) $v );
			}
		}
		return '';
	}

	/**
	 * Build an issue record.
	 *
	 * @param string $code     Code.
	 * @param string $severity high|medium|low.
	 * @param string $message  What is wrong.
	 * @param string $fix      How to fix.
	 * @return array
	 */
	private static function issue( $code, $severity, $message, $fix ) {
		return compact( 'code', 'severity', 'message', 'fix' );
	}
}
