<?php

namespace gVectors\License\Services;

use gVectors\License\Config;
use gVectors\License\LicenseModule;

if( ! defined( 'ABSPATH' ) ) exit;

/**
 * The "addons are in your dashboard" box of a host plugin.
 *
 * Every host brings its own box: the texts, the colors and the addon thumbnails come from the host's
 * Config (get_store_promo_*()), the "Browse All" button goes to the host's Addons page. A host that
 * doesn't define a version and a title has no box.
 *
 * The title may hold one %s: the highlighted ending is printed there. The box uses logical CSS properties
 * (padding-inline-end, border-inline-start-color), so it is the same on a right-to-left site.
 *
 * The box is shown on the pages of LicenseModule::is_notice_page(), to users who can activate plugins,
 * until the user dismisses it; the dismissed version is kept in user meta. It makes no request to the
 * store: nothing in it comes from there.
 *
 * While a box of any host is waiting for the current user, the "Enable addon news?" notice of the news
 * module is held back (hold_optin_notice()), so the two never stand next to each other.
 *
 * All hooks are static callbacks: WordPress keeps each once, however many hosts or instances there are.
 */
class StorePromoService {
	/** Thumbnails printed from Config::get_store_promo_addons() */
	const MAX_ADDONS = 10;

	/** Query argument of the dismiss link; its value is the host slug */
	const DISMISS_ARG = 'gvectors_dismiss_store_promo';

	/** Filter of the news module, asked when its opt-in notice is about to be shown */
	const NEWS_OPTIN_FILTER = 'gvectors_news_show_optin_notice';

	/** Used when the host gives no valid color */
	const DEFAULT_COLOR = '#00a0d2';

	/** @var Config[] Host slug => Config of the hosts running the module in this request */
	private static $hosts = [];

	public function __construct( Config $config ) {
		self::$hosts[ $config->get_core_plugin_slug() ] = $config;

		add_action( 'admin_init', [ __CLASS__, 'handle_dismiss' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render_notices' ] );
		add_filter( self::NEWS_OPTIN_FILTER, [ __CLASS__, 'hold_optin_notice' ] );
	}

	/**
	 * Has the host defined a box?
	 */
	public static function is_enabled( Config $config ): bool {
		return $config->get_store_promo_version() !== ''
		       && $config->get_store_promo_title() !== ''
		       && $config->get_store_promo_dismissed_meta_key() !== '';
	}

	/**
	 * Is the host's box still waiting for the current user's dismiss click?
	 * Only a user the box is shown to can have it waiting.
	 */
	public static function is_pending( Config $config ): bool {
		if( ! self::is_enabled( $config ) || ! current_user_can( 'activate_plugins' ) ) return false;

		return get_user_meta( get_current_user_id(), $config->get_store_promo_dismissed_meta_key(), true ) !== $config->get_store_promo_version();
	}

	/**
	 * Listener of the news module's filter: no opt-in notice while a box of any host is waiting for this user.
	 *
	 * @param mixed $show
	 *
	 * @return mixed
	 */
	public static function hold_optin_notice( $show ) {
		if( ! $show ) return $show;

		foreach( self::$hosts as $config ) {
			if( self::is_pending( $config ) ) return false;
		}

		return $show;
	}

	/**
	 * User meta keys that keep the dismissals of a host's box: the default one and the host's own
	 * (LicenseModule::uninstall() deletes both).
	 *
	 * @return string[]
	 */
	public static function get_dismissed_meta_keys( string $core_slug ): array {
		$keys = [ $core_slug . '_gvectors_store_promo_dismissed' ];
		if( isset( self::$hosts[ $core_slug ] ) ) $keys[] = self::$hosts[ $core_slug ]->get_store_promo_dismissed_meta_key();

		return array_values( array_unique( array_filter( $keys ) ) );
	}

	/**
	 * Save the current user's dismissal that arrived with the dismiss link.
	 * A link with a wrong or expired nonce ends in WordPress's "link expired" screen.
	 *
	 * @return bool True when a dismissal was saved
	 */
	public static function maybe_dismiss(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the nonce is verified below, once the host is known
		if( empty( $_GET[ self::DISMISS_ARG ] ) || ! is_string( $_GET[ self::DISMISS_ARG ] ) ) return false;

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$slug = sanitize_text_field( wp_unslash( $_GET[ self::DISMISS_ARG ] ) );
		if( ! isset( self::$hosts[ $slug ] ) || ! current_user_can( 'activate_plugins' ) ) return false;

		$config = self::$hosts[ $slug ];
		if( ! self::is_enabled( $config ) ) return false;

		check_admin_referer( self::DISMISS_ARG . '_' . $slug );
		update_user_meta( get_current_user_id(), $config->get_store_promo_dismissed_meta_key(), $config->get_store_promo_version() );

		return true;
	}

	/**
	 * admin_init: handle the dismiss link, then reload the page without its arguments.
	 */
	public static function handle_dismiss(): void {
		if( ! self::maybe_dismiss() ) return;

		wp_safe_redirect( remove_query_arg( [ self::DISMISS_ARG, '_wpnonce' ] ) );
		exit;
	}

	/**
	 * admin_notices: the boxes of all hosts that have one waiting on this page.
	 */
	public static function render_notices(): void {
		foreach( self::$hosts as $config ) {
			self::render( $config );
		}
	}

	/**
	 * Print the box of one host.
	 */
	public static function render( Config $config ): void {
		if( ! self::is_pending( $config ) ) return;

		$slug = $config->get_core_plugin_slug();
		// Only on the shared pages (Dashboard, Updates, Plugins) and on this host's own pages
		if( ! LicenseModule::is_notice_page( $slug ) ) return;

		// Not on the Addons page itself: the user is already there
		$screen      = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$addons_page = $config->get_dashboard_addons_page_slug();
		if( $screen && $addons_page !== '' && strpos( $screen->id, $addons_page ) !== false ) return;

		$color     = self::hex_color( $config->get_store_promo_color(), self::DEFAULT_COLOR );
		$accent    = self::hex_color( $config->get_store_promo_accent_color(), '' );
		$button    = self::shade( $color, 0.82 ); // the box color is too light for text on white
		$highlight = $config->get_store_promo_title_highlight();

		$highlight_style = $accent !== ''
			? 'background: linear-gradient(90deg, #1d2327, ' . $accent . '); -webkit-background-clip: text; -webkit-text-fill-color: transparent; background-clip: text;'
			: 'color: ' . $button . ';';

		// The highlighted ending goes where the title has its %s (a translation may move it); without one, after the title
		$title = preg_split( '/%(?:1\$)?s/', $config->get_store_promo_title(), 2 );
		if( count( $title ) < 2 ) $title = [ rtrim( $title[0] ) . ( $highlight !== '' ? ' ' : '' ), '' ];
		if( $highlight === '' ) $title = [ trim( $title[0] . $title[1] ), '' ];

		// Back to this page, without the arguments WordPress shows a message for once (activate=true, settings-updated=true, ...)
		$dismiss_url = wp_nonce_url(
			add_query_arg( self::DISMISS_ARG, $slug, remove_query_arg( wp_removable_query_args() ) ),
			self::DISMISS_ARG . '_' . $slug
		);
		?>
		<div class="notice notice-info gvectors-store-promo gvectors-store-promo-<?php echo esc_attr( $slug ); ?>" style="position: relative; padding: 15px 12px; padding-inline-end: 48px; border-inline-start-color: <?php echo esc_attr( $color ); ?>;">
			<div style="display: flex; align-items: flex-start; gap: 15px;">
				<div style="flex-shrink: 0;">
					<span class="dashicons dashicons-store" style="font-size: 50px; width: 50px; height: 50px; color: <?php echo esc_attr( $color ); ?>;"></span>
				</div>
				<div style="flex: 1;">
					<p style="font-size: 16px; font-weight: 600; margin: 0 0 6px 0; color: #1d2327;">
						<?php echo esc_html( $title[0] ); ?><?php if( $highlight !== '' ) : ?><span style="<?php echo esc_attr( $highlight_style ); ?>"><?php echo esc_html( $highlight ); ?></span><?php endif; ?><?php echo esc_html( $title[1] ); ?>

					</p>
					<?php if( $config->get_store_promo_description() !== '' ) : ?>
						<p style="font-size: 15px; margin: 0 0 12px 0; color: #50575e;">
							<?php echo esc_html( $config->get_store_promo_description() ); ?>
						</p>
					<?php endif; ?>
					<div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
						<?php foreach( self::get_addons( $config ) as $addon ) : ?>
							<img src="<?php echo esc_url( $addon['thumb'] ); ?>" alt="<?php echo esc_attr( $addon['title'] ); ?>" title="<?php echo esc_attr( $addon['title'] ); ?>" style="width: 30px; height: 30px; border-radius: 3px; object-fit: cover;" />
						<?php endforeach; ?>
						<a href="<?php echo esc_url( admin_url( $config->get_dashboard_addons_store_url() ) ); ?>" class="button" style="height: 30px; line-height: 28px; padding: 0 22px; font-size: 13px; min-height: 30px; border-color: <?php echo esc_attr( $button ); ?>; color: <?php echo esc_attr( $button ); ?>;">
							<?php esc_html_e( 'Browse All', 'gvectors' ); ?> &rarr;
						</a>
					</div>
				</div>
			</div>
			<a href="<?php echo esc_url( $dismiss_url ); ?>" class="notice-dismiss" style="text-decoration: none;">
				<span class="screen-reader-text"><?php esc_html_e( 'Dismiss this notice.', 'gvectors' ); ?></span>
			</a>
		</div>
		<?php
	}

	/**
	 * The first MAX_ADDONS addons of the host that have a thumbnail.
	 *
	 * @return array[] [ [ 'title' => string, 'thumb' => string ], ... ]
	 */
	private static function get_addons( Config $config ): array {
		$addons = [];
		foreach( (array) $config->get_store_promo_addons() as $addon ) {
			if( ! is_array( $addon ) || empty( $addon['thumb'] ) || ! is_string( $addon['thumb'] ) ) continue;
			if( esc_url( $addon['thumb'] ) === '' ) continue;

			$addons[] = [
				'thumb' => $addon['thumb'],
				'title' => isset( $addon['title'] ) && is_string( $addon['title'] ) ? $addon['title'] : '',
			];
			if( count( $addons ) >= self::MAX_ADDONS ) break;
		}

		return $addons;
	}

	/**
	 * A "#rgb" or "#rrggbb" color as "#rrggbb", or the fallback when the value is anything else.
	 */
	private static function hex_color( string $color, string $fallback ): string {
		$color = sanitize_hex_color( trim( $color ) );
		if( ! $color ) return $fallback;

		if( strlen( $color ) === 4 ) $color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];

		return strtolower( $color );
	}

	/**
	 * A darker tone of a "#rrggbb" color: every channel multiplied by $factor (0..1).
	 */
	private static function shade( string $color, float $factor ): string {
		$out = '#';
		foreach( str_split( substr( $color, 1 ), 2 ) as $channel ) {
			$out .= str_pad( dechex( (int) round( hexdec( $channel ) * $factor ) ), 2, '0', STR_PAD_LEFT );
		}

		return $out;
	}
}
