<?php
/**
 * Action bar: a slim strip at the top of the site that rotates through open
 * actions. Clicking it opens a drawer of action cards; a link at the right
 * goes to the Action Center.
 *
 * Off by default. Turn it on under CTAs > Settings.
 *
 * Markup is rendered on the server (so it works without the REST feed and is
 * not hit by REST caching); assets/cta-bar.js only rotates, opens the drawer,
 * and hides any action whose deadline passes while a cached page is still being served.
 *
 * @package Calls_To_Action_Manager
 */

defined( 'ABSPATH' ) || exit;

class CTA_Bar {

	const DEFAULT_BG       = '#0b3d2e';
	const DEFAULT_TEXT     = '#ffffff';
	const DEFAULT_ACCENT   = '#006850';
	const DEFAULT_HIGHLIGHT = '#f4b942';
	const DEFAULT_INTERVAL = 6;
	const DEFAULT_CARDS    = 3;
	const MAX_ITEMS        = 12;

	/**
	 * Items built for this request (null until first built).
	 *
	 * @var array|null
	 */
	private static $items = null;

	public function __construct() {
		// Featuring an action works whether or not the bar is on yet.
		add_action( 'init', [ $this, 'register_meta' ] );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_box' ] );
		add_action( 'save_post_cta', [ $this, 'save_meta_box' ] );

		if ( ! self::enabled() ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'wp_body_open', [ $this, 'render' ], 5 );
	}

	/**
	 * Expose _cta_featured to REST, like the other CTA meta, so it can be set
	 * through the REST API and the MCP connector as well as the editor.
	 */
	public function register_meta() {
		register_post_meta(
			'cta',
			'_cta_featured',
			[
				'type'              => 'integer',
				'single'            => true,
				'default'           => 0,
				'show_in_rest'      => true,
				'sanitize_callback' => 'absint',
				'auth_callback'     => static function () {
					return current_user_can( 'edit_posts' );
				},
			]
		);
	}

	public function add_meta_box() {
		add_meta_box( 'cta_bar', 'Action bar', [ $this, 'render_meta_box' ], 'cta', 'side', 'default' );
	}

	public function render_meta_box( $post ) {
		wp_nonce_field( 'cta_bar_save', 'cta_bar_nonce' );
		$featured = (int) get_post_meta( $post->ID, '_cta_featured', true );
		echo '<p><label for="cta_featured"><input type="checkbox" name="cta_featured" id="cta_featured" value="1"' . checked( $featured, 1, false ) . ' /> Feature in the action bar</label></p>';
		echo '<p class="description">Featured actions come first in the bar and its drawer for as long as they are open. Use it for the few that are most urgent.</p>';
	}

	public function save_meta_box( $post_id ) {
		if ( ! isset( $_POST['cta_bar_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['cta_bar_nonce'] ) ), 'cta_bar_save' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		update_post_meta( $post_id, '_cta_featured', empty( $_POST['cta_featured'] ) ? 0 : 1 );
	}

	/**
	 * Whether the bar is turned on in settings.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) get_option( 'cta_manager_bar_enabled', 0 );
	}

	public static function color( $name ) {
		$defaults = [
			'bg'     => self::DEFAULT_BG,
			'text'   => self::DEFAULT_TEXT,
			'accent' => self::DEFAULT_ACCENT,
			'highlight' => self::DEFAULT_HIGHLIGHT,
		];
		$value = sanitize_hex_color( (string) get_option( 'cta_manager_bar_' . $name, '' ) );
		return $value ? $value : $defaults[ $name ];
	}

	public static function interval() {
		return min( 30, max( 3, (int) get_option( 'cta_manager_bar_interval', self::DEFAULT_INTERVAL ) ) );
	}

	public static function cards() {
		return min( 6, max( 1, (int) get_option( 'cta_manager_bar_cards', self::DEFAULT_CARDS ) ) );
	}

	/**
	 * Relative luminance of a #rrggbb color (WCAG 2.x).
	 *
	 * @param string $hex Color.
	 * @return float
	 */
	public static function luminance( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		$channels = [];
		foreach ( [ 0, 2, 4 ] as $start ) {
			$c          = hexdec( substr( $hex, $start, 2 ) ) / 255;
			$channels[] = ( $c <= 0.03928 ) ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
		}
		return 0.2126 * $channels[0] + 0.7152 * $channels[1] + 0.0722 * $channels[2];
	}

	/**
	 * WCAG contrast ratio between two colors.
	 *
	 * @param string $a Color.
	 * @param string $b Color.
	 * @return float
	 */
	public static function contrast( $a, $b ) {
		$la = self::luminance( $a );
		$lb = self::luminance( $b );
		return ( max( $la, $lb ) + 0.05 ) / ( min( $la, $lb ) + 0.05 );
	}

	/**
	 * Black or white, whichever reads better on the given background.
	 *
	 * @param string $bg Background color.
	 * @return string
	 */
	public static function readable_on( $bg ) {
		return self::contrast( $bg, '#ffffff' ) >= self::contrast( $bg, '#111111' ) ? '#ffffff' : '#111111';
	}

	/**
	 * Open actions, soonest deadline first, then ongoing ones, newest first.
	 *
	 * @return array[] Each: id, title, summary, url, end (unix, 0 if none), when, button.
	 */
	public static function items() {
		if ( null !== self::$items ) {
			return self::$items;
		}

		$items = [];

		// Featured actions first: open ones only, soonest deadline first, then ongoing.
		$featured_ids = [];
		$featured     = new WP_Query(
			[
				'post_type'      => 'cta',
				'post_status'    => 'publish',
				'posts_per_page' => self::MAX_ITEMS,
				'no_found_rows'  => true,
				'meta_key'       => '_cta_featured', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		$with_end = [];
		$no_end   = [];
		foreach ( $featured->posts as $post ) {
			if ( ! self::is_open( $post->ID ) ) {
				continue;
			}
			$item = self::build( $post, (bool) get_post_meta( $post->ID, '_cta_ongoing', true ) );
			if ( $item['end'] > 0 ) {
				$with_end[] = $item;
			} else {
				$no_end[] = $item;
			}
		}
		usort(
			$with_end,
			static function ( $x, $y ) {
				return $x['end'] <=> $y['end'];
			}
		);
		foreach ( array_merge( $with_end, $no_end ) as $item ) {
			$items[]        = $item;
			$featured_ids[] = $item['id'];
		}

		$not_ended = [
			'relation' => 'OR',
			[
				'key'     => '_cta_ended',
				'compare' => 'NOT EXISTS',
			],
			[
				'key'     => '_cta_ended',
				'value'   => '1',
				'compare' => '!=',
			],
		];

		if ( count( $items ) < self::MAX_ITEMS ) {
			$deadline = new WP_Query(
				[
					'post_type'      => 'cta',
					'post_status'    => 'publish',
					'posts_per_page' => self::MAX_ITEMS - count( $items ),
					'orderby'        => 'meta_value',
					'order'          => 'ASC',
					'meta_key'       => '_cta_end', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'no_found_rows'  => true,
					'post__not_in'   => $featured_ids,
					'meta_query'     => [
						'relation' => 'AND',
						[
							'key'     => '_cta_end',
							'value'   => current_time( 'mysql' ),
							'compare' => '>=',
							'type'    => 'DATETIME',
						],
						$not_ended,
					],
				]
			);
			foreach ( $deadline->posts as $post ) {
				$items[] = self::build( $post, false );
			}
		}

		if ( count( $items ) < self::MAX_ITEMS ) {
			$ongoing_ids = array_merge( $featured_ids, wp_list_pluck( $items, 'id' ) );
			$ongoing     = new WP_Query(
				[
					'post_type'      => 'cta',
					'post_status'    => 'publish',
					'posts_per_page' => self::MAX_ITEMS - count( $items ),
					'orderby'        => 'date',
					'order'          => 'DESC',
					'no_found_rows'  => true,
					'post__not_in'   => $ongoing_ids,
					'meta_query'     => [
						'relation' => 'AND',
						[
							'key'   => '_cta_ongoing',
							'value' => '1',
						],
						$not_ended,
					],
				]
			);
			foreach ( $ongoing->posts as $post ) {
				$items[] = self::build( $post, true );
			}
		}

		/**
		 * Filter the actions shown in the action bar.
		 *
		 * @param array[] $items Items, in display order.
		 */
		self::$items = apply_filters( 'cta_manager_bar_items', $items );
		return self::$items;
	}

	/**
	 * Whether a CTA is open: not marked ended, and either ongoing or with a deadline still ahead.
	 *
	 * @param int $post_id CTA ID.
	 * @return bool
	 */
	private static function is_open( $post_id ) {
		if ( (int) get_post_meta( $post_id, '_cta_ended', true ) ) {
			return false;
		}
		if ( (int) get_post_meta( $post_id, '_cta_ongoing', true ) ) {
			return true;
		}
		$end = (string) get_post_meta( $post_id, '_cta_end', true );
		if ( '' === $end ) {
			return false;
		}
		try {
			$deadline = new DateTimeImmutable( str_replace( 'T', ' ', $end ), wp_timezone() );
		} catch ( Exception $e ) {
			return false;
		}
		return $deadline->getTimestamp() >= time();
	}

	private static function build( WP_Post $post, $ongoing ) {
		$end_raw = (string) get_post_meta( $post->ID, '_cta_end', true );
		$end     = 0;
		$when    = __( 'Ongoing', 'action-center' );
		if ( ! $ongoing && $end_raw ) {
			try {
				$deadline = new DateTimeImmutable( str_replace( 'T', ' ', $end_raw ), wp_timezone() );
				$end      = $deadline->getTimestamp();
				/* translators: %s: deadline date such as Dec 31 */
				$when = sprintf( __( 'Closes %s', 'action-center' ), wp_date( 'M j', $end ) );
			} catch ( Exception $e ) {
				$end = 0;
			}
		}
		$button = (string) get_post_meta( $post->ID, '_cta_button_text', true );
		return [
			'id'      => $post->ID,
			'title'   => wp_strip_all_tags( get_the_title( $post ) ),
			'summary' => wp_trim_words( wp_strip_all_tags( (string) get_post_meta( $post->ID, '_cta_summary', true ) ), 24, '...' ),
			'url'     => get_permalink( $post ),
			'end'     => $end,
			'when'    => $when,
			'button'  => '' !== $button ? $button : __( 'Take action', 'action-center' ),
		];
	}

	public function enqueue() {
		if ( ! $this->should_show() ) {
			return;
		}
		$base = plugin_dir_url( __DIR__ ) . 'assets/';
		$dir  = plugin_dir_path( __DIR__ ) . 'assets/';
		// The file's own modified time goes in the version, so a changed file is never served stale
		// from a browser or CDN cache without the plugin version having to change.
		$css_ver = CTA_MANAGER_VERSION . '.' . (int) @filemtime( $dir . 'cta-bar.css' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$js_ver  = CTA_MANAGER_VERSION . '.' . (int) @filemtime( $dir . 'cta-bar.js' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		wp_enqueue_style( 'cta-bar', $base . 'cta-bar.css', [], $css_ver );
		wp_enqueue_script( 'cta-bar', $base . 'cta-bar.js', [], $js_ver, true );
	}

	private function should_show() {
		$show = ! is_admin() && ! is_feed() && ! is_customize_preview() && ! empty( self::items() );
		/**
		 * Filter whether the action bar appears on this request.
		 *
		 * @param bool $show Whether to show it.
		 */
		return (bool) apply_filters( 'cta_manager_bar_show', $show );
	}

	public function render() {
		if ( ! $this->should_show() ) {
			return;
		}

		$items   = self::items();
		$bg      = self::color( 'bg' );
		$text    = self::color( 'text' );
		$accent  = self::color( 'accent' );
		$hl      = self::color( 'highlight' );
		$on_acc  = self::readable_on( $accent );
		$center  = cta_manager_action_center_url();
		$cards   = array_slice( $items, 0, self::cards() );
		$style   = sprintf( '--cta-bar-bg:%s;--cta-bar-text:%s;--cta-bar-accent:%s;--cta-bar-on-accent:%s;--cta-bar-hl:%s;--cta-bar-on-hl:%s;', $bg, $text, $accent, $on_acc, $hl, self::readable_on( $hl ) );
		$chevron = '<span class="cta-bar__chev" aria-hidden="true"><svg width="10" height="10" viewBox="0 0 12 12" focusable="false"><path d="M2 4l4 4 4-4" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg></span>';
		$arrow   = '<svg width="12" height="12" viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M3 9l6-6M4 3h5v5" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>';

		echo '<div class="cta-bar" id="cta-bar" data-interval="' . esc_attr( self::interval() * 1000 ) . '" style="' . esc_attr( $style ) . '" role="region" aria-label="' . esc_attr__( 'Current actions', 'action-center' ) . '">';
		echo '<div class="cta-bar__row">';

		echo '<button type="button" class="cta-bar__toggle" id="cta-bar-toggle" aria-expanded="false" aria-controls="cta-bar-drawer">';
		echo '<span class="cta-bar__label">' . esc_html__( 'Take action', 'action-center' ) . '</span>';
		echo $chevron; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
		echo '<span class="cta-bar__ticker">';
		foreach ( $items as $i => $item ) {
			echo '<span class="cta-bar__item" data-end="' . esc_attr( $item['end'] ) . '"' . ( 0 === $i ? '' : ' hidden' ) . '>';
			echo '<span class="cta-bar__title">' . esc_html( $item['title'] ) . '</span>';
			echo '<span class="cta-bar__when">' . esc_html( $item['when'] ) . '</span>';
			echo '</span>';
		}
		echo '</span>';
		echo '</button>';

		echo '<button type="button" class="cta-bar__pause" aria-label="' . esc_attr__( 'Pause rotation', 'action-center' ) . '" data-pause="' . esc_attr__( 'Pause rotation', 'action-center' ) . '" data-play="' . esc_attr__( 'Play rotation', 'action-center' ) . '">';
		echo '<svg class="cta-bar__ico-pause" width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><rect x="3" y="2" width="3" height="10" fill="currentColor"/><rect x="8" y="2" width="3" height="10" fill="currentColor"/></svg>';
		echo '<svg class="cta-bar__ico-play" width="14" height="14" viewBox="0 0 14 14" aria-hidden="true" focusable="false"><path d="M4 2l8 5-8 5z" fill="currentColor"/></svg>';
		echo '</button>';
		echo '<a class="cta-bar__all" href="' . esc_url( $center ) . '">' . esc_html__( 'Action Center', 'action-center' ) . ' ' . $arrow . '</a>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static SVG.
		echo '</div>';

		echo '<div class="cta-bar__drawer" id="cta-bar-drawer" role="group" aria-label="' . esc_attr__( 'Open actions', 'action-center' ) . '" hidden>';
		echo '<button type="button" class="cta-bar__close" aria-label="' . esc_attr__( 'Close', 'action-center' ) . '"><span aria-hidden="true">&times;</span></button>';
		echo '<ul class="cta-bar__cards">';
		foreach ( $cards as $item ) {
			echo '<li class="cta-bar__card" data-end="' . esc_attr( $item['end'] ) . '">';
			echo '<h2 class="cta-bar__card-title"><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['title'] ) . '</a></h2>';
			if ( '' !== $item['summary'] ) {
				echo '<p class="cta-bar__card-text">' . esc_html( $item['summary'] ) . '</p>';
			}
			echo '<p class="cta-bar__card-when">' . esc_html( $item['when'] ) . '</p>';
			echo '<a class="cta-bar__card-btn" href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['button'] ) . '<span class="screen-reader-text">: ' . esc_html( $item['title'] ) . '</span></a>';
			echo '</li>';
		}
		echo '</ul>';
		echo '<p class="cta-bar__more"><a href="' . esc_url( $center ) . '">' . esc_html__( 'See every open action', 'action-center' ) . '</a></p>';
		echo '</div>';

		echo '</div>';
	}
}
