<?php
/**
 * AI paragraph for recovery emails, with guardrail and static fallback.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

use SdAiNewsletter\Cache\PersonalizationCache;
use SdAiNewsletter\Core\AiClient;
use SdAiNewsletter\Core\Settings;
use WC_Order;

/**
 * Generates the single AI-written paragraph. Subject, links, items and coupon
 * are never AI-generated.
 */
final class RecoveryCopy {

	/**
	 * Maximum accepted paragraph length.
	 */
	public const MAX_LENGTH = 450;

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
	 * Cache.
	 *
	 * @var PersonalizationCache
	 */
	private PersonalizationCache $cache;

	/**
	 * Constructor.
	 *
	 * @param Settings             $settings  Settings repository.
	 * @param AiClient             $ai_client AI client.
	 * @param PersonalizationCache $cache     Cache.
	 */
	public function __construct( Settings $settings, AiClient $ai_client, PersonalizationCache $cache ) {
		$this->settings  = $settings;
		$this->ai_client = $ai_client;
		$this->cache     = $cache;
	}

	/**
	 * Paragraph for an order and step. Always returns plain text.
	 *
	 * @param WC_Order $order Order.
	 * @param int      $step  Step number.
	 * @return string
	 */
	public function paragraph( WC_Order $order, int $step ): string {
		return $this->complete(
			(string) $this->settings->get( 'recovery_fallback_paragraph', '' ),
			(string) $this->settings->get( 'recovery_system_prompt', '' ),
			$this->build_prompt( $order ),
			'recovery',
			$order->get_id(),
			(int) $order->get_customer_id(),
			$step,
		);
	}

	/**
	 * Paragraph for an abandoned-cart row and step. Always returns plain text.
	 *
	 * @param object $row  Abandoned-cart row.
	 * @param int    $step Step number (1-3).
	 * @return string
	 */
	public function cart_paragraph( object $row, int $step ): string {
		return $this->complete(
			(string) $this->settings->get( 'cart_fallback_paragraph', '' ),
			(string) $this->settings->get( 'cart_system_prompt', '' ),
			$this->build_cart_prompt( $row, $step ),
			'recovery_cart',
			(int) $row->id,
			0,
			$step,
		);
	}

	/**
	 * Shared generate, guardrail, cache and fallback flow.
	 *
	 * @param string $fallback      Static fallback paragraph.
	 * @param string $system        System prompt.
	 * @param string $prompt        User prompt.
	 * @param string $provider      Cache provider key.
	 * @param int    $campaign_id   Cache campaign ID (order or cart row).
	 * @param int    $subscriber_id Cache subscriber ID.
	 * @param int    $step          Step number.
	 * @return string
	 */
	private function complete( string $fallback, string $system, string $prompt, string $provider, int $campaign_id, int $subscriber_id, int $step ): string {
		if ( ! $this->ai_client->is_available() ) {
			return $fallback;
		}

		$key = $this->cache->key(
			$provider,
			$campaign_id,
			$subscriber_id,
			'step' . $step,
			md5( $system . "\n" . $prompt ),
		);

		$cached = $this->cache->get( $key );
		if ( null !== $cached && self::is_acceptable( $cached ) ) {
			return $cached;
		}

		$result = $this->ai_client->generate_text( $prompt, $system, [ 'max_output_tokens' => 200 ] );
		if ( is_wp_error( $result ) ) {
			return $fallback;
		}

		$text = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( $result ) ) );
		if ( ! self::is_acceptable( $text ) ) {
			return $fallback;
		}

		$this->cache->set( $key, $text );
		return $text;
	}

	/**
	 * Guardrail: reject output with digits, currency, percent, URLs, offer words or excess length.
	 *
	 * @param string $text Candidate paragraph.
	 * @return bool
	 */
	public static function is_acceptable( string $text ): bool {
		$text = trim( $text );
		if ( '' === $text || mb_strlen( $text ) > self::MAX_LENGTH ) {
			return false;
		}
		if ( preg_match( '/[\d$%]/u', $text ) ) {
			return false;
		}
		if ( preg_match( '#https?:|www\.|://|\b[a-z0-9-]+\.(?:com|net|org|io|co|shop|store)\b#i', $text ) ) {
			return false;
		}
		return 1 !== preg_match( '/\b(?:discounts?|coupons?|free|sale|off)\b/i', $text );
	}

	/**
	 * Build the user prompt from untrusted order data.
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	private function build_prompt( WC_Order $order ): string {
		$items = [];
		foreach ( $order->get_items() as $item ) {
			$items[] = self::clean( (string) $item->get_name(), 80 );
		}

		return sprintf(
			"Write the paragraph for this shopper.\n\nFirst name: %s\nItems in the order: %s\nStore name: %s\nStore tagline: %s",
			self::clean( (string) $order->get_billing_first_name(), 40 ) ?: 'there', // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			implode( '; ', array_slice( array_filter( $items ), 0, 8 ) ),
			self::clean( (string) get_bloginfo( 'name' ), 80 ),
			self::clean( (string) get_bloginfo( 'description' ), 120 ),
		);
	}

	/**
	 * Build the user prompt for an abandoned cart from untrusted snapshot data.
	 *
	 * @param object $row  Abandoned-cart row.
	 * @param int    $step Step number (1-3).
	 * @return string
	 */
	private function build_cart_prompt( object $row, int $step ): string {
		$guidance = [
			1 => 'Step guidance: a gentle reminder that the cart is saved and easy to pick up again. No offer.',
			2 => 'Step guidance: a friendly offer of help. Say shoppers often have questions about sizing, delivery or choosing between products and that they can simply reply to this email. Do not invent reviews or social proof.',
			3 => 'Step guidance: a last, low-pressure note that the cart is still saved. No offer.',
		];

		$items = [];
		foreach ( AbandonedCartRepository::items( $row ) as $line ) {
			$items[] = self::clean( $line['name'], 80 );
		}

		return sprintf(
			"Write the paragraph for this shopper.\n\n%s\nFirst name: %s\nItems in the cart: %s\nStore name: %s\nStore tagline: %s",
			$guidance[ $step ] ?? $guidance[1],
			self::clean( (string) $row->first_name, 40 ) ?: 'there', // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			implode( '; ', array_slice( array_filter( $items ), 0, 8 ) ),
			self::clean( (string) get_bloginfo( 'name' ), 80 ),
			self::clean( (string) get_bloginfo( 'description' ), 120 ),
		);
	}

	/**
	 * Strip control characters and tags, and cap length (prompt-injection hygiene).
	 *
	 * @param string $value Raw value.
	 * @param int    $max   Maximum length.
	 * @return string
	 */
	private static function clean( string $value, int $max ): string {
		$value = wp_strip_all_tags( $value );
		$value = (string) preg_replace( '/[\x00-\x1F\x7F]+/u', ' ', $value );
		return trim( mb_substr( $value, 0, $max ) );
	}
}
