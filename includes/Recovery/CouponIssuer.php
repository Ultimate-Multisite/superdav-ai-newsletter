<?php
/**
 * Single-use recovery coupon issuer.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use SdAiNewsletter\Core\Settings;
use WC_Order;

/**
 * Creates single-use, email-restricted, short-lived percent coupons.
 */
final class CouponIssuer {

	/**
	 * Coupon meta storing the recipient email.
	 */
	public const META_EMAIL = '_sd_ai_recovery_email';

	/**
	 * Coupon lifetime in seconds (48h).
	 */
	private const TTL = 2 * DAY_IN_SECONDS;

	/**
	 * Minimum gap between coupons for the same email (90 days).
	 */
	private const COOLDOWN = 90 * DAY_IN_SECONDS;

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings repository.
	 */
	public function __construct( Settings $settings ) {
		$this->settings = $settings;
	}

	/**
	 * Issue (or reuse) a coupon for an order.
	 *
	 * @param WC_Order $order Original unpaid order.
	 * @return string Coupon code, or empty string when none applies.
	 */
	public function issue_for( WC_Order $order ): string {
		if ( ! $this->settings->get( 'recovery_coupon_enabled', false ) ) {
			return '';
		}

		$existing = (string) $order->get_meta( RecoveryScheduler::META_COUPON );
		if ( '' !== $existing ) {
			return $existing;
		}

		$email = strtolower( trim( (string) $order->get_billing_email() ) );
		if ( '' === $email ) {
			return '';
		}

		$minimum = (float) $this->settings->get( 'recovery_coupon_min_subtotal', 0 );
		if ( (float) $order->get_subtotal() < $minimum ) {
			$order->add_order_note( __( 'AI Newsletter recovery: coupon skipped, order below minimum subtotal.', 'superdav-ai-newsletter' ) );
			return '';
		}

		if ( $this->received_recently( $email ) ) {
			$order->add_order_note( __( 'AI Newsletter recovery: coupon skipped, a recovery coupon was issued to this email in the last 90 days.', 'superdav-ai-newsletter' ) );
			return '';
		}

		$percent = max( 1, min( 100, (int) $this->settings->get( 'recovery_coupon_percent', 10 ) ) );
		$code    = 'recover-' . strtolower( wp_generate_password( 10, false ) );

		$coupon = new \WC_Coupon();
		$coupon->set_code( $code );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( (string) $percent );
		$coupon->set_usage_limit( 1 );
		$coupon->set_usage_limit_per_user( 1 );
		$coupon->set_individual_use( true );
		$coupon->set_email_restrictions( [ $email ] );
		$coupon->set_date_expires( time() + self::TTL );
		$coupon->update_meta_data( self::META_EMAIL, $email );
		$coupon->save();

		$order->update_meta_data( RecoveryScheduler::META_COUPON, $code );
		$order->save();

		return $code;
	}

	/**
	 * Whether a recovery coupon was issued to this email in the cooldown window.
	 *
	 * @param string $email Lower-cased email address.
	 * @return bool
	 */
	private function received_recently( string $email ): bool {
		$found = get_posts(
			[
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'date_query'     => [
					[
						'after' => gmdate( 'Y-m-d H:i:s', time() - self::COOLDOWN ),
						'column' => 'post_date_gmt',
					],
				],
				'meta_query'     => [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => self::META_EMAIL,
						'value' => $email,
					],
				],
			],
		);
		return ! empty( $found );
	}
}
