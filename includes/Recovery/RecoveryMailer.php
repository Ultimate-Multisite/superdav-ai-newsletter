<?php
/**
 * Builds and sends recovery emails.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use SdAiNewsletter\Core\Settings;
use WC_Order;

/**
 * Renders recovery templates, wraps them in the WooCommerce email layout and
 * sends through `WC()->mailer()` (and therefore `wp_mail`).
 */
final class RecoveryMailer {

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Copy generator.
	 *
	 * @var RecoveryCopy
	 */
	private RecoveryCopy $copy;

	/**
	 * Coupon issuer.
	 *
	 * @var CouponIssuer
	 */
	private CouponIssuer $coupons;

	/**
	 * Constructor.
	 *
	 * @param Settings     $settings Settings repository.
	 * @param RecoveryCopy $copy     Copy generator.
	 * @param CouponIssuer $coupons  Coupon issuer.
	 */
	public function __construct( Settings $settings, RecoveryCopy $copy, CouponIssuer $coupons ) {
		$this->settings = $settings;
		$this->copy     = $copy;
		$this->coupons  = $coupons;
	}

	/**
	 * Send a recovery step for an order.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $step  Step number (1 or 2).
	 * @return bool True when the email was handed to wp_mail successfully.
	 */
	public function send( WC_Order $order, int $step ): bool {
		$token = (string) $order->get_meta( RecoveryScheduler::META_TOKEN );
		if ( '' === $token || ! function_exists( 'WC' ) ) {
			$order->add_order_note( __( 'AI Newsletter recovery: send skipped (missing token or WooCommerce mailer).', 'superdav-ai-newsletter' ) );
			return false;
		}

		$args = [
			'step'       => $step,
			'first_name' => (string) $order->get_billing_first_name(),
			'paragraph'  => $this->copy->paragraph( $order, $step ),
			'items'      => $this->items( $order ),
			'signature'  => $this->signature(),
			'pay_url'    => $order->get_checkout_payment_url(),
			'restore'    => CartRestore::url( $token ),
			'coupon'     => '',
			'percent'    => 0,
			'unsub_url'  => Unsubscribe::url( $token ),
			'address'    => $this->store_address(),
		];

		if ( 2 === $step ) {
			$args['coupon']  = $this->coupons->issue_for( $order );
			$args['percent'] = (int) $this->settings->get( 'recovery_coupon_percent', 10 );
		}

		$subject = 1 === $step
			? __( 'Did your payment go through?', 'superdav-ai-newsletter' )
			: __( 'Your order is still waiting for you', 'superdav-ai-newsletter' );
		/**
		 * Filter the recovery email subject. Subjects are never AI-generated.
		 *
		 * @param string   $subject Subject.
		 * @param WC_Order $order   Order.
		 * @param int      $step    Step number.
		 */
		$subject = (string) apply_filters( 'sd_ai_newsletter_recovery_subject', $subject, $order, $step );

		$content = $this->render_template( $step, $args );
		$mailer  = WC()->mailer();
		$html    = $mailer->wrap_message( $subject, $content );

		$sent = (bool) $mailer->send( (string) $order->get_billing_email(), $subject, $html );

		if ( ! $sent ) {
			/* translators: %d: step number */
			$order->add_order_note( sprintf( __( 'AI Newsletter recovery: step %d email failed to send.', 'superdav-ai-newsletter' ), $step ) );
			return false;
		}

		$order->update_meta_data( RecoveryScheduler::META_STEP, $step );
		$order->update_meta_data( RecoveryScheduler::META_SENT_PREFIX . $step, time() );
		$order->save();

		$note = sprintf(
			/* translators: 1: step number, 2: coupon note */
			__( 'AI Newsletter recovery: step %1$d email sent%2$s.', 'superdav-ai-newsletter' ),
			$step,
			'' !== $args['coupon'] ? ' ' . sprintf(
				/* translators: %s: coupon code */
				__( '(coupon %s)', 'superdav-ai-newsletter' ),
				$args['coupon'],
			) : '',
		);
		$order->add_order_note( $note );

		return true;
	}

	/**
	 * Item list (name and quantity only, no prices).
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array{name:string,qty:int}>
	 */
	private function items( WC_Order $order ): array {
		$out = [];
		foreach ( $order->get_items() as $item ) {
			$out[] = [
				'name' => (string) $item->get_name(),
				'qty'  => (int) $item->get_quantity(),
			];
		}
		return $out;
	}

	/**
	 * Signature text.
	 *
	 * @return string
	 */
	private function signature(): string {
		$signature = trim( (string) $this->settings->get( 'recovery_signature', '' ) );
		return '' !== $signature ? $signature : (string) get_bloginfo( 'name' );
	}

	/**
	 * Store postal address from WooCommerce settings.
	 *
	 * @return string
	 */
	private function store_address(): string {
		$countries = WC()->countries;
		$parts     = array_filter(
			[
				(string) get_bloginfo( 'name' ),
				(string) $countries->get_base_address(),
				(string) $countries->get_base_address_2(),
				(string) $countries->get_base_city(),
				(string) $countries->get_base_state(),
				(string) $countries->get_base_postcode(),
				(string) $countries->get_base_country(),
			],
			static fn( string $part ): bool => '' !== $part,
		);
		return implode( ', ', $parts );
	}

	/**
	 * Render a step template to a string.
	 *
	 * @param int                  $step Step number.
	 * @param array<string, mixed> $args Template arguments.
	 * @return string
	 */
	private function render_template( int $step, array $args ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $args is read by the included template.
		$file = SD_AI_NEWSLETTER_DIR . '/templates/recovery/step-' . $step . '.php';
		/**
		 * Filter the recovery template path (allows theme/site overrides).
		 *
		 * @param string $file Template path.
		 * @param int    $step Step number.
		 */
		$file = (string) apply_filters( 'sd_ai_newsletter_recovery_template', $file, $step );

		ob_start();
		if ( is_readable( $file ) ) {
			include $file;
		}
		return (string) ob_get_clean();
	}
}
