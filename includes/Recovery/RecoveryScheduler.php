<?php
/**
 * Order recovery scheduling and send-time stop checks.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use SdAiNewsletter\Core\Settings;
use WC_Order;

/**
 * Schedules recovery steps with Action Scheduler and decides, at send time,
 * whether a step should still go out.
 */
final class RecoveryScheduler {

	/**
	 * Action Scheduler hook.
	 */
	public const ACTION_HOOK = 'sd_ai_newsletter_recovery_send';

	/**
	 * Action Scheduler group.
	 */
	public const GROUP = 'sd-ai-newsletter-recovery';

	/**
	 * Order meta: last step sent.
	 */
	public const META_STEP = '_sd_ai_recovery_step';

	/**
	 * Order meta: unguessable token.
	 */
	public const META_TOKEN = '_sd_ai_recovery_token';

	/**
	 * Order meta: coupon code issued.
	 */
	public const META_COUPON = '_sd_ai_recovery_coupon';

	/**
	 * Order meta (on the new order): original order ID.
	 */
	public const META_RECOVERED_FROM = '_sd_ai_recovered_from';

	/**
	 * Order meta prefix: send timestamp per step (suffix = step number).
	 */
	public const META_SENT_PREFIX = '_sd_ai_recovery_sent_';

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Mailer.
	 *
	 * @var RecoveryMailer
	 */
	private RecoveryMailer $mailer;

	/**
	 * Constructor.
	 *
	 * @param Settings       $settings Settings repository.
	 * @param RecoveryMailer $mailer   Mailer.
	 */
	public function __construct( Settings $settings, RecoveryMailer $mailer ) {
		$this->settings = $settings;
		$this->mailer   = $mailer;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'on_classic_checkout' ], 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'on_store_api_checkout' ], 20, 1 );
		add_action( self::ACTION_HOOK, [ $this, 'handle' ], 10, 2 );
	}

	/**
	 * Classic checkout hook.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function on_classic_checkout( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order ) {
			$this->schedule( $order );
		}
	}

	/**
	 * Blocks (Store API) checkout hook.
	 *
	 * @param mixed $order Order object.
	 * @return void
	 */
	public function on_store_api_checkout( $order ): void {
		if ( $order instanceof WC_Order ) {
			$this->schedule( $order );
		}
	}

	/**
	 * Schedule steps 1 and 2 for an unpaid order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool True when scheduled.
	 */
	public function schedule( WC_Order $order ): bool {
		if ( ! $this->settings->get( 'recovery_enabled', false ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return false;
		}
		if ( '' === (string) $order->get_billing_email() || ! $order->needs_payment() ) {
			return false;
		}
		// Already scheduled, or this order is itself a recovered one.
		if ( '' !== (string) $order->get_meta( self::META_TOKEN ) || '' !== (string) $order->get_meta( self::META_RECOVERED_FROM ) ) {
			return false;
		}

		$order->update_meta_data( self::META_TOKEN, wp_generate_password( 32, false ) );
		$order->add_order_note( __( 'AI Newsletter recovery: steps scheduled.', 'superdav-ai-newsletter' ) );
		$order->save();

		$base = time();
		$args = [ 'order_id' => $order->get_id() ];

		as_schedule_single_action( $base + $this->step1_delay_seconds(), self::ACTION_HOOK, $args + [ 'step' => 1 ], self::GROUP );
		as_schedule_single_action( $base + ( max( 1, (int) $this->settings->get( 'recovery_step2_delay', 24 ) ) * HOUR_IN_SECONDS ), self::ACTION_HOOK, $args + [ 'step' => 2 ], self::GROUP );

		return true;
	}

	/**
	 * Action Scheduler callback.
	 *
	 * @param int $order_id Order ID.
	 * @param int $step     Step number.
	 * @return void
	 */
	public function handle( $order_id, $step ): void {
		$order_id = (int) $order_id;
		$step     = (int) $step;
		$order    = wc_get_order( $order_id );

		$reason = $this->skip_reason( $order, $step );
		if ( null !== $reason ) {
			if ( $order instanceof WC_Order ) {
				/* translators: 1: step number, 2: reason */
				$order->add_order_note( sprintf( __( 'AI Newsletter recovery: step %1$d skipped (%2$s).', 'superdav-ai-newsletter' ), $step, $reason ) );
			}
			return;
		}

		/** @var WC_Order $order */
		$this->mailer->send( $order, $step );
	}

	/**
	 * Why a step must not be sent, or null when it may be.
	 *
	 * @param WC_Order|false|null $order Order.
	 * @param int                 $step  Step number.
	 * @return string|null Reason, or null to send.
	 */
	public function skip_reason( $order, int $step ): ?string {
		if ( ! $this->settings->get( 'recovery_enabled', false ) ) {
			return 'module disabled';
		}
		if ( ! $order instanceof WC_Order || 'trash' === $order->get_status() ) {
			return 'order deleted or trashed';
		}
		if ( ! in_array( $step, [ 1, 2 ], true ) ) {
			return 'unknown step';
		}

		$sent = (int) $order->get_meta( self::META_STEP );
		if ( $sent >= $step ) {
			return 'already sent';
		}

		$email = (string) $order->get_billing_email();
		if ( '' === $email ) {
			return 'no billing email';
		}
		if ( Unsubscribe::is_unsubscribed( $email ) ) {
			return 'email unsubscribed';
		}

		$allowed = 1 === $step ? [ 'pending', 'failed' ] : [ 'pending', 'failed', 'cancelled' ];
		if ( ! in_array( $order->get_status(), $allowed, true ) ) {
			return 'order status is ' . $order->get_status();
		}

		if ( $this->has_later_paid_order( $order ) ) {
			return 'paid order exists from the same email';
		}

		return null;
	}

	/**
	 * Find an order by recovery token.
	 *
	 * @param string $token Token.
	 * @return WC_Order|null
	 */
	public static function find_order_by_token( string $token ): ?WC_Order {
		if ( strlen( $token ) < 20 || ! function_exists( 'wc_get_orders' ) ) {
			return null;
		}
		$orders = wc_get_orders(
			[
				'limit'      => 1,
				'status'     => array_keys( wc_get_order_statuses() ),
				'meta_key'   => self::META_TOKEN, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => $token, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			],
		);
		$order  = is_array( $orders ) && ! empty( $orders ) ? reset( $orders ) : null;
		if ( ! $order instanceof WC_Order || ! hash_equals( (string) $order->get_meta( self::META_TOKEN ), $token ) ) {
			return null;
		}
		return $order;
	}

	/**
	 * Whether a paid order exists from the same billing email since this order was created.
	 *
	 * @param WC_Order $order Original order.
	 * @return bool
	 */
	private function has_later_paid_order( WC_Order $order ): bool {
		$created = $order->get_date_created();
		$since   = $created ? $created->getTimestamp() : 0;

		$found = wc_get_orders(
			[
				'limit'         => 1,
				'return'        => 'ids',
				'status'        => [ 'processing', 'completed' ],
				'billing_email' => (string) $order->get_billing_email(),
				'exclude'       => [ $order->get_id() ],
				'date_created'  => '>=' . $since,
			],
		);
		return is_array( $found ) && ! empty( $found );
	}

	/**
	 * Step 1 delay in seconds, clamped below the WooCommerce stock hold.
	 *
	 * @return int
	 */
	private function step1_delay_seconds(): int {
		$delay = max( 1, (int) $this->settings->get( 'recovery_step1_delay', 30 ) );
		$hold  = (int) get_option( 'woocommerce_hold_stock_minutes', 60 );
		if ( $hold > 0 ) {
			$delay = min( $delay, max( 1, $hold - 5 ) );
		}
		return $delay * MINUTE_IN_SECONDS;
	}
}
