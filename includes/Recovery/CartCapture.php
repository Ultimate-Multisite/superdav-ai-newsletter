<?php
/**
 * Checkout email capture for abandoned-cart recovery.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use SdAiNewsletter\Core\Settings;
use WC_Customer;
use WC_Order;

/**
 * Captures the shopper's email and a cart snapshot while they are on the
 * checkout page: a debounced script for the classic checkout and the Store API
 * `cart/update-customer` hook for the Checkout block. Also stops the sequence
 * the moment an order is placed or the cart is emptied.
 */
final class CartCapture {

	/**
	 * Classic-checkout AJAX action.
	 */
	public const AJAX_ACTION = 'sd_ai_cart_capture';

	/**
	 * Nonce action for the AJAX call.
	 */
	public const NONCE_ACTION = 'sd_ai_cart_capture';

	/**
	 * Settings repository.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Abandoned-cart repository.
	 *
	 * @var AbandonedCartRepository
	 */
	private AbandonedCartRepository $carts;

	/**
	 * Scheduler.
	 *
	 * @var RecoveryScheduler
	 */
	private RecoveryScheduler $scheduler;

	/**
	 * Constructor.
	 *
	 * @param Settings                $settings  Settings repository.
	 * @param AbandonedCartRepository $carts     Abandoned-cart repository.
	 * @param RecoveryScheduler       $scheduler Scheduler.
	 */
	public function __construct( Settings $settings, AbandonedCartRepository $carts, RecoveryScheduler $scheduler ) {
		$this->settings  = $settings;
		$this->carts     = $carts;
		$this->scheduler = $scheduler;
	}

	/**
	 * Whether capture is on: the recovery module and cart capture are both enabled.
	 *
	 * @return bool
	 */
	public function is_enabled(): bool {
		return (bool) $this->settings->get( 'recovery_enabled', false ) && (bool) $this->settings->get( 'cart_capture_enabled', false );
	}

	/**
	 * Register hooks. Registers nothing when capture is off.
	 *
	 * @return void
	 */
	public function register(): void {
		if ( ! $this->is_enabled() ) {
			return;
		}

		add_action( 'wp_enqueue_scripts', [ $this, 'enqueue' ] );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ $this, 'ajax_capture' ] );
		add_action( 'wp_ajax_nopriv_' . self::AJAX_ACTION, [ $this, 'ajax_capture' ] );
		add_action( 'woocommerce_store_api_cart_update_customer_from_request', [ $this, 'on_store_api_customer' ], 10, 1 );
		add_filter( 'render_block_woocommerce/checkout-contact-information-block', [ $this, 'append_notice_to_block' ], 10, 1 );
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'on_classic_order' ], 5, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'on_order' ], 5, 1 );
		add_action( 'woocommerce_cart_item_removed', [ $this, 'on_item_removed' ] );
	}

	/**
	 * Enqueue the classic-checkout capture script.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( ! function_exists( 'is_checkout' ) || ! is_checkout() || is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
			return;
		}

		wp_enqueue_script(
			'sd-ai-cart-capture',
			SD_AI_NEWSLETTER_URL . 'assets/js/cart-capture.js',
			[],
			SD_AI_NEWSLETTER_VERSION,
			[
				'in_footer' => true,
				'strategy'  => 'defer',
			],
		);
		wp_localize_script(
			'sd-ai-cart-capture',
			'sdAiCartCapture',
			[
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'action'       => self::AJAX_ACTION,
				'nonce'        => wp_create_nonce( self::NONCE_ACTION ),
				'notice'       => $this->notice_text(),
				'privacyUrl'   => $this->privacy_url(),
				'privacyLabel' => __( 'Privacy policy', 'superdav-ai-newsletter' ),
			],
		);
	}

	/**
	 * Append the capture notice below the Checkout block's contact section.
	 *
	 * @param mixed $content Rendered block HTML.
	 * @return string
	 */
	public function append_notice_to_block( $content ): string {
		$html = '<p class="sd-ai-cart-notice" style="font-size:0.85em;opacity:0.8;">' . esc_html( $this->notice_text() );
		$url  = $this->privacy_url();
		if ( '' !== $url ) {
			$html .= ' <a href="' . esc_url( $url ) . '">' . esc_html__( 'Privacy policy', 'superdav-ai-newsletter' ) . '</a>';
		}
		return (string) $content . $html . '</p>';
	}

	/**
	 * Classic checkout AJAX handler.
	 *
	 * @return void
	 */
	public function ajax_capture(): void {
		if ( ! check_ajax_referer( self::NONCE_ACTION, 'nonce', false ) ) {
			wp_send_json_error( null, 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( (string) $_POST['email'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified above.
		$first = isset( $_POST['first_name'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['first_name'] ) ) : '';

		// The response never reveals whether anything was stored.
		$this->capture( $email, $first );
		wp_send_json_success();
	}

	/**
	 * Store API (Checkout block) customer update.
	 *
	 * @param mixed $customer Customer after the request was applied.
	 * @return void
	 */
	public function on_store_api_customer( $customer ): void {
		if ( ! $customer instanceof WC_Customer ) {
			return;
		}
		$this->capture( (string) $customer->get_billing_email(), (string) $customer->get_billing_first_name() );
	}

	/**
	 * Capture an email and the current cart for the current session.
	 *
	 * @param string $email      Email address as typed.
	 * @param string $first_name First name, may be empty.
	 * @return bool True when a row was created or updated.
	 */
	public function capture( string $email, string $first_name ): bool {
		if ( ! $this->is_enabled() || ! function_exists( 'WC' ) || ! WC()->cart || ! WC()->session ) {
			return false;
		}

		$email = strtolower( trim( $email ) );
		if ( '' === $email || strlen( $email ) > 190 || ! is_email( $email ) || Unsubscribe::is_unsubscribed( $email ) ) {
			return false;
		}
		if ( is_user_logged_in() && Unsubscribe::is_unsubscribed( (string) wp_get_current_user()->user_email ) ) {
			return false;
		}

		/**
		 * Filter whether an email may be captured for abandoned-cart recovery.
		 *
		 * Use it to honour a site's own consent or opt-out records.
		 *
		 * @param bool   $allowed Whether capture is allowed.
		 * @param string $email   Lower-cased email address.
		 * @param int    $user_id Current user ID (0 for guests).
		 */
		if ( ! (bool) apply_filters( 'sd_ai_newsletter_cart_capture_allowed', true, $email, get_current_user_id() ) ) {
			return false;
		}

		$session_key = $this->session_key();
		if ( '' === $session_key ) {
			return false;
		}

		if ( WC()->cart->is_empty() ) {
			$this->carts->stop_active_by_session( $session_key, 'stopped', 'cart emptied' );
			return false;
		}

		$id = $this->carts->upsert(
			$session_key,
			$email,
			self::clean_name( $first_name ),
			$this->snapshot(),
			(float) WC()->cart->get_total( 'edit' ),
			(float) WC()->cart->get_subtotal(),
		);
		if ( $id <= 0 ) {
			return false;
		}

		$this->scheduler->schedule_cart( $id );
		return true;
	}

	/**
	 * Classic checkout order hook.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function on_classic_order( $order_id ): void {
		$this->on_order( wc_get_order( (int) $order_id ) );
	}

	/**
	 * An order was placed: stop every active cart sequence for this session or email.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	public function on_order( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$this->carts->stop_active_by_session_or_email( $this->session_key(), (string) $order->get_billing_email(), 'ordered', 'order placed' );
	}

	/**
	 * A cart line was removed: stop the sequence when the cart is now empty.
	 *
	 * @return void
	 */
	public function on_item_removed(): void {
		if ( function_exists( 'WC' ) && WC()->cart && WC()->cart->is_empty() ) {
			$session_key = $this->session_key();
			if ( '' !== $session_key ) {
				$this->carts->stop_active_by_session( $session_key, 'stopped', 'cart emptied' );
			}
		}
	}

	/**
	 * Notice text shown under the email field.
	 *
	 * @return string
	 */
	private function notice_text(): string {
		return __( "We'll save your cart and may email you about it.", 'superdav-ai-newsletter' );
	}

	/**
	 * Privacy policy URL when linking is enabled and a policy page is set.
	 *
	 * @return string
	 */
	private function privacy_url(): string {
		if ( ! $this->settings->get( 'cart_notice_privacy_link', true ) ) {
			return '';
		}
		return function_exists( 'get_privacy_policy_url' ) ? (string) get_privacy_policy_url() : '';
	}

	/**
	 * WooCommerce session key for the current shopper, creating the session cookie when needed.
	 *
	 * @return string
	 */
	private function session_key(): string {
		if ( ! function_exists( 'WC' ) || ! WC()->session ) {
			return '';
		}
		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}
		return substr( (string) WC()->session->get_customer_id(), 0, 64 );
	}

	/**
	 * Cart snapshot: product/variation IDs, quantity, variation attributes and name.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function snapshot(): array {
		$out = [];
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = $line['data'] ?? null;
			$out[]   = [
				'product_id'   => (int) ( $line['product_id'] ?? 0 ),
				'variation_id' => (int) ( $line['variation_id'] ?? 0 ),
				'qty'          => max( 1, (int) ( $line['quantity'] ?? 1 ) ),
				'variation'    => array_map( 'strval', (array) ( $line['variation'] ?? [] ) ),
				'name'         => is_object( $product ) && method_exists( $product, 'get_name' ) ? mb_substr( wp_strip_all_tags( (string) $product->get_name() ), 0, 120 ) : '',
			];
		}
		return $out;
	}

	/**
	 * Clean a first name for storage and prompts.
	 *
	 * @param string $name Raw name.
	 * @return string
	 */
	private static function clean_name( string $name ): string {
		$name = wp_strip_all_tags( $name );
		$name = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $name );
		return trim( mb_substr( $name, 0, 100 ) );
	}
}
