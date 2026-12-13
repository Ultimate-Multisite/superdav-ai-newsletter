<?php
/**
 * Per-site unsubscribe list for recovery emails.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

/**
 * Stores HMAC hashes of unsubscribed email addresses (no plaintext PII) in a
 * per-site option, and serves the `?sd_ai_unsub=<token>` endpoint.
 */
final class Unsubscribe {

	/**
	 * Option holding unsubscribed email hashes.
	 */
	public const OPTION = 'sd_ai_newsletter_recovery_unsub';

	/**
	 * Query var carrying the order token.
	 */
	public const QUERY_VAR = 'sd_ai_unsub';

	/**
	 * Register the endpoint.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', [ $this, 'maybe_handle' ], 5 );
	}

	/**
	 * Build the unsubscribe URL for an order token.
	 *
	 * @param string $token Order recovery token.
	 * @return string
	 */
	public static function url( string $token ): string {
		return add_query_arg( self::QUERY_VAR, rawurlencode( $token ), home_url( '/' ) );
	}

	/**
	 * Whether an email address is unsubscribed on this site.
	 *
	 * @param string $email Email address.
	 * @return bool
	 */
	public static function is_unsubscribed( string $email ): bool {
		$list = get_option( self::OPTION, [] );
		return is_array( $list ) && in_array( self::hash( $email ), $list, true );
	}

	/**
	 * Add an email address to the unsubscribe list.
	 *
	 * @param string $email Email address.
	 * @return void
	 */
	public static function add( string $email ): void {
		$list = get_option( self::OPTION, [] );
		$list = is_array( $list ) ? $list : [];
		$hash = self::hash( $email );
		if ( ! in_array( $hash, $list, true ) ) {
			$list[] = $hash;
			update_option( self::OPTION, $list, false );
		}
	}

	/**
	 * Handle an unsubscribe request.
	 *
	 * @return void
	 */
	public function maybe_handle(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Token-authenticated, email link.
		if ( empty( $_GET[ self::QUERY_VAR ] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$token = sanitize_text_field( wp_unslash( (string) $_GET[ self::QUERY_VAR ] ) );

		if ( 0 === strpos( $token, AbandonedCartRepository::TOKEN_PREFIX ) ) {
			$this->handle_cart_token( $token );
			return;
		}

		$order = RecoveryScheduler::find_order_by_token( $token );

		if ( ! $order ) {
			wp_die(
				esc_html__( 'This unsubscribe link is no longer valid.', 'superdav-ai-newsletter' ),
				esc_html__( 'Unsubscribe', 'superdav-ai-newsletter' ),
				[ 'response' => 200 ],
			);
			return;
		}

		$email = (string) $order->get_billing_email();
		if ( '' !== $email ) {
			self::add( $email );
			$order->add_order_note( __( 'AI Newsletter recovery: customer unsubscribed from recovery emails.', 'superdav-ai-newsletter' ) );
		}

		wp_die(
			esc_html__( 'You have been unsubscribed. You will not receive further order reminder emails from this store.', 'superdav-ai-newsletter' ),
			esc_html__( 'Unsubscribed', 'superdav-ai-newsletter' ),
			[ 'response' => 200 ],
		);
	}

	/**
	 * Unsubscribe via an abandoned-cart token: add the email to the shared list and stop the cart.
	 *
	 * @param string $token Cart-snapshot token.
	 * @return void
	 */
	private function handle_cart_token( string $token ): void {
		$carts = new AbandonedCartRepository();
		$row   = $carts->find_by_token( $token );

		if ( ! $row ) {
			wp_die(
				esc_html__( 'This unsubscribe link is no longer valid.', 'superdav-ai-newsletter' ),
				esc_html__( 'Unsubscribe', 'superdav-ai-newsletter' ),
				[ 'response' => 200 ],
			);
			return;
		}

		self::add( (string) $row->email );
		$carts->stop( (int) $row->id, 'stopped', 'email unsubscribed' );

		wp_die(
			esc_html__( 'You have been unsubscribed. You will not receive further cart or order reminder emails from this store.', 'superdav-ai-newsletter' ),
			esc_html__( 'Unsubscribed', 'superdav-ai-newsletter' ),
			[ 'response' => 200 ],
		);
	}

	/**
	 * Hash an email address.
	 *
	 * @param string $email Email address.
	 * @return string
	 */
	private static function hash( string $email ): string {
		return hash_hmac( 'sha256', strtolower( trim( $email ) ), wp_salt( 'auth' ) );
	}
}
