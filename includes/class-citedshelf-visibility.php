<?php
/**
 * AI shopping visibility: asks assistants shopper questions and checks
 * whether the store, its brands or its products are recommended.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * Visibility tracker.
 */
class CitedShelf_Visibility {

	const RUNS          = 'citedshelf_runs';
	const MAX_RUNS      = 26;
	const MAX_QUESTIONS = 25;
	const PENDING       = 'citedshelf_pending_run';
	const BATCH_HOOK    = 'citedshelf_visibility_batch';

	/**
	 * Saved questions.
	 *
	 * @return string[]
	 */
	public static function questions() {
		$q = CitedShelf_Settings::get( 'questions' );
		return array_slice( array_values( array_filter( array_map( 'trim', (array) $q ) ) ), 0, self::MAX_QUESTIONS );
	}

	/**
	 * Save questions from a textarea (one per line).
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	public static function save_questions( $text ) {
		$lines = preg_split( '/\r\n|\r|\n/', (string) $text );
		$lines = array_map(
			function ( $l ) {
				return mb_substr( sanitize_text_field( $l ), 0, 200 );
			},
			$lines
		);
		$lines = array_slice( array_values( array_unique( array_filter( $lines ) ) ), 0, self::MAX_QUESTIONS );
		CitedShelf_Settings::update( array( 'questions' => $lines ) );
		return $lines;
	}

	/**
	 * Suggest shopper questions from the store's top categories. Local only.
	 *
	 * @return string[]
	 */
	public static function suggest_questions() {
		$terms = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => true,
				'orderby'    => 'count',
				'order'      => 'DESC',
				'number'     => 8,
				'exclude'    => array( (int) get_option( 'default_product_cat' ) ),
			)
		);
		$out = array();
		if ( ! is_wp_error( $terms ) ) {
			foreach ( $terms as $t ) {
				$name  = strtolower( html_entity_decode( $t->name ) );
				$out[] = sprintf( 'What are the best %s to buy online right now?', $name );
				$out[] = sprintf( 'Where can I buy good quality %s online?', $name );
			}
		}
		// Brand-level questions for each top brand found.
		foreach ( array_slice( self::store_brands(), 0, 3 ) as $brand ) {
			$out[] = sprintf( 'Is %s a good brand? Where can I buy it?', $brand );
		}
		return array_slice( array_values( array_unique( $out ) ), 0, 12 );
	}

	/**
	 * Build the list of jobs (question × assistant) for a run.
	 *
	 * @return array[]
	 */
	public static function plan() {
		$jobs = array();
		foreach ( self::questions() as $qi => $q ) {
			foreach ( CitedShelf_Settings::active_providers() as $p ) {
				$jobs[] = array(
					'q'        => $q,
					'qi'       => $qi,
					'provider' => $p,
				);
			}
		}
		return $jobs;
	}

	/**
	 * Run one job and analyse it.
	 *
	 * @param array $job Job.
	 * @return array Result row.
	 */
	public static function run_job( array $job ) {
		$row = array(
			'q'           => $job['q'],
			'provider'    => $job['provider'],
			'mentioned'   => false,
			'rank'        => null,
			'products'    => array(),
			'cited_us'    => false,
			'competitors' => array(),
			'excerpt'     => '',
			'error'       => '',
		);
		$res = CitedShelf_AI::ask( $job['provider'], $job['q'] );
		if ( is_wp_error( $res ) ) {
			$row['error'] = $res->get_error_message();
			return $row;
		}
		return array_merge( $row, self::analyse( $res['text'], $res['sources'] ) );
	}

	/**
	 * Decide whether an answer recommends this store.
	 *
	 * @param string   $text    Answer.
	 * @param string[] $sources Cited URLs.
	 * @return array
	 */
	public static function analyse( $text, array $sources ) {
		$domain = self::host( home_url() );
		$norm   = self::normalise( $text );
		$names  = self::store_names();

		// Products named in the answer.
		$products = array();
		foreach ( self::product_index() as $id => $title_norm ) {
			if ( self::title_in_text( $title_norm, $norm ) ) {
				$products[] = (int) $id;
				if ( count( $products ) >= 10 ) {
					break;
				}
			}
		}

		// Store, domain or brand named.
		$named = false;
		if ( '' !== $domain && false !== strpos( strtolower( $text ), $domain ) ) {
			$named = true;
		}
		foreach ( $names as $n ) {
			if ( '' !== $n && preg_match( '/(^| )' . preg_quote( $n, '/' ) . '( |$)/u', $norm ) ) {
				$named = true;
				break;
			}
		}

		// Sources: ours vs others.
		$cited_us    = false;
		$competitors = array();
		foreach ( $sources as $url ) {
			$h = self::host( $url );
			if ( '' === $h ) {
				continue;
			}
			if ( $h === $domain || ( '' !== $domain && self::ends_with( $h, '.' . $domain ) ) ) {
				$cited_us = true;
			} elseif ( ! in_array( $h, $competitors, true ) ) {
				$competitors[] = $h;
			}
		}

		$mentioned = $named || ! empty( $products ) || $cited_us;

		return array(
			'mentioned'   => $mentioned,
			'rank'        => $mentioned ? self::rank( $text, $names, $domain, $products ) : null,
			'products'    => $products,
			'cited_us'    => $cited_us,
			'competitors' => array_slice( $competitors, 0, 8 ),
			'excerpt'     => mb_substr( trim( preg_replace( '/\*\*|__|`|^#{1,6}\s*/m', '', wp_strip_all_tags( $text ) ) ), 0, 1200 ),
		);
	}

	/**
	 * Position of the first list item that mentions the store (1-based).
	 *
	 * @param string $text     Answer.
	 * @param array  $names    Normalised store names.
	 * @param string $domain   Domain.
	 * @param int[]  $products Matched product ids.
	 * @return int|null
	 */
	private static function rank( $text, array $names, $domain, array $products ) {
		$lines = preg_split( '/\r\n|\r|\n/', $text );
		$items = array();
		foreach ( $lines as $line ) {
			// Numbered items, bullets, or bold headings start a new option.
			if ( preg_match( '/^\s*(\d+[\.\)]|[-*•]|#{2,4}\s|\*\*)/u', $line ) ) {
				$items[] = $line;
			} elseif ( ! empty( $items ) ) {
				$items[ count( $items ) - 1 ] .= ' ' . $line;
			}
		}
		if ( empty( $items ) ) {
			return 1; // Mentioned in a single-answer reply.
		}
		$titles = array();
		foreach ( $products as $id ) {
			$idx = self::product_index();
			if ( isset( $idx[ $id ] ) ) {
				$titles[] = $idx[ $id ];
			}
		}
		foreach ( $items as $i => $item ) {
			$n = self::normalise( $item );
			if ( '' !== $domain && false !== strpos( strtolower( $item ), $domain ) ) {
				return $i + 1;
			}
			foreach ( $names as $name ) {
				if ( '' !== $name && preg_match( '/(^| )' . preg_quote( $name, '/' ) . '( |$)/u', $n ) ) {
					return $i + 1;
				}
			}
			foreach ( $titles as $t ) {
				if ( self::title_in_text( $t, $n ) ) {
					return $i + 1;
				}
			}
		}
		return null; // Cited as a source but not in the visible list.
	}

	/**
	 * Store name, aliases and own brands, normalised.
	 *
	 * @return string[]
	 */
	public static function store_names() {
		$names   = array( (string) CitedShelf_Settings::get( 'store_name' ) );
		$aliases = explode( ',', (string) CitedShelf_Settings::get( 'store_aliases' ) );
		$names   = array_merge( $names, $aliases, array( (string) CitedShelf_Settings::get( 'brand_fallback' ) ) );
		$out     = array();
		foreach ( $names as $n ) {
			$n = self::normalise( $n );
			if ( mb_strlen( $n ) >= 3 ) {
				$out[] = $n;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Distinct brand names across products (from taxonomy/attribute/fallback).
	 *
	 * @return string[]
	 */
	public static function store_brands() {
		$brands = array();
		foreach ( array( 'product_brand', 'pwb-brand', 'yith_product_brand', 'berocket_brand' ) as $tax ) {
			if ( taxonomy_exists( $tax ) ) {
				$terms = get_terms(
					array(
						'taxonomy'   => $tax,
						'hide_empty' => true,
						'number'     => 20,
						'orderby'    => 'count',
						'order'      => 'DESC',
					)
				);
				if ( ! is_wp_error( $terms ) ) {
					foreach ( $terms as $t ) {
						$brands[] = $t->name;
					}
				}
			}
		}
		$fallback = trim( (string) CitedShelf_Settings::get( 'brand_fallback' ) );
		if ( '' !== $fallback ) {
			$brands[] = $fallback;
		}
		return array_values( array_unique( $brands ) );
	}

	/**
	 * Normalised titles of published products (cached per request).
	 *
	 * @return array id => normalised title.
	 */
	public static function product_index() {
		static $index = null;
		if ( null !== $index ) {
			return $index;
		}
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$rows  = $wpdb->get_results( "SELECT ID, post_title FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' ORDER BY menu_order ASC, ID DESC LIMIT 2000" );
		$index = array();
		foreach ( $rows as $r ) {
			$t = self::normalise( $r->post_title );
			if ( count( explode( ' ', $t ) ) >= 2 && mb_strlen( $t ) >= 8 ) {
				$index[ (int) $r->ID ] = $t;
			}
		}
		return $index;
	}

	/**
	 * Whether a product title appears in text: whole phrase, or all its
	 * distinctive words inside one 40-word window.
	 *
	 * @param string $title Normalised title.
	 * @param string $text  Normalised text.
	 * @return bool
	 */
	public static function title_in_text( $title, $text ) {
		if ( '' === $title ) {
			return false;
		}
		if ( false !== strpos( ' ' . $text . ' ', ' ' . $title . ' ' ) ) {
			return true;
		}
		$words = array_values(
			array_filter(
				array_unique( explode( ' ', $title ) ),
				function ( $w ) {
					return mb_strlen( $w ) >= 4 && ! in_array( $w, array( 'with', 'from', 'pack', 'size', 'colour', 'color', 'black', 'white', 'small', 'large', 'medium' ), true );
				}
			)
		);
		if ( count( $words ) < 3 ) {
			return false;
		}
		$tokens = explode( ' ', $text );
		$n      = count( $tokens );
		for ( $start = 0; $start < $n; $start += 20 ) {
			$window = array_flip( array_slice( $tokens, $start, 40 ) );
			$hits   = 0;
			foreach ( $words as $w ) {
				if ( isset( $window[ $w ] ) ) {
					++$hits;
				}
			}
			if ( $hits === count( $words ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Lowercase, strip accents and punctuation, collapse spaces.
	 *
	 * @param string $s String.
	 * @return string
	 */
	public static function normalise( $s ) {
		$s = html_entity_decode( wp_strip_all_tags( (string) $s ), ENT_QUOTES, 'UTF-8' );
		$s = remove_accents( $s );
		$s = strtolower( $s );
		$s = preg_replace( '/[^a-z0-9]+/', ' ', $s );
		return trim( (string) $s );
	}

	/**
	 * Host without www.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function host( $url ) {
		$h = wp_parse_url( (string) $url, PHP_URL_HOST );
		$h = strtolower( (string) $h );
		return 0 === strpos( $h, 'www.' ) ? substr( $h, 4 ) : $h;
	}

	/**
	 * Suffix check (PHP 7.4 safe).
	 *
	 * @param string $haystack Haystack.
	 * @param string $needle   Needle.
	 * @return bool
	 */
	private static function ends_with( $haystack, $needle ) {
		return '' !== $needle && substr( $haystack, -strlen( $needle ) ) === $needle;
	}

	/**
	 * Save a finished run.
	 *
	 * @param array $results Result rows.
	 * @return array The run.
	 */
	public static function save_run( array $results ) {
		$runs = self::runs();
		$run  = array(
			'time'    => time(),
			'results' => $results,
			'stats'   => self::stats( $results ),
		);
		array_unshift( $runs, $run );
		update_option( self::RUNS, array_slice( $runs, 0, self::MAX_RUNS ), false );
		return $run;
	}

	/**
	 * All runs, newest first.
	 *
	 * @return array[]
	 */
	public static function runs() {
		$runs = get_option( self::RUNS, array() );
		return is_array( $runs ) ? $runs : array();
	}

	/**
	 * Summary numbers for a run.
	 *
	 * @param array $results Rows.
	 * @return array
	 */
	public static function stats( array $results ) {
		$ok    = array_filter(
			$results,
			function ( $r ) {
				return '' === $r['error'];
			}
		);
		$hits  = array_filter(
			$ok,
			function ( $r ) {
				return $r['mentioned'];
			}
		);
		$by    = array();
		$comps = array();
		foreach ( $ok as $r ) {
			$p = $r['provider'];
			if ( ! isset( $by[ $p ] ) ) {
				$by[ $p ] = array(
					'asked' => 0,
					'hits'  => 0,
				);
			}
			++$by[ $p ]['asked'];
			if ( $r['mentioned'] ) {
				++$by[ $p ]['hits'];
			}
			foreach ( $r['competitors'] as $c ) {
				$comps[ $c ] = ( $comps[ $c ] ?? 0 ) + 1;
			}
		}
		arsort( $comps );
		return array(
			'asked'       => count( $ok ),
			'hits'        => count( $hits ),
			'share'       => count( $ok ) ? (int) round( 100 * count( $hits ) / count( $ok ) ) : 0,
			'errors'      => count( $results ) - count( $ok ),
			'by_provider' => $by,
			'competitors' => array_slice( $comps, 0, 10, true ),
		);
	}

	/**
	 * Start the weekly run (cron). No AI request is made here: the jobs are
	 * saved and handled one per scheduled event, so no single request runs
	 * long and PHP limits are left untouched.
	 *
	 * @return null
	 */
	public static function run_all() {
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		$jobs = self::plan();
		if ( empty( $jobs ) || ! CitedShelf_Settings::ai_ready() ) {
			delete_option( self::PENDING );
			return null;
		}
		update_option(
			self::PENDING,
			array(
				'jobs'    => $jobs,
				'results' => array(),
			),
			false
		);
		wp_schedule_single_event( time(), self::BATCH_HOOK );
		return null;
	}

	/**
	 * Process exactly one job of a pending run.
	 *
	 * Progress is saved and the next event is scheduled before the AI request
	 * starts, so if the server stops this request, the job is recorded as
	 * failed and the run carries on with the next one. Nothing is lost.
	 *
	 * @return array|null The finished run, or null while jobs remain.
	 */
	public static function run_batch() {
		$state = get_option( self::PENDING );
		if ( ! is_array( $state ) ) {
			return null;
		}
		$results = isset( $state['results'] ) ? (array) $state['results'] : array();
		$jobs    = isset( $state['jobs'] ) ? (array) $state['jobs'] : array();
		if ( empty( $jobs ) ) {
			delete_option( self::PENDING );
			wp_clear_scheduled_hook( self::BATCH_HOOK );
			return empty( $results ) ? null : self::save_run( $results );
		}

		// Checkpoint: record the job as failed and schedule the next event first.
		$job       = array_shift( $jobs );
		$index     = count( $results );
		$results[] = array(
			'q'           => $job['q'],
			'provider'    => $job['provider'],
			'mentioned'   => false,
			'rank'        => null,
			'products'    => array(),
			'cited_us'    => false,
			'competitors' => array(),
			'excerpt'     => '',
			'error'       => __( 'The request did not finish.', 'citedshelf' ),
		);
		update_option(
			self::PENDING,
			array(
				'jobs'    => $jobs,
				'results' => $results,
			),
			false
		);
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, self::BATCH_HOOK );

		// One AI request, then save its result straight away.
		$results[ $index ] = self::run_job( $job );
		if ( ! empty( $jobs ) ) {
			update_option(
				self::PENDING,
				array(
					'jobs'    => $jobs,
					'results' => $results,
				),
				false
			);
			wp_clear_scheduled_hook( self::BATCH_HOOK );
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::BATCH_HOOK );
			return null;
		}
		delete_option( self::PENDING );
		wp_clear_scheduled_hook( self::BATCH_HOOK );
		return self::save_run( $results );
	}

	/**
	 * Whether a weekly run still has batches to process.
	 *
	 * @return bool
	 */
	public static function in_progress() {
		return is_array( get_option( self::PENDING ) );
	}
}
