<?php
/**
 * Admin screens and AJAX handlers.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin UI.
 */
class CitedShelf_Admin {

	const CAP = 'manage_woocommerce';

	/**
	 * Wire hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_save_settings' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( CITEDSHELF_FILE ), array( __CLASS__, 'action_links' ) );
		add_filter( 'manage_edit-product_columns', array( __CLASS__, 'product_column' ), 20 );
		add_action( 'manage_product_posts_custom_column', array( __CLASS__, 'product_column_value' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'welcome_notice' ) );
		foreach ( array( 'scan', 'vis_plan', 'vis_step', 'vis_finish', 'suggest', 'apply', 'undo', 'test_key' ) as $a ) {
			add_action( 'wp_ajax_citedshelf_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	/**
	 * Menu.
	 */
	public static function menu() {
		add_menu_page( 'CitedShelf', 'CitedShelf', self::CAP, 'citedshelf', array( __CLASS__, 'page_dashboard' ), 'dashicons-yes-alt', 56 );
		add_submenu_page( 'citedshelf', __( 'Dashboard', 'citedshelf' ), __( 'Dashboard', 'citedshelf' ), self::CAP, 'citedshelf', array( __CLASS__, 'page_dashboard' ) );
		add_submenu_page( 'citedshelf', __( 'Products', 'citedshelf' ), __( 'Products', 'citedshelf' ), self::CAP, 'citedshelf-products', array( __CLASS__, 'page_products' ) );
		add_submenu_page( 'citedshelf', __( 'AI visibility', 'citedshelf' ), __( 'AI visibility', 'citedshelf' ), self::CAP, 'citedshelf-visibility', array( __CLASS__, 'page_visibility' ) );
		add_submenu_page( 'citedshelf', __( 'Settings', 'citedshelf' ), __( 'Settings', 'citedshelf' ), self::CAP, 'citedshelf-settings', array( __CLASS__, 'page_settings' ) );
	}

	/**
	 * Scripts and styles on our pages only.
	 *
	 * @param string $hook Hook suffix.
	 */
	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'citedshelf' ) && 'edit.php' !== $hook ) {
			return;
		}
		wp_enqueue_style( 'citedshelf-admin', CITEDSHELF_URL . 'assets/admin.css', array(), CITEDSHELF_VERSION );
		if ( false === strpos( (string) $hook, 'citedshelf' ) ) {
			return;
		}
		wp_enqueue_script( 'citedshelf-admin', CITEDSHELF_URL . 'assets/admin.js', array(), CITEDSHELF_VERSION, true );
		wp_localize_script(
			'citedshelf-admin',
			'CitedShelf',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'citedshelf' ),
				'providers' => CitedShelf_AI::labels(),
				'i18n'      => array(
					'scanning'   => __( 'Scanning products…', 'citedshelf' ),
					/* translators: 1: products scanned, 2: total products. */
					'scanned'    => __( 'Scanned %1$d of %2$d', 'citedshelf' ),
					'done'       => __( 'Done. Reloading…', 'citedshelf' ),
					/* translators: 1: assistant name, 2: question. */
					'asking'     => __( 'Asking %1$s: “%2$s”', 'citedshelf' ),
					/* translators: 1: answers done, 2: total answers. */
					'progress'   => __( '%1$d of %2$d answers', 'citedshelf' ),
					'thinking'   => __( 'Writing suggestions… (10–40 seconds)', 'citedshelf' ),
					'apply'      => __( 'Apply selected', 'citedshelf' ),
					/* translators: %d: score. */
					'applied'    => __( 'Saved. New score: %d', 'citedshelf' ),
					/* translators: %d: score. */
					'undone'     => __( 'Restored. Score: %d', 'citedshelf' ),
					'current'    => __( 'Now', 'citedshelf' ),
					'suggested'  => __( 'Suggested', 'citedshelf' ),
					'missing'    => __( 'Facts to add yourself', 'citedshelf' ),
					'error'      => __( 'Something went wrong:', 'citedshelf' ),
					'noJobs'     => __( 'Add at least one question and one assistant key first.', 'citedshelf' ),
					'keyOk'      => __( 'Key works.', 'citedshelf' ),
					'testing'    => __( 'Testing…', 'citedshelf' ),
					'fields'     => array(
						'title'             => __( 'Title', 'citedshelf' ),
						'short_description' => __( 'Short description', 'citedshelf' ),
						'description'       => __( 'Description', 'citedshelf' ),
						'brand'             => __( 'Brand', 'citedshelf' ),
						'attributes'        => __( 'Attributes (added, never replaced)', 'citedshelf' ),
					),
				),
			)
		);
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=citedshelf' ) ) . '">' . esc_html__( 'Dashboard', 'citedshelf' ) . '</a>' );
		return $links;
	}

	/**
	 * Welcome notice: shown once, on the Plugins screen only, right after activation.
	 */
	public static function welcome_notice() {
		if ( ! get_option( 'citedshelf_welcome' ) || ! current_user_can( self::CAP ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->id ) {
			return;
		}
		delete_option( 'citedshelf_welcome' );
		echo '<div class="notice notice-info is-dismissible"><p>' . esc_html__( 'CitedShelf is active. Open CitedShelf in the admin menu to scan your products.', 'citedshelf' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=citedshelf' ) ) . '">' . esc_html__( 'Open CitedShelf', 'citedshelf' ) . '</a></p></div>';
	}

	/**
	 * Products list column.
	 *
	 * @param array $cols Columns.
	 * @return array
	 */
	public static function product_column( $cols ) {
		$after = isset( $cols['name'] ) ? 'name' : ( isset( $cols['title'] ) ? 'title' : '' );
		$out   = array();
		foreach ( $cols as $k => $v ) {
			$out[ $k ] = $v;
			if ( $after === $k ) {
				$out['citedshelf'] = esc_html__( 'AI ready', 'citedshelf' );
			}
		}
		if ( ! isset( $out['citedshelf'] ) ) {
			$out['citedshelf'] = esc_html__( 'AI ready', 'citedshelf' );
		}
		return $out;
	}

	/**
	 * Products list column value.
	 *
	 * @param string $col     Column.
	 * @param int    $post_id Post id.
	 */
	public static function product_column_value( $col, $post_id ) {
		if ( 'citedshelf' !== $col ) {
			return;
		}
		$s = get_post_meta( $post_id, CitedShelf_Scanner::META_SCORE, true );
		if ( '' === $s ) {
			echo '<span class="sc-muted">–</span>';
			return;
		}
		echo self::badge( (int) $s ); // phpcs:ignore WordPress.Security.EscapeOutput
	}

	/* ------------------------------------------------------------------ */
	/* Pages                                                              */
	/* ------------------------------------------------------------------ */

	/**
	 * Shared header with tabs.
	 *
	 * @param string $active Active slug.
	 */
	private static function header( $active ) {
		$tabs = array(
			'citedshelf'            => __( 'Dashboard', 'citedshelf' ),
			'citedshelf-products'   => __( 'Products', 'citedshelf' ),
			'citedshelf-visibility' => __( 'AI visibility', 'citedshelf' ),
			'citedshelf-settings'   => __( 'Settings', 'citedshelf' ),
		);
		echo '<div class="wrap sc-wrap"><div class="sc-head"><h1 class="sc-logo"><span class="sc-mark" aria-hidden="true"></span>CitedShelf</h1><p class="sc-tag">' . esc_html__( 'Get your products recommended by AI shopping assistants.', 'citedshelf' ) . '</p></div>';
		echo '<nav class="nav-tab-wrapper sc-tabs">';
		foreach ( $tabs as $slug => $label ) {
			printf(
				'<a href="%s" class="nav-tab%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . $slug ) ),
				$slug === $active ? ' nav-tab-active' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Dashboard.
	 */
	public static function page_dashboard() {
		$summary = get_option( CitedShelf_Scanner::SUMMARY, array() );
		$runs    = CitedShelf_Visibility::runs();
		self::header( 'citedshelf' );

		if ( empty( $summary ) ) {
			echo '<div class="sc-card sc-empty"><h2>' . esc_html__( 'Your free AI shopping readiness scan', 'citedshelf' ) . '</h2>';
			echo '<p>' . esc_html__( 'CitedShelf checks every product against what ChatGPT, Gemini and Perplexity need to show and recommend it: brand, identifiers, images, price, descriptions and variants. The scan runs on your own site; nothing is sent anywhere.', 'citedshelf' ) . '</p>';
			echo '<button class="button button-primary button-hero" data-sc-scan>' . esc_html__( 'Scan my products', 'citedshelf' ) . '</button><p class="sc-progress" aria-live="polite"></p></div></div>';
			return;
		}

		$overall = (int) $summary['overall'];
		echo '<div class="sc-grid">';

		// Score card.
		echo '<div class="sc-card sc-score-card"><h2>' . esc_html__( 'AI shopping readiness', 'citedshelf' ) . '</h2>';
		echo self::ring( $overall ); // phpcs:ignore WordPress.Security.EscapeOutput
		echo '<p class="sc-muted">' . esc_html(
			sprintf(
				/* translators: 1: products, 2: date. */
				__( '%1$d products · scanned %2$s', 'citedshelf' ),
				(int) $summary['products'],
				wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $summary['time'] )
			)
		) . '</p>';
		$b     = $summary['bands'];
		$total = max( 1, $b['good'] + $b['fair'] + $b['poor'] );
		echo '<div class="sc-bands" role="img" aria-label="' . esc_attr( sprintf( '%d good, %d fair, %d poor', $b['good'], $b['fair'], $b['poor'] ) ) . '">';
		foreach ( array( 'good', 'fair', 'poor' ) as $k ) {
			if ( $b[ $k ] ) {
				printf( '<span class="sc-band sc-%1$s" style="width:%2$s%%"></span>', esc_attr( $k ), esc_attr( round( 100 * $b[ $k ] / $total, 2 ) ) );
			}
		}
		echo '</div><ul class="sc-legend">';
		/* translators: %d: number of products. */
		printf( '<li><i class="sc-good"></i>%s</li>', esc_html( sprintf( __( '%d ready', 'citedshelf' ), $b['good'] ) ) );
		/* translators: %d: number of products. */
		printf( '<li><i class="sc-fair"></i>%s</li>', esc_html( sprintf( __( '%d need work', 'citedshelf' ), $b['fair'] ) ) );
		/* translators: %d: number of products. */
		printf( '<li><i class="sc-poor"></i>%s</li>', esc_html( sprintf( __( '%d at risk', 'citedshelf' ), $b['poor'] ) ) );
		echo '</ul><p><button class="button" data-sc-scan>' . esc_html__( 'Scan again', 'citedshelf' ) . '</button> <a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=citedshelf-products' ) ) . '">' . esc_html__( 'Fix products', 'citedshelf' ) . '</a></p><p class="sc-progress" aria-live="polite"></p></div>';

		// Visibility card.
		echo '<div class="sc-card"><h2>' . esc_html__( 'Are AI assistants recommending you?', 'citedshelf' ) . '</h2>';
		if ( empty( $runs ) ) {
			echo '<p>' . esc_html__( 'Track real shopper questions in ChatGPT, Gemini and Perplexity every week and see whether your store, brands or products appear, and who appears instead.', 'citedshelf' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=citedshelf-visibility' ) ) . '">' . esc_html__( 'Set up tracking', 'citedshelf' ) . '</a></p>';
		} else {
			$s = $runs[0]['stats'];
			echo '<p class="sc-big">' . esc_html( $s['share'] ) . '%</p>';
			/* translators: 1: answers mentioning the store, 2: answers checked, 3: time ago. */
			echo '<p>' . esc_html( sprintf( __( 'of answers mentioned you (%1$d of %2$d), %3$s.', 'citedshelf' ), $s['hits'], $s['asked'], human_time_diff( $runs[0]['time'] ) . ' ' . __( 'ago', 'citedshelf' ) ) ) . '</p>';
			echo self::trend( $runs ); // phpcs:ignore WordPress.Security.EscapeOutput
			if ( ! empty( $s['competitors'] ) ) {
				echo '<h3>' . esc_html__( 'Cited instead of you', 'citedshelf' ) . '</h3><ol class="sc-comp">';
				foreach ( array_slice( $s['competitors'], 0, 5, true ) as $d => $n ) {
					echo '<li><span>' . esc_html( $d ) . '</span><b>' . esc_html( $n ) . '</b></li>';
				}
				echo '</ol>';
			}
			echo '<p><a class="button" href="' . esc_url( admin_url( 'admin.php?page=citedshelf-visibility' ) ) . '">' . esc_html__( 'See every answer', 'citedshelf' ) . '</a></p>';
		}
		echo '</div>';

		// Top issues.
		echo '<div class="sc-card sc-wide"><h2>' . esc_html__( 'Fix these first', 'citedshelf' ) . '</h2>';
		if ( empty( $summary['top_issues'] ) ) {
			echo '<p>' . esc_html__( 'No product issues found. Nice work.', 'citedshelf' ) . '</p>';
		} else {
			echo '<table class="widefat striped sc-issues"><thead><tr><th>' . esc_html__( 'Issue', 'citedshelf' ) . '</th><th>' . esc_html__( 'Products', 'citedshelf' ) . '</th><th>' . esc_html__( 'How to fix', 'citedshelf' ) . '</th></tr></thead><tbody>';
			foreach ( $summary['top_issues'] as $code => $i ) {
				printf(
					'<tr><td><span class="sc-sev sc-sev-%1$s">%2$s</span> %3$s</td><td><a href="%4$s">%5$d</a></td><td>%6$s</td></tr>',
					esc_attr( $i['severity'] ),
					esc_html( self::severity_label( $i['severity'] ) ),
					esc_html( $i['message'] ),
					esc_url( admin_url( 'admin.php?page=citedshelf-products&issue=' . rawurlencode( $code ) ) ),
					(int) $i['count'],
					esc_html( $i['fix'] )
				);
			}
			echo '</tbody></table>';
		}
		echo '</div>';

		// Store checks.
		echo '<div class="sc-card sc-wide"><h2>' . esc_html__( 'Store-level checks', 'citedshelf' ) . '</h2><ul class="sc-checks">';
		foreach ( $summary['store'] as $c ) {
			printf(
				'<li class="%1$s"><span class="sc-dot" aria-hidden="true"></span><b>%2$s</b>%3$s</li>',
				$c['ok'] ? 'ok' : 'bad',
				esc_html( $c['label'] ),
				$c['ok'] ? '' : '<span class="sc-muted"> — ' . esc_html( $c['fix'] ) . '</span>'
			);
		}
		echo '</ul></div>';

		echo '</div></div>';
	}

	/**
	 * Products page.
	 */
	public static function page_products() {
		self::header( 'citedshelf-products' );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters.
		$band  = isset( $_GET['band'] ) ? sanitize_key( wp_unslash( $_GET['band'] ) ) : '';
		$issue = isset( $_GET['issue'] ) ? sanitize_key( wp_unslash( $_GET['issue'] ) ) : '';
		$paged = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1;
		// phpcs:enable

		$meta = array(
			array(
				'key'     => CitedShelf_Scanner::META_SCORE,
				'compare' => 'EXISTS',
			),
		);
		if ( 'poor' === $band ) {
			$meta[] = array(
				'key'     => CitedShelf_Scanner::META_SCORE,
				'value'   => 50,
				'compare' => '<',
				'type'    => 'NUMERIC',
			);
		} elseif ( 'fair' === $band ) {
			$meta[] = array(
				'key'     => CitedShelf_Scanner::META_SCORE,
				'value'   => array( 50, 79 ),
				'compare' => 'BETWEEN',
				'type'    => 'NUMERIC',
			);
		} elseif ( 'good' === $band ) {
			$meta[] = array(
				'key'     => CitedShelf_Scanner::META_SCORE,
				'value'   => 80,
				'compare' => '>=',
				'type'    => 'NUMERIC',
			);
		}
		if ( '' !== $issue ) {
			$meta[] = array(
				'key'     => CitedShelf_Scanner::META_ISSUES,
				'value'   => '"' . $issue . '"',
				'compare' => 'LIKE',
			);
		}
		$q = new WP_Query(
			array(
				'post_type'      => 'product',
				'post_status'    => 'publish',
				'posts_per_page' => 20,
				'paged'          => $paged,
				'meta_key'       => CitedShelf_Scanner::META_SCORE, // phpcs:ignore WordPress.DB.SlowDBQuery
				'orderby'        => array(
					'meta_value_num' => 'ASC',
					'ID'             => 'ASC',
				),
				'meta_query'     => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);

		echo '<div class="sc-card sc-wide">';
		echo '<div class="sc-filters">';
		$base = admin_url( 'admin.php?page=citedshelf-products' );
		foreach (
			array(
				''     => __( 'All', 'citedshelf' ),
				'poor' => __( 'At risk (<50)', 'citedshelf' ),
				'fair' => __( 'Need work (50–79)', 'citedshelf' ),
				'good' => __( 'Ready (80+)', 'citedshelf' ),
			) as $k => $label
		) {
			printf( '<a class="button%s" href="%s">%s</a> ', $k === $band && '' === $issue ? ' button-primary' : '', esc_url( $k ? add_query_arg( 'band', $k, $base ) : $base ), esc_html( $label ) );
		}
		if ( '' !== $issue ) {
			echo '<span class="sc-chip">' . esc_html__( 'Filtered by one issue', 'citedshelf' ) . ' <a href="' . esc_url( $base ) . '">×</a></span>';
		}
		echo '</div>';

		if ( ! CitedShelf_Settings::ai_ready() ) {
			/* translators: %s: settings page URL. */
			echo '<p class="sc-hint">' . wp_kses_post( sprintf( __( 'Tip: add an OpenAI or Gemini key in <a href="%s">Settings</a> to improve products with one click.', 'citedshelf' ), esc_url( admin_url( 'admin.php?page=citedshelf-settings' ) ) ) ) . '</p>';
		}

		if ( ! $q->have_posts() ) {
			echo '<p>' . esc_html__( 'No scanned products match. Run a scan from the Dashboard.', 'citedshelf' ) . '</p></div></div>';
			return;
		}

		echo '<table class="widefat sc-products"><thead><tr><th class="sc-col-img"></th><th>' . esc_html__( 'Product', 'citedshelf' ) . '</th><th>' . esc_html__( 'Score', 'citedshelf' ) . '</th><th>' . esc_html__( 'What to fix', 'citedshelf' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $q->posts as $post ) {
			$product = wc_get_product( $post->ID );
			if ( ! $product ) {
				continue;
			}
			$score  = (int) get_post_meta( $post->ID, CitedShelf_Scanner::META_SCORE, true );
			$issues = (array) get_post_meta( $post->ID, CitedShelf_Scanner::META_ISSUES, true );
			$backup = get_post_meta( $post->ID, CitedShelf_Enricher::META_BACKUP, true );
			echo '<tr data-id="' . esc_attr( $post->ID ) . '">';
			echo '<td class="sc-col-img">' . wp_kses_post( $product->get_image( array( 48, 48 ) ) ) . '</td>';
			echo '<td><a href="' . esc_url( get_edit_post_link( $post->ID ) ) . '"><strong>' . esc_html( $product->get_name() ) . '</strong></a></td>';
			echo '<td class="sc-score-cell">' . self::badge( $score ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput
			echo '<td><ul class="sc-issue-list">';
			foreach ( array_slice( $issues, 0, 3 ) as $i ) {
				printf( '<li><span class="sc-sev sc-sev-%1$s">%2$s</span> %3$s</li>', esc_attr( $i['severity'] ), esc_html( self::severity_label( $i['severity'] ) ), esc_html( $i['message'] ) );
			}
			if ( count( $issues ) > 3 ) {
				/* translators: %d: number of further issues. */
				echo '<li class="sc-muted">' . esc_html( sprintf( __( '+%d more', 'citedshelf' ), count( $issues ) - 3 ) ) . '</li>';
			}
			if ( empty( $issues ) ) {
				echo '<li class="sc-muted">' . esc_html__( 'Nothing to fix', 'citedshelf' ) . '</li>';
			}
			echo '</ul></td><td class="sc-actions">';
			if ( CitedShelf_Settings::ai_ready() ) {
				echo '<button class="button button-primary" data-sc-suggest="' . esc_attr( $post->ID ) . '">' . esc_html__( 'Improve with AI', 'citedshelf' ) . '</button> ';
			}
			if ( is_array( $backup ) ) {
				echo '<button class="button" data-sc-undo="' . esc_attr( $post->ID ) . '">' . esc_html__( 'Undo last change', 'citedshelf' ) . '</button>';
			}
			echo '</td></tr>';
			echo '<tr class="sc-panel-row" hidden><td colspan="5"><div class="sc-panel" data-panel="' . esc_attr( $post->ID ) . '"></div></td></tr>';
		}
		echo '</tbody></table>';

		$pages = (int) $q->max_num_pages;
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">';
			echo wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%' ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			);
			echo '</div></div>';
		}
		echo '</div></div>';
	}

	/**
	 * Visibility page.
	 */
	public static function page_visibility() {
		self::header( 'citedshelf-visibility' );
		$runs      = CitedShelf_Visibility::runs();
		$questions = CitedShelf_Visibility::questions();
		$labels    = CitedShelf_AI::labels();
		$active    = CitedShelf_Settings::active_providers();

		if ( ! CitedShelf_Settings::ai_ready() ) {
			echo '<div class="sc-card sc-wide sc-setup"><h2>' . esc_html__( 'Connect at least one assistant', 'citedshelf' ) . '</h2>';
			echo '<p>' . esc_html__( 'CitedShelf asks ChatGPT, Gemini and Perplexity the questions your shoppers ask, using your own API keys, so you pay the providers directly (usually a few cents a week) and no data passes through us.', 'citedshelf' ) . '</p>';
			echo '<p><a class="button button-primary" href="' . esc_url( admin_url( 'admin.php?page=citedshelf-settings' ) ) . '">' . esc_html__( 'Add a key', 'citedshelf' ) . '</a></p></div>';
		}

		echo '<div class="sc-grid">';
		echo '<form class="sc-card" method="post">';
		wp_nonce_field( 'citedshelf_questions', 'citedshelf_q_nonce' );
		echo '<h2>' . esc_html__( 'Shopper questions to track', 'citedshelf' ) . '</h2>';
		/* translators: %d: maximum number of questions. */
		echo '<p class="sc-muted">' . esc_html( sprintf( __( 'One per line, up to %d. Write them the way a customer would ask an assistant.', 'citedshelf' ), CitedShelf_Visibility::MAX_QUESTIONS ) ) . '</p>';
		echo '<textarea name="citedshelf_questions" rows="10" class="large-text" id="sc-questions" placeholder="' . esc_attr__( 'What is the best waterproof dog bed for a large dog?', 'citedshelf' ) . '">' . esc_textarea( implode( "\n", $questions ) ) . '</textarea>';
		echo '<p><button type="button" class="button" data-sc-suggestq="' . esc_attr( wp_json_encode( CitedShelf_Visibility::suggest_questions() ) ) . '">' . esc_html__( 'Suggest questions from my categories', 'citedshelf' ) . '</button> ';
		echo '<button class="button button-primary" type="submit">' . esc_html__( 'Save questions', 'citedshelf' ) . '</button></p></form>';

		echo '<div class="sc-card"><h2>' . esc_html__( 'Check now', 'citedshelf' ) . '</h2>';
		echo '<p>' . esc_html__( 'Assistants connected:', 'citedshelf' ) . ' ';
		foreach ( $labels as $slug => $label ) {
			printf( '<span class="sc-chip %s">%s</span> ', in_array( $slug, $active, true ) ? 'on' : 'off', esc_html( $label ) );
		}
		echo '</p><p class="sc-muted">' . esc_html__( 'Runs automatically every Monday. A manual check takes about 10–30 seconds per answer.', 'citedshelf' ) . '</p>';
		$disabled = ( empty( $questions ) || ! CitedShelf_Settings::ai_ready() ) ? ' disabled' : '';
		echo '<button class="button button-primary button-hero" data-sc-run' . esc_attr( $disabled ) . '>' . esc_html__( 'Run visibility check', 'citedshelf' ) . '</button>';
		echo '<p class="sc-progress" aria-live="polite"></p>';
		echo '<p class="sc-muted sc-small">' . esc_html__( 'Answers come from each provider’s API with web search on. They can differ from what a shopper sees in the app and vary between runs, so watch the trend over several weeks.', 'citedshelf' ) . '</p></div>';
		echo '</div>';

		if ( ! empty( $runs ) ) {
			$run = $runs[0];
			/* translators: %s: date and time. */
			echo '<div class="sc-card sc-wide"><h2>' . esc_html( sprintf( __( 'Latest results · %s', 'citedshelf' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $run['time'] ) ) ) . '</h2>';
			echo self::trend( $runs, true ); // phpcs:ignore WordPress.Security.EscapeOutput
			$grid = array();
			foreach ( $run['results'] as $i => $r ) {
				$grid[ $r['q'] ][ $r['provider'] ] = array( $i, $r );
			}
			$used = array_values( array_unique( wp_list_pluck( $run['results'], 'provider' ) ) );
			echo '<table class="widefat striped sc-results"><thead><tr><th>' . esc_html__( 'Question', 'citedshelf' ) . '</th>';
			foreach ( $used as $p ) {
				echo '<th>' . esc_html( $labels[ $p ] ?? $p ) . '</th>';
			}
			echo '</tr></thead><tbody>';
			foreach ( $grid as $q => $cells ) {
				echo '<tr><td>' . esc_html( $q ) . '</td>';
				foreach ( $used as $p ) {
					echo '<td>';
					if ( isset( $cells[ $p ] ) ) {
						list( $i, $r ) = $cells[ $p ];
						if ( '' !== $r['error'] ) {
							echo '<span class="sc-res err" title="' . esc_attr( $r['error'] ) . '">' . esc_html__( 'Error', 'citedshelf' ) . '</span>';
						} elseif ( $r['mentioned'] ) {
							/* translators: %d: position in the answer. */
							$txt = $r['rank'] ? sprintf( __( 'Yes · #%d', 'citedshelf' ), $r['rank'] ) : __( 'Cited', 'citedshelf' );
							echo '<span class="sc-res yes">' . esc_html( $txt ) . '</span>';
						} else {
							echo '<span class="sc-res no">' . esc_html__( 'No', 'citedshelf' ) . '</span>';
						}
						echo '<details><summary>' . esc_html__( 'Answer', 'citedshelf' ) . '</summary>';
						if ( ! empty( $r['products'] ) ) {
							echo '<p><b>' . esc_html__( 'Your products named:', 'citedshelf' ) . '</b> ';
							$names = array();
							foreach ( $r['products'] as $pid ) {
								$names[] = '<a href="' . esc_url( get_edit_post_link( $pid ) ) . '">' . esc_html( get_the_title( $pid ) ) . '</a>';
							}
							echo wp_kses_post( implode( ', ', $names ) ) . '</p>';
						}
						if ( ! empty( $r['competitors'] ) ) {
							echo '<p><b>' . esc_html__( 'Sources cited:', 'citedshelf' ) . '</b> ' . esc_html( implode( ', ', $r['competitors'] ) ) . '</p>';
						}
						echo '<div class="sc-excerpt">' . nl2br( esc_html( $r['excerpt'] ?: $r['error'] ) ) . '</div></details>';
					}
					echo '</td>';
				}
				echo '</tr>';
			}
			echo '</tbody></table></div>';
		}
		echo '</div>';
	}

	/**
	 * Settings page.
	 */
	public static function page_settings() {
		$s = CitedShelf_Settings::all();
		self::header( 'citedshelf-settings' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['updated'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Settings saved.', 'citedshelf' ) . '</p></div>';
		}
		echo '<form method="post" class="sc-card sc-wide sc-settings">';
		wp_nonce_field( 'citedshelf_settings', 'citedshelf_settings_nonce' );

		echo '<h2>' . esc_html__( 'AI assistants', 'citedshelf' ) . '</h2>';
		if ( function_exists( 'wp_ai_client_prompt' ) ) {
			echo '<p>' . wp_kses_post(
				sprintf(
					/* translators: %s: URL of the WordPress Connectors settings screen. */
					__( 'CitedShelf uses the AI providers you connect in <a href="%s">Settings → Connectors</a>. A key below is only needed for an assistant WordPress cannot connect to (such as Perplexity), or if you prefer to keep a separate key for CitedShelf.', 'citedshelf' ),
					esc_url( admin_url( 'options-connectors.php' ) )
				)
			) . '</p>';
		}
		echo '<p>' . esc_html__( 'Keys added here are stored encrypted in your database and only sent to that provider. Leave a field empty to keep the saved key.', 'citedshelf' ) . '</p>';
		echo '<label class="sc-consent"><input type="checkbox" name="consent" value="1" ' . checked( $s['consent'], true, false ) . '> ' . esc_html__( 'I agree that CitedShelf may send my shopper questions to OpenAI, Google (Gemini) and Perplexity, and the product data I choose to improve to OpenAI or Google (Gemini), under their terms and privacy policies. CitedShelf never uses any other AI provider, even if one is connected in Settings → Connectors.', 'citedshelf' ) . '</label>';

		$rows = array(
			'openai'     => array( 'ChatGPT (OpenAI)', 'https://platform.openai.com/api-keys', __( 'Used for visibility checks and product improvement.', 'citedshelf' ) ),
			'gemini'     => array( 'Gemini (Google)', 'https://aistudio.google.com/apikey', __( 'Used for visibility checks and product improvement.', 'citedshelf' ) ),
			'perplexity' => array( 'Perplexity', 'https://www.perplexity.ai/account/api/keys', __( 'Used for visibility checks.', 'citedshelf' ) ),
		);
		echo '<table class="form-table" role="presentation">';
		foreach ( $rows as $p => $info ) {
			$saved = (string) $s[ $p . '_key' ];
			echo '<tr><th scope="row"><label for="sc-' . esc_attr( $p ) . '">' . esc_html( $info[0] ) . '</label></th><td>';
			if ( CitedShelf_AI::core_available( $p ) ) {
				echo '<p class="sc-connected"><strong>' . esc_html__( 'Connected through WordPress (Settings → Connectors).', 'citedshelf' ) . '</strong> <button type="button" class="button" data-sc-test="' . esc_attr( $p ) . '">' . esc_html__( 'Test', 'citedshelf' ) . '</button> <span class="sc-test-result" data-for="' . esc_attr( $p ) . '"></span></p>';
			}
			echo '<input type="password" autocomplete="new-password" class="regular-text" id="sc-' . esc_attr( $p ) . '" name="' . esc_attr( $p ) . '_key" placeholder="' . esc_attr( $saved ? CitedShelf_Settings::mask( $saved ) : __( 'Paste API key', 'citedshelf' ) ) . '"> ';
			if ( $saved ) {
				if ( ! CitedShelf_AI::core_available( $p ) ) {
					echo '<button type="button" class="button" data-sc-test="' . esc_attr( $p ) . '">' . esc_html__( 'Test', 'citedshelf' ) . '</button> <span class="sc-test-result" data-for="' . esc_attr( $p ) . '"></span> ';
				}
				echo '<label><input type="checkbox" name="remove_' . esc_attr( $p ) . '" value="1"> ' . esc_html__( 'Remove', 'citedshelf' ) . '</label>';
			}
			echo '<p class="description">' . esc_html( $info[2] ) . ' <a href="' . esc_url( $info[1] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Get a key', 'citedshelf' ) . '</a> · ' . esc_html__( 'Model:', 'citedshelf' ) . ' <input type="text" class="small-text sc-model" name="' . esc_attr( $p ) . '_model" value="' . esc_attr( $s[ $p . '_model' ] ) . '"></p>';
			echo '</td></tr>';
		}
		echo '<tr><th scope="row">' . esc_html__( 'Product improvement uses', 'citedshelf' ) . '</th><td><select name="enrich_provider">';
		foreach (
			array(
				'auto'   => __( 'Automatic (OpenAI, then Google)', 'citedshelf' ),
				'openai' => 'ChatGPT (OpenAI)',
				'gemini' => 'Gemini (Google)',
			) as $k => $l
		) {
			printf( '<option value="%s" %s>%s</option>', esc_attr( $k ), selected( $s['enrich_provider'], $k, false ), esc_html( $l ) );
		}
		echo '</select></td></tr></table>';

		echo '<h2>' . esc_html__( 'Your store', 'citedshelf' ) . '</h2><table class="form-table" role="presentation">';
		self::text_row( 'store_name', __( 'Store name', 'citedshelf' ), $s['store_name'], __( 'How shoppers and assistants refer to your shop.', 'citedshelf' ) );
		self::text_row( 'store_aliases', __( 'Other names', 'citedshelf' ), $s['store_aliases'], __( 'Comma-separated: old names, short names, your own brand names.', 'citedshelf' ) );
		self::text_row( 'brand_fallback', __( 'Default brand', 'citedshelf' ), $s['brand_fallback'], __( 'Used for products without a brand, e.g. your own label for handmade goods.', 'citedshelf' ) );
		self::text_row( 'country', __( 'Shoppers are in', 'citedshelf' ), $s['country'], __( 'Country added to tracked questions, e.g. "United States" or "Portugal". Leave empty for none.', 'citedshelf' ) );
		self::text_row( 'language', __( 'Product language', 'citedshelf' ), $s['language'], __( 'Language for AI rewrites, e.g. "Portuguese". Empty uses the site language.', 'citedshelf' ) );
		echo '</table>';

		echo '<h2>' . esc_html__( 'Weekly email', 'citedshelf' ) . '</h2><table class="form-table" role="presentation">';
		echo '<tr><th scope="row">' . esc_html__( 'Send report', 'citedshelf' ) . '</th><td><label><input type="checkbox" name="weekly_email" value="1" ' . checked( $s['weekly_email'], true, false ) . '> ' . esc_html__( 'Email me a summary every Monday', 'citedshelf' ) . '</label></td></tr>';
		self::text_row( 'email_to', __( 'Send to', 'citedshelf' ), $s['email_to'], '' );
		echo '</table>';

		submit_button( __( 'Save settings', 'citedshelf' ) );
		echo '</form></div>';
	}

	/**
	 * Text field row.
	 *
	 * @param string $name  Name.
	 * @param string $label Label.
	 * @param string $value Value.
	 * @param string $help  Help.
	 */
	private static function text_row( $name, $label, $value, $help ) {
		printf(
			'<tr><th scope="row"><label for="sc-%1$s">%2$s</label></th><td><input type="text" class="regular-text" id="sc-%1$s" name="%1$s" value="%3$s">%4$s</td></tr>',
			esc_attr( $name ),
			esc_html( $label ),
			esc_attr( $value ),
			$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
		);
	}

	/**
	 * Save settings / questions forms.
	 */
	public static function maybe_save_settings() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		if ( isset( $_POST['citedshelf_q_nonce'] ) && wp_verify_nonce( sanitize_key( wp_unslash( $_POST['citedshelf_q_nonce'] ) ), 'citedshelf_questions' ) ) {
			CitedShelf_Visibility::save_questions( isset( $_POST['citedshelf_questions'] ) ? sanitize_textarea_field( wp_unslash( $_POST['citedshelf_questions'] ) ) : '' );
			wp_safe_redirect( admin_url( 'admin.php?page=citedshelf-visibility' ) );
			exit;
		}
		if ( ! isset( $_POST['citedshelf_settings_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['citedshelf_settings_nonce'] ) ), 'citedshelf_settings' ) ) {
			return;
		}
		$current = CitedShelf_Settings::all();
		$new     = array(
			'consent'      => ! empty( $_POST['consent'] ),
			'weekly_email' => ! empty( $_POST['weekly_email'] ),
		);
		foreach ( array( 'store_name', 'store_aliases', 'brand_fallback', 'country', 'language' ) as $k ) {
			$new[ $k ] = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : '';
		}
		$email           = isset( $_POST['email_to'] ) ? sanitize_email( wp_unslash( $_POST['email_to'] ) ) : '';
		$new['email_to'] = is_email( $email ) ? $email : $current['email_to'];
		$enrich          = isset( $_POST['enrich_provider'] ) ? sanitize_key( wp_unslash( $_POST['enrich_provider'] ) ) : 'auto';
		$new['enrich_provider'] = in_array( $enrich, array( 'auto', 'openai', 'gemini' ), true ) ? $enrich : 'auto';
		foreach ( array( 'openai', 'gemini', 'perplexity' ) as $p ) {
			$model = isset( $_POST[ $p . '_model' ] ) ? sanitize_text_field( wp_unslash( $_POST[ $p . '_model' ] ) ) : '';
			$new[ $p . '_model' ] = preg_match( '/^[A-Za-z0-9._:\-\/]{2,80}$/', $model ) ? $model : CitedShelf_Settings::defaults()[ $p . '_model' ];
			$key  = isset( $_POST[ $p . '_key' ] ) ? trim( sanitize_text_field( wp_unslash( $_POST[ $p . '_key' ] ) ) ) : '';
			if ( ! empty( $_POST[ 'remove_' . $p ] ) ) {
				$new[ $p . '_key' ] = '';
			} elseif ( '' !== $key ) {
				$new[ $p . '_key' ] = $key;
			}
		}
		CitedShelf_Settings::update( $new );
		wp_safe_redirect( admin_url( 'admin.php?page=citedshelf-settings&updated=1' ) );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                               */
	/* ------------------------------------------------------------------ */

	/**
	 * Common guard.
	 */
	private static function guard() {
		check_ajax_referer( 'citedshelf', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'citedshelf' ) ), 403 );
		}
	}

	/**
	 * Scan one batch.
	 */
	public static function ajax_scan() {
		self::guard();
		$page = isset( $_POST['page'] ) ? absint( $_POST['page'] ) : 1;
		wp_send_json_success( CitedShelf_Scanner::scan_batch( $page ) );
	}

	/**
	 * Start a visibility run.
	 */
	public static function ajax_vis_plan() {
		self::guard();
		$jobs = CitedShelf_Visibility::plan();
		set_transient( 'citedshelf_plan_' . get_current_user_id(), $jobs, HOUR_IN_SECONDS );
		set_transient( 'citedshelf_results_' . get_current_user_id(), array(), HOUR_IN_SECONDS );
		wp_send_json_success(
			array(
				'jobs' => array_map(
					function ( $j ) {
						return array(
							'q'        => $j['q'],
							'provider' => $j['provider'],
						);
					},
					$jobs
				),
			)
		);
	}

	/**
	 * Run one visibility job.
	 */
	public static function ajax_vis_step() {
		self::guard();
		$i    = isset( $_POST['i'] ) ? absint( $_POST['i'] ) : 0;
		$jobs = get_transient( 'citedshelf_plan_' . get_current_user_id() );
		if ( ! is_array( $jobs ) || ! isset( $jobs[ $i ] ) ) {
			wp_send_json_error( array( 'message' => __( 'This check expired. Start again.', 'citedshelf' ) ) );
		}
		$row     = CitedShelf_Visibility::run_job( $jobs[ $i ] );
		$results = get_transient( 'citedshelf_results_' . get_current_user_id() );
		$results = is_array( $results ) ? $results : array();
		$results[ $i ] = $row;
		set_transient( 'citedshelf_results_' . get_current_user_id(), $results, HOUR_IN_SECONDS );
		wp_send_json_success(
			array(
				'mentioned' => $row['mentioned'],
				'error'     => $row['error'],
			)
		);
	}

	/**
	 * Save a finished run.
	 */
	public static function ajax_vis_finish() {
		self::guard();
		$results = get_transient( 'citedshelf_results_' . get_current_user_id() );
		if ( ! is_array( $results ) || empty( $results ) ) {
			wp_send_json_error( array( 'message' => __( 'No answers to save.', 'citedshelf' ) ) );
		}
		ksort( $results );
		$run = CitedShelf_Visibility::save_run( array_values( $results ) );
		delete_transient( 'citedshelf_plan_' . get_current_user_id() );
		delete_transient( 'citedshelf_results_' . get_current_user_id() );
		wp_send_json_success( $run['stats'] );
	}

	/**
	 * Suggest product improvements.
	 */
	public static function ajax_suggest() {
		self::guard();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'citedshelf' ) ), 403 );
		}
		$r = CitedShelf_Enricher::suggest( $id );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( $r );
	}

	/**
	 * Apply selected fields.
	 */
	public static function ajax_apply() {
		self::guard();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'citedshelf' ) ), 403 );
		}
		$fields = isset( $_POST['fields'] ) ? array_map( 'sanitize_key', (array) wp_unslash( $_POST['fields'] ) ) : array();
		$r      = CitedShelf_Enricher::apply( $id, $fields );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'score' => $r['score'] ) );
	}

	/**
	 * Undo last apply.
	 */
	public static function ajax_undo() {
		self::guard();
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! current_user_can( 'edit_post', $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'citedshelf' ) ), 403 );
		}
		$r = CitedShelf_Enricher::undo( $id );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success( array( 'score' => $r['score'] ) );
	}

	/**
	 * Test a saved key.
	 */
	public static function ajax_test_key() {
		self::guard();
		$p = isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '';
		if ( ! array_key_exists( $p, CitedShelf_AI::labels() ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown assistant.', 'citedshelf' ) ) );
		}
		$r = CitedShelf_AI::test( $p );
		if ( is_wp_error( $r ) ) {
			wp_send_json_error( array( 'message' => $r->get_error_message() ) );
		}
		wp_send_json_success();
	}

	/* ------------------------------------------------------------------ */
	/* Small renderers                                                    */
	/* ------------------------------------------------------------------ */

	/**
	 * Score badge.
	 *
	 * @param int $s Score.
	 * @return string HTML.
	 */
	public static function badge( $s ) {
		$band = $s >= 80 ? 'good' : ( $s >= 50 ? 'fair' : 'poor' );
		return '<span class="sc-badge sc-' . esc_attr( $band ) . '">' . esc_html( $s ) . '</span>';
	}

	/**
	 * Severity label.
	 *
	 * @param string $sev Severity.
	 * @return string
	 */
	private static function severity_label( $sev ) {
		$map = array(
			'high'   => __( 'High', 'citedshelf' ),
			'medium' => __( 'Medium', 'citedshelf' ),
			'low'    => __( 'Low', 'citedshelf' ),
		);
		return $map[ $sev ] ?? $sev;
	}

	/**
	 * Score ring.
	 *
	 * @param int $score Score.
	 * @return string SVG.
	 */
	private static function ring( $score ) {
		$band = $score >= 80 ? 'good' : ( $score >= 50 ? 'fair' : 'poor' );
		$c    = 2 * M_PI * 52;
		$off  = $c * ( 1 - $score / 100 );
		return sprintf(
			'<div class="sc-ring sc-%1$s"><svg viewBox="0 0 120 120" role="img" aria-label="%2$s"><circle cx="60" cy="60" r="52" class="sc-ring-bg"/><circle cx="60" cy="60" r="52" class="sc-ring-fg" stroke-dasharray="%3$.2f" stroke-dashoffset="%4$.2f" transform="rotate(-90 60 60)"/></svg><span><b>%5$d</b><small>/100</small></span></div>',
			esc_attr( $band ),
			/* translators: %d: score. */
			esc_attr( sprintf( __( 'Score %d out of 100', 'citedshelf' ), $score ) ),
			$c,
			$off,
			(int) $score
		);
	}

	/**
	 * Share-of-answers trend, oldest to newest.
	 *
	 * @param array $runs  Runs (newest first).
	 * @param bool  $large Larger version.
	 * @return string HTML.
	 */
	private static function trend( array $runs, $large = false ) {
		$runs = array_reverse( array_slice( $runs, 0, 12 ) );
		if ( count( $runs ) < 2 ) {
			return '';
		}
		$w   = $large ? 600 : 280;
		$h   = $large ? 120 : 60;
		$n   = count( $runs );
		$bw  = $w / $n;
		$out = '<svg class="sc-trend" viewBox="0 0 ' . $w . ' ' . ( $h + 18 ) . '" role="img" aria-label="' . esc_attr__( 'Share of answers mentioning you, by week', 'citedshelf' ) . '">';
		foreach ( $runs as $i => $r ) {
			$share = (int) $r['stats']['share'];
			$bh    = max( 2, $h * $share / 100 );
			$x     = $i * $bw + $bw * 0.15;
			$out  .= sprintf( '<rect x="%.1f" y="%.1f" width="%.1f" height="%.1f" rx="2"><title>%s: %d%%</title></rect>', $x, $h - $bh, $bw * 0.7, $bh, esc_html( wp_date( 'j M', $r['time'] ) ), $share );
			if ( $large || $i === $n - 1 || 0 === $i ) {
				$out .= sprintf( '<text x="%.1f" y="%d" text-anchor="middle">%s</text>', $x + $bw * 0.35, $h + 14, esc_html( wp_date( 'j M', $r['time'] ) ) );
			}
		}
		return $out . '</svg>';
	}
}
