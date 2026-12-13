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
	 * Abandoned-cart repository (cart sequence only).
	 *
	 * @var AbandonedCartRepository|null
	 */
	private ?AbandonedCartRepository $carts;

	/**
	 * Constructor.
	 *
	 * @param Settings                     $settings Settings repository.
	 * @param RecoveryCopy                 $copy     Copy generator.
	 * @param CouponIssuer                 $coupons  Coupon issuer.
	 * @param AbandonedCartRepository|null $carts    Abandoned-cart repository.
	 */
	public function __construct( Settings $settings, RecoveryCopy $copy, CouponIssuer $coupons, ?AbandonedCartRepository $carts = null ) {
		$this->settings = $settings;
		$this->copy     = $copy;
		$this->coupons  = $coupons;
		$this->carts    = $carts;
	}

	/**
	 * Send an abandoned-cart step. All three steps are marketing emails with a
	 * restore link, the store postal address and an unsubscribe link; only step
	 * 3 may carry a coupon.
	 *
	 * @param object $row  Abandoned-cart row.
	 * @param int    $step Step number (1-3).
	 * @return bool True when the email was handed to wp_mail successfully.
	 */
	public function send_cart( object $row, int $step ): bool {
		$email = (string) $row->email;
		if ( null === $this->carts || $step < 1 || $step > 3 || ! is_email( $email ) || ! function_exists( 'WC' ) ) {
			return false;
		}

		$args = [
			'step'       => $step,
			'first_name' => (string) $row->first_name,
			'paragraph'  => $this->copy->cart_paragraph( $row, $step ),
			'items'      => array_map(
				static fn( array $line ): array => [
					'name' => $line['name'],
					'qty'  => $line['qty'],
				],
				AbandonedCartRepository::items( $row ),
			),
			'signature'  => $this->signature(),
			'restore'    => CartRestore::url( (string) $row->token ),
			'coupon'     => '',
			'percent'    => 0,
			'unsub_url'  => Unsubscribe::url( (string) $row->token ),
			'address'    => $this->store_address(),
		];

		if ( 3 === $step ) {
			$args['coupon']  = $this->coupons->issue_for_cart( $row );
			$args['percent'] = (int) $this->settings->get( 'recovery_coupon_percent', 10 );
			if ( '' !== $args['coupon'] && (string) $row->coupon !== $args['coupon'] ) {
				$this->carts->set_coupon( (int) $row->id, $args['coupon'] );
			}
		}

		$subjects = [
			1 => __( 'You left something in your cart', 'superdav-ai-newsletter' ),
			2 => __( 'Can we help with your cart?', 'superdav-ai-newsletter' ),
			3 => __( 'Your cart is still saved', 'superdav-ai-newsletter' ),
		];
		/**
		 * Filter the abandoned-cart email subject. Subjects are never AI-generated.
		 *
		 * @param string $subject Subject.
		 * @param object $row     Abandoned-cart row.
		 * @param int    $step    Step number.
		 */
		$subject = (string) apply_filters( 'sd_ai_newsletter_cart_subject', $subjects[ $step ], $row, $step );

		$mailer  = WC()->mailer();
		$html    = $mailer->wrap_message( $subject, $this->render_template( 'cart-' . $step, $step, $args ) );
		$headers = "Content-Type: text/html\r\n";
		$reply   = (string) get_option( 'woocommerce_email_from_address', '' );
		$reply   = is_email( $reply ) ? $reply : (string) get_option( 'admin_email', '' );
		if ( is_email( $reply ) ) {
			$headers .= 'Reply-To: ' . $reply . "\r\n";
		}

		if ( ! (bool) $mailer->send( $email, $subject, $html, $headers ) ) {
			return false;
		}

		$this->carts->mark_sent( (int) $row->id, $step );
		return true;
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

		$content = $this->render_template( 'step-' . $step, $step, $args );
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
	 * @param string               $name Template basename without extension (`step-1`, `cart-2`).
	 * @param int                  $step Step number.
	 * @param array<string, mixed> $args Template arguments.
	 * @return string
	 */
	private function render_template( string $name, int $step, array $args ): string { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- $args is read by the included template.
		$file = SD_AI_NEWSLETTER_DIR . '/templates/recovery/' . $name . '.php';
		/**
		 * Filter the recovery template path (allows theme/site overrides).
		 *
		 * @param string $file Template path.
		 * @param int    $step Step number.
		 * @param string $name Template basename (`step-1`, `cart-2`).
		 */
		$file = (string) apply_filters( 'sd_ai_newsletter_recovery_template', $file, $step, $name );

		ob_start();
		if ( is_readable( $file ) ) {
			include $file;
		}
		return (string) ob_get_clean();
	}
}
