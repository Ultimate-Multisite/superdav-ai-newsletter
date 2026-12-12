<?php
/**
 * Order recovery statistics.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

/**
 * Counts recovery emails sent and revenue recovered over the last 90 days.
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
	 * @return array{sent_1:int,sent_2:int,recovered:int,revenue:float}
	 */
	public function summary(): array {
		if ( ! function_exists( 'wc_get_orders' ) ) {
			return [
				'sent_1'    => 0,
				'sent_2'    => 0,
				'recovered' => 0,
				'revenue'   => 0.0,
			];
		}

		$since = time() - ( self::DAYS * DAY_IN_SECONDS );

		$revenue   = 0.0;
		$recovered = 0;
		$orders    = wc_get_orders(
			[
				'limit'        => -1,
				'status'       => [ 'processing', 'completed' ],
				'date_created' => '>' . $since,
				'meta_key'     => RecoveryScheduler::META_RECOVERED_FROM, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_compare' => 'EXISTS',
			],
		);
		foreach ( $orders as $order ) {
			++$recovered;
			$revenue += (float) $order->get_total();
		}

		return [
			'sent_1'    => $this->count_sent( 1, $since ),
			'sent_2'    => $this->count_sent( 2, $since ),
			'recovered' => $recovered,
			'revenue'   => $revenue,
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
