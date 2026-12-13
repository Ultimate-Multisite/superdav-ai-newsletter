<?php
/**
 * Cart restore endpoint and recovered-order attribution.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use WC_Order;

/**
 * Handles `?sd_ai_recover=<token>`: refills the cart from the original order,
 * pre-fills billing, applies the coupon, and redirects to checkout.
 *
 * The token reveals nothing about the order or the customer.
 */
final class CartRestore {

	/**
	 * Query var carrying the token.
	 */
	public const QUERY_VAR = 'sd_ai_recover';

	/**
	 * WooCommerce session key holding the original order ID.
	 */
	private const SESSION_KEY = 'sd_ai_recovered_from';

	/**
	 * WooCommerce session key holding the abandoned-cart row ID restored from.
	 */
	private const CART_SESSION_KEY = 'sd_ai_cart_recovered_from';

	/**
	 * Abandoned-cart repository (cart-snapshot tokens).
	 *
	 * @var AbandonedCartRepository|null
	 */
	private ?AbandonedCartRepository $carts;

	/**
	 * Constructor.
	 *
	 * @param AbandonedCartRepository|null $carts Abandoned-cart repository; null disables cart-snapshot tokens.
	 */
	public function __construct( ?AbandonedCartRepository $carts = null ) {
		$this->carts = $carts;
	}

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', [ $this, 'maybe_restore' ], 5 );
		add_action( 'woocommerce_checkout_order_processed', [ $this, 'on_classic_checkout' ], 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', [ $this, 'attribute' ], 10, 1 );
	}

	/**
	 * Build the restore URL for a token.
	 *
	 * @param string $token Order recovery token.
	 * @return string
	 */
	public static function url( string $token ): string {
		return add_query_arg( self::QUERY_VAR, rawurlencode( $token ), home_url( '/' ) );
	}

	/**
	 * Classic checkout attribution hook.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function on_classic_checkout( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order ) {
			$this->attribute( $order );
		}
	}

	/**
	 * Mark a new order as recovered from the original order, when the shopper came via a restore link.
	 *
	 * @param mixed $order New order.
	 * @return void
	 */
	public function attribute( $order ): void {
		if ( ! $order instanceof WC_Order || ! function_exists( 'WC' ) || ! WC()->session ) {
			return;
		}
		$this->attribute_cart( $order );

		$from = (int) WC()->session->get( self::SESSION_KEY );
		if ( $from <= 0 || $from === $order->get_id() ) {
			return;
		}
		$order->update_meta_data( RecoveryScheduler::META_RECOVERED_FROM, $from );
		$order->save();
		WC()->session->set( self::SESSION_KEY, null );
	}

	/**
	 * Mark a new order as recovered from an abandoned cart, when the shopper came via a cart restore link.
	 *
	 * @param WC_Order $order New order.
	 * @return void
	 */
	private function attribute_cart( WC_Order $order ): void {
		$row_id = (int) WC()->session->get( self::CART_SESSION_KEY );
		if ( $row_id <= 0 || null === $this->carts ) {
			return;
		}
		$order->update_meta_data( RecoveryScheduler::META_CART_RECOVERED_FROM, $row_id );
		$order->save();
		$this->carts->stop( $row_id, 'recovered', 'order placed' );
		WC()->session->set( self::CART_SESSION_KEY, null );
	}

	/**
	 * Handle a restore request.
	 *
	 * @return void
	 */
	public function maybe_restore(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-authenticated, email link.
		if ( empty( $_GET[ self::QUERY_VAR ] ) || ! function_exists( 'WC' ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY_VAR ] ) );

		if ( 0 === strpos( $token, AbandonedCartRepository::TOKEN_PREFIX ) ) {
			$this->restore_cart_snapshot( $token );
			return;
		}

		$order = RecoveryScheduler::find_order_by_token( $token );

		if ( ! $order || 'trash' === $order->get_status() || ! WC()->cart || ! WC()->customer || ! WC()->session ) {
			wp_safe_redirect( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) );
			exit;
		}

		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		WC()->cart->empty_cart();
		$added = $this->refill_cart( $order );
		$this->prefill_billing( $order );

		$code = (string) $order->get_meta( RecoveryScheduler::META_COUPON );
		if ( '' !== $code && $added > 0 ) {
			WC()->cart->apply_coupon( $code );
		}

		WC()->session->set( self::SESSION_KEY, $order->get_id() );
		$order->add_order_note(
			sprintf(
				/* translators: %d: number of items restored */
				__( 'AI Newsletter recovery: restore link opened, %d item line(s) restored to cart.', 'superdav-ai-newsletter' ),
				$added,
			),
		);

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Restore a cart from an abandoned-cart snapshot and redirect to checkout.
	 *
	 * @param string $token Cart-snapshot token.
	 * @return void
	 */
	private function restore_cart_snapshot( string $token ): void {
		$row   = null !== $this->carts ? $this->carts->find_by_token( $token ) : null;
		$items = $row ? AbandonedCartRepository::items( $row ) : [];

		if ( ! $row || 'active' !== $row->status || empty( $items ) || ! WC()->cart || ! WC()->customer || ! WC()->session ) {
			wp_safe_redirect( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) );
			exit;
		}

		if ( ! WC()->session->has_session() ) {
			WC()->session->set_customer_session_cookie( true );
		}

		WC()->cart->empty_cart();
		$added = 0;
		foreach ( $items as $line ) {
			$product = wc_get_product( $line['variation_id'] > 0 ? $line['variation_id'] : $line['product_id'] );
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}
			if ( false !== WC()->cart->add_to_cart( $line['product_id'], $line['qty'], $line['variation_id'], $line['variation'] ) ) {
				++$added;
			}
		}

		$customer = WC()->customer;
		$customer->set_billing_email( (string) $row->email );
		if ( '' !== (string) $row->first_name ) {
			$customer->set_billing_first_name( (string) $row->first_name );
		}
		$customer->save();

		if ( '' !== (string) $row->coupon && $added > 0 ) {
			WC()->cart->apply_coupon( (string) $row->coupon );
		}

		// Keep one live row per email: the browser that opened the link owns the cart now.
		$this->carts->adopt_session( (int) $row->id, substr( (string) WC()->session->get_customer_id(), 0, 64 ) );
		WC()->session->set( self::CART_SESSION_KEY, (int) $row->id );

		wp_safe_redirect( wc_get_checkout_url() );
		exit;
	}

	/**
	 * Re-add in-stock, purchasable items.
	 *
	 * @param WC_Order $order Original order.
	 * @return int Number of lines added.
	 */
	private function refill_cart( WC_Order $order ): int {
		$added = 0;
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof \WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$qty     = max( 1, (int) $item->get_quantity() );
			if ( ! $product || ! $product->is_purchasable() || ! $product->is_in_stock() ) {
				continue;
			}

			$variation_id = (int) $item->get_variation_id();
			$variation    = $variation_id > 0 && method_exists( $product, 'get_variation_attributes' ) ? (array) $product->get_variation_attributes() : [];
			$product_id   = $variation_id > 0 ? (int) $product->get_parent_id() : (int) $product->get_id();

			if ( false !== WC()->cart->add_to_cart( $product_id, $qty, $variation_id, $variation ) ) {
				++$added;
			}
		}
		return $added;
	}

	/**
	 * Pre-fill the shopper's billing details from the original order.
	 *
	 * @param WC_Order $order Original order.
	 * @return void
	 */
	private function prefill_billing( WC_Order $order ): void {
		$customer = WC()->customer;
		$fields   = [
			'first_name' => $order->get_billing_first_name(),
			'last_name'  => $order->get_billing_last_name(),
			'company'    => $order->get_billing_company(),
			'address_1'  => $order->get_billing_address_1(),
			'address_2'  => $order->get_billing_address_2(),
			'city'       => $order->get_billing_city(),
			'state'      => $order->get_billing_state(),
			'postcode'   => $order->get_billing_postcode(),
			'country'    => $order->get_billing_country(),
			'phone'      => $order->get_billing_phone(),
			'email'      => $order->get_billing_email(),
		];
		foreach ( $fields as $key => $value ) {
			$setter = 'set_billing_' . $key;
			if ( is_callable( [ $customer, $setter ] ) ) {
				$customer->$setter( (string) $value );
			}
		}
		$customer->save();
	}
}
