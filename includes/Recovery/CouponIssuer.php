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

		$code = $this->create_coupon( $email );

		$order->update_meta_data( RecoveryScheduler::META_COUPON, $code );
		$order->save();

		return $code;
	}

	/**
	 * Issue (or reuse) a coupon for an abandoned-cart row, under the same rules
	 * as order recovery: single use, email-restricted, 48h expiry, minimum
	 * subtotal and at most one per email every 90 days.
	 *
	 * The caller persists the returned code on the row.
	 *
	 * @param object $row Abandoned-cart row.
	 * @return string Coupon code, or empty string when none applies.
	 */
	public function issue_for_cart( object $row ): string {
		if ( ! $this->settings->get( 'recovery_coupon_enabled', false ) ) {
			return '';
		}

		$existing = (string) $row->coupon;
		if ( '' !== $existing ) {
			return $existing;
		}

		$email = strtolower( trim( (string) $row->email ) );
		if ( '' === $email || (float) $row->cart_subtotal < (float) $this->settings->get( 'recovery_coupon_min_subtotal', 0 ) ) {
			return '';
		}

		if ( $this->received_recently( $email ) ) {
			return '';
		}

		return $this->create_coupon( $email );
	}

	/**
	 * Create and save the coupon.
	 *
	 * @param string $email Lower-cased recipient email.
	 * @return string Coupon code.
	 */
	private function create_coupon( string $email ): string {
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
