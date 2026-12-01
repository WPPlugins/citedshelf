<?php
/**
 * Weekly automatic scan, visibility check and summary email.
 *
 * @package CitedShelf
 */

defined( 'ABSPATH' ) || exit;

/**
 * Scheduler.
 */
class CitedShelf_Cron {

	const HOOK = 'citedshelf_weekly';

	/**
	 * Wire hooks.
	 */
	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( CitedShelf_Visibility::BATCH_HOOK, array( __CLASS__, 'continue_run' ) );
		if ( ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}

	/**
	 * Activation.
	 */
	public static function activate() {
		self::schedule();
		add_option( 'citedshelf_welcome', 1, '', false );
	}

	/**
	 * Deactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( CitedShelf_Visibility::BATCH_HOOK );
	}

	/**
	 * Schedule next Monday morning in the site's timezone, then weekly.
	 */
	private static function schedule() {
		try {
			$next = new DateTime( 'next monday 07:00', wp_timezone() );
			$ts   = $next->getTimestamp();
		} catch ( Exception $e ) {
			$ts = time() + DAY_IN_SECONDS;
		}
		wp_schedule_event( $ts, 'weekly', self::HOOK );
	}

	/**
	 * The weekly job.
	 */
	public static function run() {
		CitedShelf_Scanner::scan_all();
		CitedShelf_Visibility::run_all();
		if ( CitedShelf_Visibility::in_progress() ) {
			return; // The email is sent when the last job finishes.
		}
		self::maybe_email( null );
	}

	/**
	 * Process the next job of the weekly visibility check (one AI request).
	 */
	public static function continue_run() {
		$run = CitedShelf_Visibility::run_batch();
		if ( $run ) {
			self::maybe_email( $run );
		}
	}

	/**
	 * Send the weekly summary if the owner wants it.
	 *
	 * @param array|null $run Latest visibility run.
	 */
	private static function maybe_email( $run ) {
		if ( CitedShelf_Settings::get( 'weekly_email' ) ) {
			self::email( $run );
		}
	}

	/**
	 * Send the weekly summary.
	 *
	 * @param array|null $run Latest visibility run.
	 */
	public static function email( $run ) {
		$to = sanitize_email( (string) CitedShelf_Settings::get( 'email_to' ) );
		if ( ! is_email( $to ) ) {
			return;
		}
		$summary = get_option( CitedShelf_Scanner::SUMMARY, array() );
		$runs    = CitedShelf_Visibility::runs();
		$prev    = ( $run && isset( $runs[1] ) ) ? $runs[1]['stats'] : null;
		$lines   = array();

		$lines[] = sprintf(
			/* translators: %s: store name. */
			__( 'Your weekly CitedShelf report for %s', 'citedshelf' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$lines[] = '';
		if ( ! empty( $summary ) ) {
			$lines[] = sprintf(
				/* translators: 1: score, 2: products. */
				__( 'AI shopping readiness: %1$d/100 across %2$d products.', 'citedshelf' ),
				(int) $summary['overall'],
				(int) $summary['products']
			);
		}
		if ( $run ) {
			$s       = $run['stats'];
			$lines[] = sprintf(
				/* translators: 1: answers mentioning the store, 2: answers checked, 3: percent. */
				__( 'AI assistants mentioned you in %1$d of %2$d answers (%3$d%%).', 'citedshelf' ),
				$s['hits'],
				$s['asked'],
				$s['share']
			);
			if ( $prev ) {
				$diff    = $s['share'] - $prev['share'];
				$lines[] = sprintf(
					/* translators: %s: signed change in percentage points. */
					__( 'Change since last week: %s points.', 'citedshelf' ),
					( $diff > 0 ? '+' : '' ) . $diff
				);
			}
			if ( ! empty( $s['competitors'] ) ) {
				$lines[] = '';
				$lines[] = __( 'Sites the assistants cited most instead of you:', 'citedshelf' );
				foreach ( array_slice( $s['competitors'], 0, 5, true ) as $domain => $count ) {
					$lines[] = sprintf( '- %s (%d)', $domain, $count );
				}
			}
		}
		if ( ! empty( $summary['top_issues'] ) ) {
			$lines[] = '';
			$lines[] = __( 'Fix these first:', 'citedshelf' );
			foreach ( array_slice( $summary['top_issues'], 0, 3, true ) as $i ) {
				/* translators: 1: issue, 2: number of products. */
				$lines[] = sprintf( __( '- %1$s (%2$d products)', 'citedshelf' ), $i['message'], $i['count'] );
			}
		}
		$lines[] = '';
		$lines[] = __( 'Open your dashboard:', 'citedshelf' ) . ' ' . admin_url( 'admin.php?page=citedshelf' );
		$lines[] = '';
		$lines[] = __( 'Turn this email off under CitedShelf → Settings.', 'citedshelf' );

		wp_mail(
			$to,
			/* translators: %s: store name. */
			sprintf( __( 'Weekly AI shopping report: %s', 'citedshelf' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
			implode( "\n", $lines )
		);
	}
}
