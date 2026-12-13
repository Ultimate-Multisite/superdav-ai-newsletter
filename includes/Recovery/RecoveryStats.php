<?php
/**
 * Order recovery statistics.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

/**
 * Counts recovery emails sent and revenue recovered over the last 90 days,
 * for both order recovery and abandoned-cart recovery. Abandoned-cart rows are
 * deleted 30 days after last activity, so their captured/sent counts cover at
 * most the retention window; recovered revenue comes from order meta and is kept.
 *
 * Uses wc_get_orders() and order meta only (HPOS compatible).
 */
final class RecoveryStats {

	/**
	 * Look-back window in days.
	 */
	private const DAYS = 90;

	/**
	 * Summary for the settings page.
	 *
	 * @return array{sent_1:int,sent_2:int,recovered:int,revenue:float,cart_captured:int,cart_sent_1:int,cart_sent_2:int,cart_sent_3:int,cart_recovered:int,cart_revenue:float}
	 */
	public function summary(): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return [
				'sent_1'         => 0,
				'sent_2'         => 0,
				'recovered'      => 0,
				'revenue'        => 0.0,
				'cart_captured'  => 0,
				'cart_sent_1'    => 0,
				'cart_sent_2'    => 0,
				'cart_sent_3'    => 0,
				'cart_recovered' => 0,
				'cart_revenue'   => 0.0,
			];
		}

		$since = time() - ( self::DAYS * DAY_IN_SECONDS );

		$recovered = $this->recovered_orders( RecoveryScheduler::META_RECOVERED_FROM, $since );
		$carts     = new AbandonedCartRepository();
		$cart_won  = $this->recovered_orders( RecoveryScheduler::META_CART_RECOVERED_FROM, $since );

		return [
			'sent_1'         => $this->count_sent( 1, $since ),
			'sent_2'         => $this->count_sent( 2, $since ),
			'recovered'      => $recovered['count'],
			'revenue'        => $recovered['revenue'],
			'cart_captured'  => $carts->count_captured( $since ),
			'cart_sent_1'    => $carts->count_sent( 1, $since ),
			'cart_sent_2'    => $carts->count_sent( 2, $since ),
			'cart_sent_3'    => $carts->count_sent( 3, $since ),
			'cart_recovered' => $cart_won['count'],
			'cart_revenue'   => $cart_won['revenue'],
		];
	}

	/**
	 * Paid orders carrying a recovery attribution meta key.
	 *
	 * @param string $meta_key Order meta key.
	 * @param int    $since    Unix timestamp.
	 * @return array{count:int,revenue:float}
	 */
	private function recovered_orders( string $meta_key, int $since ): array {
		$count   = 0;
		$revenue = 0.0;
		$orders  = wc_get_orders(
			[
				'limit'        => -1,
				'status'       => [ 'processing', 'completed' ],
				'date_created' => '>' . $since,
				'meta_key'     => $meta_key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			],
		);
		foreach ( $orders as $order ) {
			++$count;
			$revenue += (float) $order->get_total();
		}
		return [
			'count'   => $count,
			'revenue' => $revenue,
		];
	}

	/**
	 * Count orders that received a given step since a timestamp.
	 *
	 * @param int $step  Step number.
	 * @param int $since Unix timestamp.
	 * @return int
	 */
	private function count_sent( int $step, int $since ): int {
		$ids = wc_get_orders(
			[
				'limit'        => -1,
				'return'       => 'ids',
				'status'       => array_keys( wc_get_order_statuses() ),
				'meta_key'     => RecoveryScheduler::META_SENT_PREFIX . $step, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'   => $since, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'meta_compare' => '>=',
			],
		);
		return is_array( $ids ) ? count( $ids ) : 0;
	}
}
