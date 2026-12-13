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
		if ( ! $this->is_active() || ! $this->settings->get( 'recovery_enabled', false ) ) {
			return;
		}

		$coupons   = new CouponIssuer( $this->settings );
		$copy      = new RecoveryCopy( $this->settings, $this->ai_client, new PersonalizationCache() );
		$mailer    = new RecoveryMailer( $this->settings, $copy, $coupons );
		$scheduler = new RecoveryScheduler( $this->settings, $mailer );

		$scheduler->register();
		( new CartRestore() )->register();
		( new Unsubscribe() )->register();

		if ( $this->settings->get( 'recovery_disable_failed_email', true ) ) {
			add_filter( 'woocommerce_email_enabled_customer_failed_order', '__return_false' );
		}
	}
}
