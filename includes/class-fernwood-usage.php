<?php
/**
 * Fernwood usage reporter, version 1.
 *
 * Opt-in, anonymous usage reports for Fernwood plugins. Nothing is sent until
 * a site administrator says yes, and saying no (or changing their mind later)
 * stops it and asks the server to delete what it holds for that site.
 *
 * Shared by the Fernwood plugins; every copy should match.
 * Several Fernwood plugins can ship a copy at once; the first one loaded is used,
 * and each plugin gets its own Reporter instance, option and schedule.
 *
 * @package Fernwood
 */

namespace Fernwood\Usage\V1;

defined( 'ABSPATH' ) || exit;

// Declared inside an if, so PHP creates the class only when this line runs. A bare class with an
// early return above it can be declared before the return runs (opcache does this on PHP 8.3), which
// fatals when another Fernwood plugin has already loaded its copy.
if ( ! class_exists( __NAMESPACE__ . '\Reporter', false ) ) {

	/**
	 * One Reporter per plugin.
	 */
	class Reporter {

		const ENDPOINT = 'https://steventrotter.com/fernwood/usage/';

		/** @var string Plugin slug, for example fernwood-silent-auction. */
		private $slug;

		/** @var string Plugin name shown to the administrator. */
		private $name;

		/** @var string Plugin version. */
		private $version;

		/** @var callable|null Returns an array of whole-number totals. */
		private $counts;

		/** @var string Plain words for the totals, shown in the request. */
		private $counts_example;

		/** @var string[] Admin screen IDs where the request may appear, besides the Dashboard. */
		private $screens;

		/** @var string Where the plugin shows render_settings(), linked from the request. */
		private $settings_url;

		/** @var string Option name. */
		private $option;

		/** @var string Cron hook name. */
		private $hook;

		/** @var string Cron hook that retries deletion requests the server did not confirm. */
		private $retry_hook;

		/**
		 * Set up the reporter. Call once, early (for example on plugins_loaded).
		 *
		 * @param array $args {
		 *     @type string   $slug           Plugin slug. Required.
		 *     @type string   $name           Plugin name. Required.
		 *     @type string   $version        Plugin version. Required.
		 *     @type callable $counts         Optional. Returns [ 'key' => int, ... ].
		 *     @type string   $counts_example Optional. For example "how many auctions and items you've set up".
		 *     @type string[] $screens        Optional. Screen IDs of the plugin's own admin pages.
		 *     @type string   $settings_url   Optional. Admin URL of the page that shows render_settings().
		 * }
		 */
		public function __construct( array $args ) {
			$this->slug           = sanitize_key( $args['slug'] );
			$this->name           = (string) $args['name'];
			$this->version        = (string) $args['version'];
			$this->counts         = isset( $args['counts'] ) && is_callable( $args['counts'] ) ? $args['counts'] : null;
			$this->counts_example = isset( $args['counts_example'] ) ? (string) $args['counts_example'] : '';
			$this->screens        = isset( $args['screens'] ) ? (array) $args['screens'] : array();
			$this->settings_url   = isset( $args['settings_url'] ) ? (string) $args['settings_url'] : '';

			$key          = str_replace( '-', '_', $this->slug );
			$this->option     = $key . '_usage';
			$this->hook       = $key . '_usage_weekly';
			$this->retry_hook = $key . '_usage_forget';

			add_action( 'admin_notices', array( $this, 'notice' ) );
			add_action( 'admin_init', array( $this, 'keep_schedule' ) );
			add_action( 'admin_post_' . $this->option, array( $this, 'handle_choice' ) );
			add_action( $this->hook, array( $this, 'send_weekly' ) );
			add_action( $this->retry_hook, array( $this, 'forget_pending' ) );
		}

		/**
		 * Whether reporting is switched off for this site by code.
		 * define( 'FERNWOOD_USAGE_DISABLE', true ) in wp-config.php turns it off for every Fernwood plugin.
		 *
		 * @return bool
		 */
		public function disabled() {
			$off = defined( 'FERNWOOD_USAGE_DISABLE' ) && FERNWOOD_USAGE_DISABLE;
			return (bool) apply_filters( 'fernwood_usage_disabled', $off, $this->slug );
		}

		/**
		 * Stored state: choice is '', 'yes' or 'no'; site is a random ID made when the administrator says yes;
		 * forget lists old site IDs whose deletion the server has not confirmed yet.
		 *
		 * @return array
		 */
		private function state() {
			$saved = get_option( $this->option, array() );
			$state           = wp_parse_args( is_array( $saved ) ? $saved : array(), array( 'choice' => '', 'site' => '', 'forget' => array() ) );
			$state['forget'] = is_array( $state['forget'] ) ? array_values( array_filter( $state['forget'], 'is_string' ) ) : array();
			return $state;
		}

		/**
		 * Whether this site has agreed to share.
		 *
		 * @return bool
		 */
		public function sharing() {
			return ! $this->disabled() && 'yes' === $this->state()['choice'];
		}

		/**
		 * The one-time request, on the Dashboard and the plugin's own screens, until the administrator answers.
		 */
		public function notice() {
			if ( $this->disabled() || ! current_user_can( 'manage_options' ) || '' !== $this->state()['choice'] ) {
				return;
			}
			$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
			if ( ! $screen || ( 'dashboard' !== $screen->id && ! in_array( $screen->id, $this->screens, true ) ) ) {
				return;
			}
			echo '<div class="notice notice-info">';
			echo '<p><strong>' . esc_html__( 'Help us make better plugins for nonprofits', 'action-center' ) . '</strong></p>';
			echo '<p>' . esc_html( $this->explanation() ) . '</p>';
			echo '<p>';
			echo '<a class="button button-primary" href="' . esc_url( $this->choice_url( 'yes' ) ) . '">' . esc_html__( 'Share anonymous usage data', 'action-center' ) . '</a> ';
			echo '<a class="button" href="' . esc_url( $this->choice_url( 'no' ) ) . '">' . esc_html__( 'No thanks', 'action-center' ) . '</a>';
			if ( $this->settings_url ) {
				echo ' <a href="' . esc_url( $this->settings_url ) . '">' . esc_html__( 'See exactly what is sent', 'action-center' ) . '</a>';
			}
			echo '</p></div>';
		}

		/**
		 * The plain-language explanation shared by the request and the settings box.
		 *
		 * @return string
		 */
		private function explanation() {
			$totals = $this->counts_example
				/* translators: %s: plain words for the totals, for example "how many auctions and items you've set up". */
				? sprintf( __( 'a few totals, like %s', 'action-center' ), $this->counts_example )
				: __( 'a few totals', 'action-center' );
			return sprintf(
				/* translators: 1: plugin name, 2: description of the totals. */
				__( '%1$s is free, and we build it for small nonprofits. If you share anonymous usage data, we can see which features nonprofits actually use and where to put our time next. Once a week your site sends version numbers and %2$s. It never sends names, email addresses, your site\'s address, or anything your visitors type. You can change your mind at any time, and saying no later deletes what we have from your site.', 'action-center' ),
				$this->name,
				$totals
			);
		}

		/**
		 * Link that records a choice.
		 *
		 * @param string $choice 'yes' or 'no'.
		 * @return string
		 */
		private function choice_url( $choice ) {
			return wp_nonce_url(
				add_query_arg(
					array(
						'action' => $this->option,
						'choice' => $choice,
					),
					admin_url( 'admin-post.php' )
				),
				$this->option
			);
		}

		/**
		 * Record the administrator's answer, then go back where they were.
		 */
		public function handle_choice() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html__( 'Sorry, you are not allowed to change this.', 'action-center' ), 403 );
			}
			check_admin_referer( $this->option );
			$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
			if ( in_array( $choice, array( 'yes', 'no' ), true ) ) {
				$this->set_choice( $choice );
			}
			$back = wp_get_referer();
			wp_safe_redirect( $back ? $back : admin_url() );
			exit;
		}

		/**
		 * Save a choice and act on it.
		 *
		 * @param string $choice 'yes' or 'no'.
		 */
		public function set_choice( $choice ) {
			$state = $this->state();
			$was   = $state['choice'];

			if ( 'yes' === $choice ) {
				if ( '' === $state['site'] ) {
					$state['site'] = wp_generate_uuid4();
				}
				$state['choice'] = 'yes';
				update_option( $this->option, $state, false );
				$this->send( 'opt_in' );
				$this->keep_schedule();
				return;
			}

			// Forget the site ID too, so a later yes starts with a new one. The old ID stays on the
			// forget list until the server confirms it deleted that site's reports.
			$old             = $state['site'];
			$state['choice'] = 'no';
			$state['site']   = '';
			if ( 'yes' === $was && '' !== $old && ! in_array( $old, $state['forget'], true ) ) {
				$state['forget'][] = $old;
			}
			update_option( $this->option, $state, false );
			wp_clear_scheduled_hook( $this->hook );
			$this->forget_pending();
		}

		/**
		 * Ask the server to delete what it holds for each old site ID on the forget list. An ID leaves
		 * the list once the server answers; if it could not be reached, try again in a day.
		 */
		public function forget_pending() {
			$state = $this->state();
			if ( ! $state['forget'] ) {
				wp_clear_scheduled_hook( $this->retry_hook );
				return;
			}
			$left = array();
			foreach ( $state['forget'] as $site ) {
				if ( ! $this->send( 'opt_out', $site, true ) ) {
					$left[] = $site;
				}
			}
			$state           = $this->state();
			$state['forget'] = array_values( array_intersect( $state['forget'], $left ) );
			update_option( $this->option, $state, false );
			wp_clear_scheduled_hook( $this->retry_hook );
			if ( $state['forget'] ) {
				wp_schedule_single_event( time() + DAY_IN_SECONDS, $this->retry_hook );
			}
		}

		/**
		 * Make sure the weekly report is scheduled while sharing (also covers reactivation).
		 */
		public function keep_schedule() {
			if ( $this->sharing() && ! wp_next_scheduled( $this->hook ) ) {
				wp_schedule_event( time() + WEEK_IN_SECONDS, 'weekly', $this->hook );
			}
		}

		/**
		 * Cron callback.
		 */
		public function send_weekly() {
			if ( $this->sharing() ) {
				$this->send( 'weekly' );
			}
		}

		/**
		 * Call from the plugin's deactivation hook.
		 */
		public function deactivate() {
			if ( $this->sharing() ) {
				$this->send( 'deactivate' );
			}
			wp_clear_scheduled_hook( $this->hook );
		}

		/**
		 * Call from the plugin's uninstall.php. Removes the stored choice and site ID.
		 *
		 * @param string $slug Plugin slug.
		 */
		public static function uninstall( $slug ) {
			$key = str_replace( '-', '_', sanitize_key( $slug ) );
			delete_option( $key . '_usage' );
			wp_clear_scheduled_hook( $key . '_usage_weekly' );
			wp_clear_scheduled_hook( $key . '_usage_forget' );
		}

		/**
		 * The report exactly as it would be sent.
		 *
		 * @param string $event opt_in, weekly, deactivate or opt_out.
		 * @param string $site  Site ID, when the stored one has been replaced.
		 * @return array
		 */
		public function payload( $event, $site = '' ) {
			$report = array(
				'v'       => 1,
				'site'    => $site ? $site : $this->state()['site'],
				'plugin'  => $this->slug,
				'version' => $this->version,
				'event'   => $event,
			);
			if ( 'opt_out' === $event ) {
				return $report;
			}
			return $report + array(
				'wp'        => get_bloginfo( 'version' ),
				'php'       => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
				'locale'    => get_locale(),
				'multisite' => is_multisite(),
				'counts'    => $this->counts(),
			);
		}

		/**
		 * The plugin's totals, kept to short lowercase keys and whole numbers.
		 *
		 * @return array
		 */
		private function counts() {
			if ( ! $this->counts ) {
				return array();
			}
			$clean = array();
			foreach ( (array) call_user_func( $this->counts ) as $key => $value ) {
				if ( count( $clean ) >= 20 ) {
					break;
				}
				if ( is_string( $key ) && preg_match( '/^[a-z0-9_]{1,32}$/', $key ) && is_numeric( $value ) ) {
					$clean[ $key ] = max( 0, min( 10000000, (int) $value ) );
				}
			}
			return $clean;
		}

		/**
		 * Send one report. Reports go without waiting for an answer, except deletion requests,
		 * which wait so a failed one can be tried again.
		 *
		 * @param string $event Event name.
		 * @param string $site  Optional site ID.
		 * @param bool   $wait  Wait for the server's answer.
		 * @return bool Whether the server answered (always true when not waiting). A 4xx answer counts,
		 *              because sending the same report again would get the same answer.
		 */
		private function send( $event, $site = '', $wait = false ) {
			$report = $this->payload( $event, $site );
			if ( '' === $report['site'] ) {
				return true;
			}
			$response = wp_remote_post(
				apply_filters( 'fernwood_usage_endpoint', self::ENDPOINT ),
				array(
					'timeout'    => 5,
					'blocking'   => $wait || (bool) apply_filters( 'fernwood_usage_blocking', false ),
					// WordPress's default user agent includes the site's address; this one does not.
					'user-agent' => 'Fernwood-Usage/1',
					'headers'  => array( 'Content-Type' => 'application/json' ),
					'body'     => wp_json_encode( $report ),
				)
			);
			if ( ! $wait ) {
				return true;
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			return ! is_wp_error( $response ) && $code >= 200 && $code < 500;
		}

		/**
		 * A settings box for the plugin's settings page: the explanation, the current state,
		 * one button to change it, and the exact report.
		 */
		public function render_settings() {
			if ( $this->disabled() ) {
				return;
			}
			$sharing = $this->sharing();
			echo '<div class="fernwood-usage">';
			echo '<h2>' . esc_html__( 'Anonymous usage data', 'action-center' ) . '</h2>';
			echo '<p>' . esc_html( $this->explanation() ) . '</p>';
			echo '<p><strong>' . ( $sharing ? esc_html__( 'This site is sharing anonymous usage data. Thank you.', 'action-center' ) : esc_html__( 'This site is not sharing usage data.', 'action-center' ) ) . '</strong></p>';
			echo '<p><a class="button" href="' . esc_url( $this->choice_url( $sharing ? 'no' : 'yes' ) ) . '">' . ( $sharing ? esc_html__( 'Stop sharing and delete our copy', 'action-center' ) : esc_html__( 'Share anonymous usage data', 'action-center' ) ) . '</a></p>';
			$example = $this->payload( 'weekly', $sharing ? '' : '00000000-0000-4000-8000-000000000000' );
			echo '<details><summary>' . esc_html__( 'See exactly what is sent', 'action-center' ) . '</summary>';
			echo '<p>' . esc_html__( 'The weekly report, as your site would send it. The site ID is a random number made for this purpose, not your address.', 'action-center' ) . '</p>';
			echo '<pre>' . esc_html( wp_json_encode( $example, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ) . '</pre>';
			echo '</details></div>';
		}
	}
}
