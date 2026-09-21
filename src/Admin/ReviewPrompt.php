<?php
/**
 * The one review request this plugin makes.
 *
 * Asked once, of someone who is using it, on its own screen. Those three are
 * the whole design, and each rules out something specific:
 *
 *   - **Once.** Every way out — the review button, "don't show this again",
 *     and the notice's own close button — settles it for the whole site, and
 *     there is no "later". A request that comes back is a nag, which is what
 *     Guideline 11 exists to stop.
 *   - **Of someone using it.** A week after activation *and* after a sitemap
 *     has actually been shown on the front end. Somebody who installed it and
 *     never placed it has nothing to review and every reason to resent being
 *     asked.
 *   - **On its own screen.** Never the dashboard, never a post list. The
 *     screen check is the first thing `should_ask()` settles after the cheap
 *     ones, so nothing else in the admin can ever see it.
 *
 * Nothing leaves the site: no tracking, no request to anywhere but
 * admin-ajax.php and admin.php. The link is to WordPress.org, and only when
 * somebody clicks it.
 *
 * The same shape as Rapls AI Chatbot's request and Rapls Passkey's, which is
 * deliberate — the family should ask the same way.
 *
 * @package RaplsSitemap
 */

namespace RaplsSitemap\Admin;

use RaplsSitemap\Support\Hooks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Records first use, and asks for a review once.
 */
final class ReviewPrompt {

	/**
	 * One autoloaded option for the whole state.
	 *
	 * Autoloaded because the front end reads it: a sitemap's first render
	 * checks whether it is the first, and an autoloaded read costs no query.
	 * It holds three scalars, so the bytes it adds to every request are
	 * negligible — unlike the settings, which stay out of autoload.
	 */
	public const OPTION = 'rapls_sitemap_review';

	/** Days between activation and asking. */
	public const AFTER_DAYS = 7;

	/** Query arg the two buttons settle through. Not an option. */
	public const ARG = 'rapls_sitemap_review_answer';

	/** admin-ajax action behind the close button. Not an option. */
	public const AJAX = 'rapls_sitemap_review_dismiss';

	/** Where the review is written. */
	public const URL = 'https://wordpress.org/support/plugin/rapls-sitemap/reviews/#new-post';

	/** The settings screen, as `get_current_screen()` names it. */
	private const SCREEN = 'settings_page_' . SettingsPage::SLUG;

	/**
	 * Hook everything. Safe to call on every request.
	 *
	 * The output filter is the only part that runs on the front end, and it
	 * runs only when a sitemap is actually built.
	 */
	public function register(): void {
		add_filter( Hooks::OUTPUT, array( $this, 'note_render' ) );

		if ( ! is_admin() ) {
			return;
		}

		add_action( 'admin_init', array( $this, 'stamp' ) );
		add_action( 'admin_init', array( $this, 'handle_answer' ) );
		add_action( 'admin_notices', array( $this, 'render' ) );
		add_action( 'wp_ajax_' . self::AJAX, array( $this, 'handle_ajax_dismiss' ) );
	}

	/**
	 * The state, always complete, whatever is stored.
	 *
	 * @return array{activated_at:int,rendered_at:int|null,settled:bool}|null Null when nothing is stored yet.
	 */
	public static function state(): ?array {
		$stored = get_option( self::OPTION );

		if ( ! is_array( $stored ) ) {
			return null;
		}

		return array(
			'activated_at' => (int) ( $stored['activated_at'] ?? 0 ),
			'rendered_at'  => isset( $stored['rendered_at'] ) ? (int) $stored['rendered_at'] : null,
			'settled'      => ! empty( $stored['settled'] ),
		);
	}

	/**
	 * Start the clock the first time the admin is opened.
	 *
	 * That covers a fresh activation and an update alike. An update from 0.1.x
	 * never reactivates the plugin, and has no activation time to go on — so
	 * the week starts when somebody next opens the admin, and the request never
	 * appears the moment an update lands.
	 */
	public function stamp(): void {
		if ( null !== self::state() ) {
			return;
		}

		add_option(
			self::OPTION,
			array(
				'activated_at' => time(),
				'rendered_at'  => null,
				'settled'      => false,
			),
			'',
			true
		);
	}

	/**
	 * Note the first time a sitemap is shown on the front end.
	 *
	 * Hung on the output filter and returns what it was given, untouched, so
	 * it cannot change a byte of the sitemap. It writes once: after the first
	 * render, `rendered_at` is set and every later call is a read of an
	 * autoloaded option, which costs nothing.
	 *
	 * The filter runs when the markup is *built*, not when a cached copy is
	 * served. That is enough: the cache key carries the plugin version, so the
	 * first render after an install or an update is always a build. The block
	 * editor's server-side preview is a build too, and is ignored — a preview
	 * is somebody placing a sitemap, not anybody reading one.
	 *
	 * @param string $html Rendered markup.
	 * @return string The same markup.
	 */
	public function note_render( $html ) {
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $html;
		}

		$state = self::state();

		if ( null !== $state && null !== $state['rendered_at'] ) {
			return $html;
		}

		$now = time();

		update_option(
			self::OPTION,
			array(
				// Rendered before the admin was ever opened — activated from
				// WP-CLI, say. The clock starts now, like it would have there.
				'activated_at' => null === $state ? $now : $state['activated_at'],
				'rendered_at'  => $now,
				'settled'      => null === $state ? false : $state['settled'],
			),
			true
		);

		return $html;
	}

	/**
	 * Print the request, if this is the one moment for it.
	 */
	public function render(): void {
		if ( ! $this->should_ask() ) {
			return;
		}

		?>
		<div class="notice notice-info is-dismissible rapls-sitemap-review" id="rapls-sitemap-review"
			data-action="<?php echo esc_attr( self::AJAX ); ?>"
			data-nonce="<?php echo esc_attr( wp_create_nonce( self::AJAX ) ); ?>"
			data-url="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>">
			<p>
				<?php esc_html_e( 'Rapls Sitemap has been on your site for a week, and your sitemap is live. If you have a moment, would you write a review on WordPress.org? Reviews are how other site owners decide whether a plugin is worth trying.', 'rapls-sitemap' ); ?>
			</p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $this->answer_url( 'review' ) ); ?>" target="_blank" rel="noopener noreferrer">
					<?php esc_html_e( 'Write a review', 'rapls-sitemap' ); ?>
				</a>
				<a class="button" href="<?php echo esc_url( $this->answer_url( 'no' ) ); ?>">
					<?php esc_html_e( 'Don\'t show this again', 'rapls-sitemap' ); ?>
				</a>
			</p>
			<p class="description">
				<?php esc_html_e( 'This is asked once. Whichever you choose, including closing this notice, it will not come back.', 'rapls-sitemap' ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Settle it from one of the two buttons, then go where the button points.
	 *
	 * Both buttons land here first, "Write a review" included — otherwise the
	 * one person who did what was asked would be asked again on the next page
	 * load. A plain link rather than a script, so the buttons work with
	 * JavaScript off.
	 */
	public function handle_answer(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked below, once there is something to check.
		if ( ! isset( $_GET[ self::ARG ] ) ) {
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		check_admin_referer( self::ARG );

		self::settle();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- verified above.
		if ( 'review' === sanitize_key( wp_unslash( $_GET[ self::ARG ] ) ) ) {
			// Not wp_safe_redirect(): the destination is this class's constant,
			// never anything that arrived with the request.
			// phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			wp_redirect( self::URL );
			exit;
		}

		wp_safe_redirect( remove_query_arg( array( self::ARG, '_wpnonce' ) ) );
		exit;
	}

	/**
	 * Settle it from the notice's close button.
	 *
	 * WordPress's is-dismissible only hides the notice on the page it was
	 * clicked on and stores nothing, so without this the next page load would
	 * bring it back.
	 */
	public function handle_ajax_dismiss(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( null, 403 );
		}

		check_ajax_referer( self::AJAX, 'nonce' );

		self::settle();

		wp_send_json_success();
	}

	/**
	 * Mark the request answered, for good.
	 */
	private static function settle(): void {
		$state = self::state();

		update_option(
			self::OPTION,
			array(
				'activated_at' => null === $state ? time() : $state['activated_at'],
				'rendered_at'  => null === $state ? null : $state['rendered_at'],
				'settled'      => true,
			),
			true
		);
	}

	/**
	 * A nonced link back to handle_answer().
	 *
	 * @param string $answer `review` or `no`.
	 * @return string
	 */
	private function answer_url( string $answer ): string {
		return wp_nonce_url( add_query_arg( self::ARG, $answer ), self::ARG );
	}

	/**
	 * Every condition, cheapest first.
	 *
	 * @return bool
	 */
	private function should_ask(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();

		if ( null === $screen || self::SCREEN !== $screen->id ) {
			return false;
		}

		$state = self::state();

		if ( null === $state || $state['settled'] || null === $state['rendered_at'] ) {
			return false;
		}

		if ( time() - $state['activated_at'] < self::AFTER_DAYS * DAY_IN_SECONDS ) {
			return false;
		}

		/**
		 * Filters whether the one-time review request may be shown.
		 *
		 * Return false to switch it off for good — for an agency handing the
		 * site to a client, say.
		 *
		 * @param bool $show True when every other condition holds.
		 */
		return (bool) apply_filters( Hooks::SHOW_REVIEW_PROMPT, true );
	}
}
