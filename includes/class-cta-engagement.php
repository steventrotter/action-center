<?php
/**
 * Engagement: the "I Did It" button, sharing, goals, and the admin report.
 *
 * Visitors stay anonymous. The plugin stores daily totals only - one row per
 * action, per day, per event type, holding a count - and never a row per visitor.
 * Events:
 *
 * - done:  a visitor pressed the "I Did It" button (self-reported completion).
 * - share: a visitor shared the action's link (native share sheet or copy link).
 * - visit: someone arrived through a shared link (the link carries ?via=share).
 * - build: a visitor opened a Guided action's submission form (since 1.3.0).
 *
 * Repeat presses are limited without storing anything about the visitor: the
 * browser remembers what it has marked done (localStorage), and the server keeps a
 * salted one-way hash of IP address plus browser in short-lived transients that
 * expire on their own. Neither is a guarantee against a determined script.
 *
 * @package Action_Center
 */

defined( 'ABSPATH' ) || exit;

class CTA_Engagement {

	/** Schema version of the engagement table. */
	const DB_VERSION = '1';

	/** A public count stays hidden until it reaches this number. */
	const MIN_PUBLIC_COUNT = 3;

	/** Most events one visitor hash may send in an hour, across all actions. */
	const HOURLY_CAP = 30;

	/** Event types the table accepts. */
	const EVENTS = [ 'done', 'share', 'visit', 'build' ];

	/**
	 * Where the "I Did It" block sits on an action page. On Guided actions only
	 * "top" moves it; otherwise it stays after the copied comment.
	 */
	const POSITIONS = [
		'top'         => 'Top of the page',
		'after_steps' => 'After Steps to Take',
		'end'         => 'End of the page',
	];

	/** Default placement when neither the site nor the action sets one. */
	const DEFAULT_POSITION = 'after_steps';

	/** Per-request cache of totals, keyed by post ID. */
	private static $totals_cache = [];

	public function __construct() {
		add_action( 'init', [ __CLASS__, 'maybe_install' ], 5 );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue_front' ] );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		add_action( 'save_post_cta', [ $this, 'save_meta_box' ] );
		add_action( 'admin_menu', [ $this, 'add_report_page' ] );
		add_action( 'admin_post_cta_engagement_csv', [ $this, 'download_csv' ] );
		add_filter( 'manage_cta_posts_columns', [ $this, 'add_list_column' ] );
		add_action( 'manage_cta_posts_custom_column', [ $this, 'render_list_column' ], 10, 2 );
	}

	/* ------------------------------------------------------------------ */
	/* Storage                                                             */
	/* ------------------------------------------------------------------ */

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'cta_engagement';
	}

	/**
	 * Create or upgrade the table. Runs on init rather than only on activation,
	 * because replacing the plugin by zip upload does not fire the activation hook.
	 */
	public static function maybe_install() {
		if ( self::DB_VERSION === get_option( 'cta_manager_engagement_db_version' ) ) {
			return;
		}
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$table} (
  cta_id bigint(20) unsigned NOT NULL,
  day date NOT NULL,
  event varchar(20) NOT NULL,
  count int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY  (cta_id,day,event),
  KEY day (day)
) {$charset};"
		);
		update_option( 'cta_manager_engagement_db_version', self::DB_VERSION, false );
		if ( ! get_option( 'cta_manager_engagement_started' ) ) {
			update_option( 'cta_manager_engagement_started', wp_date( 'Y-m-d' ), false );
		}
	}

	/**
	 * Add one to today's total for an action and event, in a single statement so two
	 * presses at the same moment cannot overwrite each other. "Today" is the site's
	 * own date, not UTC.
	 */
	public static function record( $post_id, $event ) {
		if ( ! in_array( $event, self::EVENTS, true ) ) {
			return false;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name built from $wpdb->prefix.
		$ok = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (cta_id, day, event, count) VALUES (%d, %s, %s, 1) ON DUPLICATE KEY UPDATE count = count + 1", (int) $post_id, wp_date( 'Y-m-d' ), $event ) );
		unset( self::$totals_cache[ (int) $post_id ] );
		return false !== $ok;
	}

	/**
	 * Lifetime totals for one action. Form opens ("build") also include the undated
	 * count kept in _cta_builds before dated tracking began in 1.6.0.
	 *
	 * @return array{done:int,share:int,visit:int,build:int,build_undated:int}
	 */
	public static function totals( $post_id ) {
		$post_id = (int) $post_id;
		if ( isset( self::$totals_cache[ $post_id ] ) ) {
			return self::$totals_cache[ $post_id ];
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name built from $wpdb->prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT event, SUM(count) AS total FROM {$table} WHERE cta_id = %d GROUP BY event", $post_id ), ARRAY_A );

		$out = [
			'done'          => 0,
			'share'         => 0,
			'visit'         => 0,
			'build'         => 0,
			'build_undated' => (int) get_post_meta( $post_id, '_cta_builds', true ),
		];
		foreach ( (array) $rows as $row ) {
			if ( isset( $out[ $row['event'] ] ) ) {
				$out[ $row['event'] ] = (int) $row['total'];
			}
		}
		$out['build'] += $out['build_undated'];

		self::$totals_cache[ $post_id ] = $out;
		return $out;
	}

	/* ------------------------------------------------------------------ */
	/* Settings resolution (site default, per-action override)             */
	/* ------------------------------------------------------------------ */

	private static function resolve_toggle( $post_id, $meta_key, $option ) {
		$mode = get_post_meta( $post_id, $meta_key, true );
		if ( 'on' === $mode ) {
			return true;
		}
		if ( 'off' === $mode ) {
			return false;
		}
		return (bool) get_option( $option, 1 );
	}

	public static function button_enabled( $post_id ) {
		return self::resolve_toggle( $post_id, '_cta_engage_button', 'cta_manager_engage_button' );
	}

	public static function count_shown( $post_id ) {
		return self::resolve_toggle( $post_id, '_cta_engage_show_count', 'cta_manager_engage_show_count' );
	}

	public static function default_label() {
		$label = trim( (string) get_option( 'cta_manager_engage_label', '' ) );
		return '' !== $label ? $label : 'I Did It';
	}

	public static function label( $post_id ) {
		$label = trim( (string) get_post_meta( $post_id, '_cta_engage_label', true ) );
		return '' !== $label ? $label : self::default_label();
	}

	public static function goal( $post_id ) {
		return (int) get_post_meta( $post_id, '_cta_comment_goal', true );
	}

	/** The site-wide placement setting, validated. */
	public static function default_position() {
		$pos = (string) get_option( 'cta_manager_engage_position', self::DEFAULT_POSITION );
		return isset( self::POSITIONS[ $pos ] ) ? $pos : self::DEFAULT_POSITION;
	}

	/** Where the block goes on this action: its own override, else the site setting. */
	public static function position( $post_id ) {
		$pos = (string) get_post_meta( $post_id, '_cta_engage_position', true );
		return isset( self::POSITIONS[ $pos ] ) ? $pos : self::default_position();
	}

	/** Whether the block belongs at $spot ('top', 'after_steps' or 'end') on this action. */
	public static function placed_at( $post_id, $spot ) {
		return self::position( $post_id ) === $spot;
	}

	/**
	 * Whether an action is still open: published and not past its deadline or ended.
	 * Mirrors the expiry test on the detail page.
	 */
	public static function is_open( $post_id ) {
		if ( 'publish' !== get_post_status( $post_id ) ) {
			return false;
		}
		$ongoing = (bool) get_post_meta( $post_id, '_cta_ongoing', true );
		if ( $ongoing ) {
			return ! (bool) get_post_meta( $post_id, '_cta_ended', true );
		}
		$end = get_post_meta( $post_id, '_cta_end', true );
		if ( ! $end ) {
			return true;
		}
		// Both sides in site-local time, matching cta_manager_single_cta_content().
		return current_time( 'timestamp' ) <= strtotime( $end ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
	}

	/**
	 * What the public may see: the completion count only when the count is switched
	 * on and has reached MIN_PUBLIC_COUNT, and the goal only when the count is on.
	 *
	 * @return array{count:int|null,goal:int}
	 */
	public static function public_counts( $post_id ) {
		if ( ! self::count_shown( $post_id ) ) {
			return [
				'count' => null,
				'goal'  => 0,
			];
		}
		$done = self::totals( $post_id )['done'];
		return [
			'count' => $done >= self::MIN_PUBLIC_COUNT ? $done : null,
			'goal'  => self::goal( $post_id ),
		];
	}

	/* ------------------------------------------------------------------ */
	/* Abuse limits                                                        */
	/* ------------------------------------------------------------------ */

	/**
	 * Salted one-way hash of IP address plus browser. Used only as a transient key
	 * for rate limiting, never stored anywhere else.
	 */
	private static function visitor_hash() {
		// Behind a caching proxy or CDN, REMOTE_ADDR can be the proxy's address for
		// every visitor, which would make strangers share one limit. Prefer the
		// visitor address the proxy forwards. These headers can be forged, but
		// forging one only evades a limit, which changing the browser string already
		// does; this hash exists to stop casual repeat presses, not determined abuse.
		$ip = '';
		foreach ( [ 'HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR', 'REMOTE_ADDR' ] as $header ) {
			if ( ! empty( $_SERVER[ $header ] ) ) {
				$parts = explode( ',', sanitize_text_field( wp_unslash( $_SERVER[ $header ] ) ) );
				$ip    = trim( $parts[0] );
				if ( '' !== $ip ) {
					break;
				}
			}
		}
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return wp_hash( $ip . '|' . $ua, 'nonce' );
	}

	/**
	 * Decide whether this event from this visitor should count, and if so note it.
	 * One completion per action per visitor hash per day, one share per hour, one
	 * share-link visit per day, one form open per hour, and at most HOURLY_CAP
	 * events of any kind per hour.
	 */
	public static function allow( $post_id, $event ) {
		$windows = [
			'done'  => DAY_IN_SECONDS,
			'visit' => DAY_IN_SECONDS,
			'share' => HOUR_IN_SECONDS,
			'build' => HOUR_IN_SECONDS,
		];
		$windows = (array) apply_filters( 'cta_manager_engagement_windows', $windows );
		$hash    = self::visitor_hash();

		$seen_key = 'fac_seen_' . md5( $hash . '|' . (int) $post_id . '|' . $event );
		if ( false !== get_transient( $seen_key ) ) {
			return false;
		}

		$rate_key = 'fac_rate_' . md5( $hash );
		$rate     = get_transient( $rate_key );
		$now      = time();
		if ( ! is_array( $rate ) || ( $now - (int) $rate[1] ) >= HOUR_IN_SECONDS ) {
			$rate = [ 0, $now ];
		}
		$cap = (int) apply_filters( 'cta_manager_engagement_hourly_cap', self::HOURLY_CAP );
		if ( (int) $rate[0] >= $cap ) {
			return false;
		}
		$rate[0] = (int) $rate[0] + 1;
		set_transient( $rate_key, $rate, max( 1, HOUR_IN_SECONDS - ( $now - (int) $rate[1] ) ) );
		set_transient( $seen_key, 1, isset( $windows[ $event ] ) ? (int) $windows[ $event ] : HOUR_IN_SECONDS );
		return true;
	}

	/* ------------------------------------------------------------------ */
	/* REST: public counts                                                 */
	/* ------------------------------------------------------------------ */

	public function register_routes() {
		register_rest_route(
			'action-center/v1',
			'/engagement/(?P<id>\d+)',
			[
				'methods'             => 'GET',
				'permission_callback' => '__return_true',
				'callback'            => [ $this, 'rest_counts' ],
				'args'                => [
					'id' => [
						'required'          => true,
						'type'              => 'integer',
						'sanitize_callback' => 'absint',
					],
				],
			]
		);
	}

	/**
	 * Current public count for one action. Fetched by the page on load, because the
	 * page itself may be served from a page cache and its numbers would go stale.
	 */
	public function rest_counts( WP_REST_Request $request ) {
		$id   = (int) $request->get_param( 'id' );
		$post = get_post( $id );
		if ( ! $post || 'cta' !== $post->post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'cta_not_found', 'Action not found.', [ 'status' => 404 ] );
		}
		$response = rest_ensure_response( self::public_counts( $id ) );
		$response->header( 'Cache-Control', 'no-store, max-age=0' );
		return $response;
	}

	/* ------------------------------------------------------------------ */
	/* Front end                                                           */
	/* ------------------------------------------------------------------ */

	/** Whether the button block belongs on this action's page right now. */
	public static function shows_on( $post_id ) {
		return self::button_enabled( $post_id ) && self::is_open( $post_id );
	}

	/** The share link: the action's permalink tagged so arrivals can be counted. */
	public static function share_url( $post_id ) {
		return add_query_arg( 'via', 'share', get_permalink( $post_id ) );
	}

	public function enqueue_front() {
		if ( ! is_singular( 'cta' ) ) {
			return;
		}
		$post_id = get_queried_object_id();
		if ( ! $post_id ) {
			return;
		}
		wp_enqueue_script(
			'cta-engagement',
			plugin_dir_url( __FILE__ ) . '../assets/engagement.js',
			[],
			CTA_MANAGER_VERSION,
			true
		);
		wp_localize_script(
			'cta-engagement',
			'CTA_ENGAGE',
			[
				'id'        => (int) $post_id,
				'trackUrl'  => esc_url_raw( rest_url( 'action-center/v1/track' ) ),
				'countUrl'  => esc_url_raw( rest_url( 'action-center/v1/engagement/' . (int) $post_id ) ),
				'shareUrl'  => esc_url_raw( self::share_url( $post_id ) ),
				'title'     => html_entity_decode( get_the_title( $post_id ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'countGoal'    => '%1$s people have taken this action. Help us reach %2$s.',
				'countGoalMet' => '%1$s people have taken this action, passing our goal of %2$s.',
				'countOnly'    => '%s people have taken this action.',
				'copied'    => 'Link copied. Paste it into a message to a friend.',
				'shared'    => 'Thank you for sharing.',
				'copyFail'  => 'Copy this link to share it:',
			]
		);
	}

	/**
	 * The button block: progress, the "I Did It" button, and the thank-you with
	 * Share. Hidden until engagement.js runs, so a visitor without JavaScript never
	 * sees a button that cannot work.
	 *
	 * @return string HTML.
	 */
	public static function render_block( $post_id ) {
		if ( ! self::shows_on( $post_id ) ) {
			return '';
		}
		$heading_id = 'cta-engage-title-' . (int) $post_id;

		$html  = '<section class="cta-section cta-engage" data-cta-id="' . esc_attr( $post_id ) . '" aria-labelledby="' . esc_attr( $heading_id ) . '" hidden>';
		$html .= '<h2 class="cta-section__title cta-section__title--spaced" id="' . esc_attr( $heading_id ) . '">Did You Take This Action?</h2>';
		$html .= '<div class="cta-card cta-engage__card">';
		$html .= '<div class="cta-engage__progress" hidden>';
		$html .= '<p class="cta-engage__count"></p>';
		$html .= '<div class="cta-engage__bar" aria-hidden="true" hidden><span class="cta-engage__fill"></span></div>';
		$html .= '</div>';
		$html .= '<p class="cta-engage__ask">Let us know, and help us show how many people are acting together.</p>';
		$html .= '<p><button type="button" class="cta-btn cta-engage__done">' . esc_html( self::label( $post_id ) ) . '</button></p>';
		$html .= '<div class="cta-engage__thanks" hidden>';
		$html .= '<p class="cta-engage__thanks-text" tabindex="-1">Thank you for taking action. Ask a friend to do it too.</p>';
		$html .= '<p><button type="button" class="cta-btn cta-engage__share">Share This Action</button></p>';
		$html .= '<p class="cta-engage__fallback" hidden><label><span class="cta-engage__fallback-label"></span> <input type="text" class="cta-engage__fallback-input" readonly value="' . esc_attr( self::share_url( $post_id ) ) . '"></label></p>';
		$html .= '</div>';
		$html .= '<p class="cta-engage__status" role="status" aria-live="polite"></p>';
		$html .= '</div>';
		$html .= '</section>';
		return $html;
	}

	/**
	 * What goes at the top of an action page: the whole block when it is placed
	 * at the top, otherwise a progress strip when the action has a goal and a
	 * public count, so the goal is the first thing a visitor sees. The strip
	 * stays hidden until the count is public (MIN_PUBLIC_COUNT).
	 */
	public static function render_top( $post_id ) {
		if ( ! self::shows_on( $post_id ) ) {
			return '';
		}
		if ( self::placed_at( $post_id, 'top' ) ) {
			return self::render_block( $post_id );
		}
		if ( self::goal( $post_id ) <= 0 || ! self::count_shown( $post_id ) ) {
			return '';
		}
		$html  = '<div class="cta-engage-strip" data-cta-id="' . esc_attr( $post_id ) . '" hidden>';
		$html .= '<div class="cta-engage__progress" hidden>';
		$html .= '<p class="cta-engage__count"></p>';
		$html .= '<div class="cta-engage__bar" aria-hidden="true" hidden><span class="cta-engage__fill"></span></div>';
		$html .= '</div>';
		$html .= '<p class="cta-engage-strip__jump"><a href="#cta-engage-title-' . esc_attr( $post_id ) . '">Already took action? Let us know</a></p>';
		$html .= '</div>';
		return $html;
	}

	/* ------------------------------------------------------------------ */
	/* Admin: per-action box                                               */
	/* ------------------------------------------------------------------ */

	public function add_meta_box() {
		add_meta_box( 'cta_engagement', 'Engagement', [ $this, 'render_meta_box' ], 'cta', 'side', 'default' );
	}

	/**
	 * A count with its noun in the right number, such as "1 share" or "4 shares".
	 */
	private static function tally( $n, $one, $many ) {
		$n = (int) $n;
		return number_format_i18n( $n ) . ' ' . ( 1 === $n ? $one : $many );
	}

	public function render_meta_box( $post ) {
		wp_nonce_field( 'cta_engagement_save', 'cta_engagement_nonce' );
		$button = get_post_meta( $post->ID, '_cta_engage_button', true );
		$count  = get_post_meta( $post->ID, '_cta_engage_show_count', true );
		$label  = get_post_meta( $post->ID, '_cta_engage_label', true );
		$goal   = self::goal( $post->ID );
		$totals = self::totals( $post->ID );
		$opts   = [
			'default' => 'Use site default',
			'on'      => 'Show',
			'off'     => 'Hide',
		];

		echo '<p><label for="cta_engage_button">"I Did It" button</label><br><select name="cta_engage_button" id="cta_engage_button">';
		foreach ( $opts as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( in_array( $button, [ 'on', 'off' ], true ) ? $button : 'default', $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';

		$position = get_post_meta( $post->ID, '_cta_engage_position', true );
		$position = isset( self::POSITIONS[ $position ] ) ? $position : 'default';
		echo '<p><label for="cta_engage_position">Placement</label><br><select name="cta_engage_position" id="cta_engage_position">';
		echo '<option value="default"' . selected( $position, 'default', false ) . '>' . esc_html( 'Use site default (' . self::POSITIONS[ self::default_position() ] . ')' ) . '</option>';
		foreach ( self::POSITIONS as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $position, $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';

		echo '<p><label for="cta_engage_label">Button text</label><br><input type="text" name="cta_engage_label" id="cta_engage_label" value="' . esc_attr( $label ) . '" placeholder="' . esc_attr( self::default_label() ) . '" style="width:100%;"></p>';

		echo '<p><label for="cta_engage_show_count">Public count</label><br><select name="cta_engage_show_count" id="cta_engage_show_count">';
		foreach ( $opts as $value => $text ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( in_array( $count, [ 'on', 'off' ], true ) ? $count : 'default', $value, false ) . '>' . esc_html( $text ) . '</option>';
		}
		echo '</select></p>';

		echo '<p><label for="cta_comment_goal_engage">Goal (optional)</label><br><input type="number" min="0" name="cta_engage_goal" id="cta_comment_goal_engage" value="' . esc_attr( $goal ? $goal : '' ) . '" placeholder="100" style="width:100%;"></p>';
		echo '<p class="description">With a goal, the top of the page shows "37 people have taken this action. Help us reach 100." and a bar, wherever the button sits. The count stays hidden until ' . esc_html( self::MIN_PUBLIC_COUNT ) . ' people have pressed the button.</p>';

		echo '<p><strong>So far</strong><br>';
		echo esc_html( self::tally( $totals['done'], 'completion', 'completions' ) ) . '<br>';
		echo esc_html( self::tally( $totals['share'], 'share', 'shares' ) ) . '<br>';
		echo esc_html( self::tally( $totals['visit'], 'visit from shared links', 'visits from shared links' ) );
		if ( 'guided' === get_post_meta( $post->ID, '_cta_format', true ) || $totals['build'] > 0 ) {
			echo '<br>' . esc_html( self::tally( $totals['build'], 'comment form open', 'comment form opens' ) );
		}
		echo '</p>';
		echo '<p><a href="' . esc_url( admin_url( 'edit.php?post_type=cta&page=cta-engagement' ) ) . '">Engagement report</a></p>';
	}

	public function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['cta_engagement_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cta_engagement_nonce'] ) ), 'cta_engagement_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		foreach ( [ 'cta_engage_button' => '_cta_engage_button', 'cta_engage_show_count' => '_cta_engage_show_count' ] as $field => $key ) {
			$value = isset( $_POST[ $field ] ) ? sanitize_key( wp_unslash( $_POST[ $field ] ) ) : 'default';
			update_post_meta( $post_id, $key, in_array( $value, [ 'on', 'off' ], true ) ? $value : 'default' );
		}
		$position = isset( $_POST['cta_engage_position'] ) ? sanitize_key( wp_unslash( $_POST['cta_engage_position'] ) ) : 'default';
		update_post_meta( $post_id, '_cta_engage_position', isset( self::POSITIONS[ $position ] ) ? $position : 'default' );
		$label = isset( $_POST['cta_engage_label'] ) ? sanitize_text_field( wp_unslash( $_POST['cta_engage_label'] ) ) : '';
		update_post_meta( $post_id, '_cta_engage_label', $label );
		if ( isset( $_POST['cta_engage_goal'] ) ) {
			update_post_meta( $post_id, '_cta_comment_goal', absint( wp_unslash( $_POST['cta_engage_goal'] ) ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Admin: list column                                                  */
	/* ------------------------------------------------------------------ */

	public function add_list_column( $columns ) {
		$columns['cta_done'] = 'Completions';
		return $columns;
	}

	public function render_list_column( $column, $post_id ) {
		if ( 'cta_done' === $column ) {
			echo esc_html( number_format_i18n( self::totals( $post_id )['done'] ) );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Admin: report and CSV                                               */
	/* ------------------------------------------------------------------ */

	public function add_report_page() {
		add_submenu_page( 'edit.php?post_type=cta', 'Engagement', 'Engagement', 'edit_posts', 'cta-engagement', [ $this, 'render_report_page' ] );
	}

	private static function valid_date( $value ) {
		if ( ! is_string( $value ) || ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m ) ) {
			return false;
		}
		return checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}

	/**
	 * The requested date range, defaulting to the last 30 days in site time.
	 *
	 * @return array{0:string,1:string}
	 */
	private static function requested_range() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report filters.
		$from = isset( $_GET['from'] ) ? sanitize_text_field( wp_unslash( $_GET['from'] ) ) : '';
		$to   = isset( $_GET['to'] ) ? sanitize_text_field( wp_unslash( $_GET['to'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$today = wp_date( 'Y-m-d' );
		if ( ! self::valid_date( $to ) ) {
			$to = $today;
		}
		if ( ! self::valid_date( $from ) ) {
			$from = wp_date( 'Y-m-d', strtotime( '-29 days' ) );
		}
		if ( $from > $to ) {
			list( $from, $to ) = [ $to, $from ];
		}
		return [ $from, $to ];
	}

	/**
	 * Totals per action for a date range.
	 *
	 * @return array<int,array<string,int>> Keyed by post ID.
	 */
	public static function range_totals( $from, $to ) {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name built from $wpdb->prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT cta_id, event, SUM(count) AS total FROM {$table} WHERE day BETWEEN %s AND %s GROUP BY cta_id, event", $from, $to ), ARRAY_A );
		$out  = [];
		foreach ( (array) $rows as $row ) {
			$id = (int) $row['cta_id'];
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array_fill_keys( self::EVENTS, 0 );
			}
			if ( isset( $out[ $id ][ $row['event'] ] ) ) {
				$out[ $id ][ $row['event'] ] = (int) $row['total'];
			}
		}
		return $out;
	}

	public function render_report_page() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			return;
		}
		list( $from, $to ) = self::requested_range();
		$started = (string) get_option( 'cta_manager_engagement_started', '' );
		$data    = self::range_totals( $from, $to );
		uasort(
			$data,
			function ( $a, $b ) {
				return $b['done'] <=> $a['done'];
			}
		);

		$base    = admin_url( 'edit.php?post_type=cta&page=cta-engagement' );
		$today   = wp_date( 'Y-m-d' );
		$presets = [
			'Last 30 Days' => [ wp_date( 'Y-m-d', strtotime( '-29 days' ) ), $today ],
			'This Year'    => [ wp_date( 'Y' ) . '-01-01', $today ],
			'Last Year'    => [ ( (int) wp_date( 'Y' ) - 1 ) . '-01-01', ( (int) wp_date( 'Y' ) - 1 ) . '-12-31' ],
			'All Time'     => [ $started ? $started : '2000-01-01', $today ],
		];

		echo '<div class="wrap"><h1>Engagement</h1>';
		echo '<p>Counts of what visitors did on your actions. Every number is anonymous: the plugin stores daily totals only, never anything about a person.</p>';

		echo '<form method="get" style="margin:1em 0;">';
		echo '<input type="hidden" name="post_type" value="cta"><input type="hidden" name="page" value="cta-engagement">';
		echo '<label>From <input type="date" name="from" value="' . esc_attr( $from ) . '"></label> ';
		echo '<label>To <input type="date" name="to" value="' . esc_attr( $to ) . '"></label> ';
		echo '<button type="submit" class="button">Show</button>';
		echo '</form>';

		$links = [];
		foreach ( $presets as $name => $range ) {
			$links[] = '<a href="' . esc_url( add_query_arg( [ 'from' => $range[0], 'to' => $range[1] ], $base ) ) . '">' . esc_html( $name ) . '</a>';
		}
		echo '<p>' . wp_kses_post( implode( ' | ', $links ) ) . '</p>';

		$csv_url = wp_nonce_url(
			add_query_arg(
				[
					'action' => 'cta_engagement_csv',
					'from'   => $from,
					'to'     => $to,
				],
				admin_url( 'admin-post.php' )
			),
			'cta_engagement_csv'
		);

		echo '<h2>' . esc_html( wp_date( 'F j, Y', strtotime( $from . ' 12:00:00' ) ) . ' to ' . wp_date( 'F j, Y', strtotime( $to . ' 12:00:00' ) ) ) . '</h2>';
		echo '<p><a class="button button-primary" href="' . esc_url( $csv_url ) . '">Download CSV</a> <span class="description">One row per action per day, for a spreadsheet.</span></p>';

		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">Action</th><th scope="col">Completions</th><th scope="col">Shares</th><th scope="col">Visits From Shared Links</th><th scope="col">Comment Form Opens</th><th scope="col">Goal</th>';
		echo '</tr></thead><tbody>';

		$sum = array_fill_keys( self::EVENTS, 0 );
		if ( empty( $data ) ) {
			echo '<tr><td colspan="6">No activity in this date range.</td></tr>';
		}
		foreach ( $data as $id => $row ) {
			foreach ( self::EVENTS as $event ) {
				$sum[ $event ] += $row[ $event ];
			}
			$title = get_the_title( $id );
			$goal  = self::goal( $id );
			echo '<tr>';
			echo '<td><a href="' . esc_url( (string) get_edit_post_link( $id ) ) . '">' . esc_html( '' !== $title ? $title : '#' . $id ) . '</a></td>';
			echo '<td>' . esc_html( number_format_i18n( $row['done'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $row['share'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $row['visit'] ) ) . '</td>';
			echo '<td>' . esc_html( number_format_i18n( $row['build'] ) ) . '</td>';
			echo '<td>' . ( $goal ? esc_html( number_format_i18n( self::totals( $id )['done'] ) . ' of ' . number_format_i18n( $goal ) . ' (all time)' ) : '' ) . '</td>';
			echo '</tr>';
		}
		echo '</tbody><tfoot><tr><th scope="row">Total</th>';
		foreach ( [ 'done', 'share', 'visit', 'build' ] as $event ) {
			echo '<th>' . esc_html( number_format_i18n( $sum[ $event ] ) ) . '</th>';
		}
		echo '<th></th></tr></tfoot></table>';

		// Form opens counted before dated tracking began have no dates.
		$undated = get_posts(
			[
				'post_type'      => 'cta',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- admin report, small set.
					[
						'key'     => '_cta_builds',
						'value'   => 0,
						'compare' => '>',
						'type'    => 'NUMERIC',
					],
				],
			]
		);
		if ( $undated ) {
			echo '<h2>Counted Before Dated Tracking Began</h2>';
			echo '<p>These comment form opens were counted before ' . esc_html( $started ? wp_date( 'F j, Y', strtotime( $started . ' 12:00:00' ) ) : 'version 1.6.0' ) . ' and carry no dates, so they are not in the table above or the CSV.</p><ul>';
			foreach ( $undated as $id ) {
				echo '<li>' . esc_html( get_the_title( $id ) ) . ': ' . esc_html( self::tally( (int) get_post_meta( $id, '_cta_builds', true ), 'form open', 'form opens' ) ) . '</li>';
			}
			echo '</ul>';
		}

		echo '<h2>What These Numbers Mean</h2><ul style="list-style:disc;padding-left:1.5em;max-width:820px;">';
		echo '<li>Completions are self-reported: a visitor pressed the button to say they did the action. Nothing confirms they did it. Each browser counts once per action.</li>';
		echo '<li>They are not unique people. One person on a phone and a laptop counts twice, and private browsing starts fresh. People sharing one browser and network count once a day.</li>';
		echo '<li>Shares count presses of the Share button that ended in a share or a copied link. They do not show the link reached anyone; visits from shared links do.</li>';
		echo '<li>Comment form opens count clicks through to a Guided action\'s submission form, not submitted comments.</li>';
		echo '<li>Repeat presses are limited, but a determined script could still inflate a count. A sudden spike on one day is worth a look.</li>';
		echo '</ul>';
		echo '</div>';
	}

	/** Keep a spreadsheet from treating a title as a formula. */
	private static function csv_safe( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], [ '=', '+', '-', '@', "\t", "\r" ], true ) ) {
			$value = "'" . $value;
		}
		return $value;
	}

	public function download_csv() {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( 'You do not have permission to download this report.' );
		}
		check_admin_referer( 'cta_engagement_csv' );
		list( $from, $to ) = self::requested_range();

		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- custom table; name built from $wpdb->prefix.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT day, cta_id, event, count FROM {$table} WHERE day BETWEEN %s AND %s ORDER BY day ASC, cta_id ASC", $from, $to ), ARRAY_A );

		$grid = [];
		foreach ( (array) $rows as $row ) {
			$key = $row['day'] . '|' . $row['cta_id'];
			if ( ! isset( $grid[ $key ] ) ) {
				$grid[ $key ] = [
					'day' => $row['day'],
					'id'  => (int) $row['cta_id'],
				] + array_fill_keys( self::EVENTS, 0 );
			}
			if ( in_array( $row['event'], self::EVENTS, true ) ) {
				$grid[ $key ][ $row['event'] ] = (int) $row['count'];
			}
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="action-engagement-' . $from . '-to-' . $to . '.csv"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming a download.
		fputcsv( $out, [ 'Date', 'Action ID', 'Action', 'Completions', 'Shares', 'Visits From Shared Links', 'Comment Form Opens' ], ',', '"', '' );
		foreach ( $grid as $line ) {
			fputcsv(
				$out,
				[
					$line['day'],
					$line['id'],
					self::csv_safe( html_entity_decode( get_the_title( $line['id'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ),
					$line['done'],
					$line['share'],
					$line['visit'],
					$line['build'],
				],
				',',
				'"',
				''
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming a download.
		exit;
	}
}
