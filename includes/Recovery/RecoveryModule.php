<?php
/**
 * WooCommerce unpaid/failed order recovery module.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use SdAiNewsletter\Cache\PersonalizationCache;
use SdAiNewsletter\Core\AiClient;
use SdAiNewsletter\Core\Settings;

/**
 * Wires the recovery services together. Loads only when WooCommerce is active
 * and the module is enabled in settings; otherwise registers nothing.
 */
final class RecoveryModule {

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * AI client.
	 *
	 * @var AiClient
	 */
	private AiClient $ai_client;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings  Settings repository.
	 * @param AiClient $ai_client AI client.
	 */
	public function __construct( Settings $settings, AiClient $ai_client ) {
		$this->settings  = $settings;
		$this->ai_client = $ai_client;
	}

	/**
	 * Whether WooCommerce is active.
	 *
	 * @return bool
	 */
	public function is_active(): bool {
		return class_exists( 'WooCommerce' );
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! $this->is_active() ) {
			return;
		}

		// Stored carts must stay exportable, erasable and expiring even while the module is off.
		$carts = new AbandonedCartRepository();
		$carts->maybe_install();
		$carts->register_cleanup();
		( new CartPrivacy( $carts ) )->register();

		if ( ! $this->settings->get( 'recovery_enabled', false ) ) {
			return;
		}

		$coupons   = new CouponIssuer( $this->settings );
		$copy      = new RecoveryCopy( $this->settings, $this->ai_client, new PersonalizationCache() );
		$mailer    = new RecoveryMailer( $this->settings, $copy, $coupons, $carts );
		$scheduler = new RecoveryScheduler( $this->settings, $mailer, $carts );

		$scheduler->register();
		( new CartRestore( $carts ) )->register();
		( new Unsubscribe() )->register();
		( new CartCapture( $this->settings, $carts, $scheduler ) )->register();

		if ( $this->settings->get( 'recovery_disable_failed_email', true ) ) {
			add_filter( 'woocommerce_email_enabled_customer_failed_order', '__return_false' );
		}
	}
}
