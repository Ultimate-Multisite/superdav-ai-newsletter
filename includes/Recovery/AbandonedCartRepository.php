<?php
/**
 * Abandoned-cart storage (custom table), retention cleanup and counts.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- Custom table owned by this plugin; the table name comes from $wpdb->prefix.

namespace SdAiNewsletter\Recovery;

/**
 * Owns the per-site `{prefix}sd_ai_abandoned_carts` table: schema, CRUD,
 * 30-day retention cleanup and reporting counts.
 *
 * Timestamps are stored in UTC (`Y-m-d H:i:s`).
 */
final class AbandonedCartRepository {

	/**
	 * Schema version. Bump when the table definition changes.
	 */
	public const DB_VERSION = '1';

	/**
	 * Option holding the installed schema version.
	 */
	public const OPTION_DB_VERSION = 'sd_ai_newsletter_cart_db_version';

	/**
	 * Daily cleanup Action Scheduler hook.
	 */
	public const CLEANUP_HOOK = 'sd_ai_newsletter_cart_cleanup';

	/**
	 * Days to keep a row after its last activity.
	 */
	public const RETENTION_DAYS = 30;

	/**
	 * Token prefix that marks a cart-snapshot token (order tokens have none).
	 */
	public const TOKEN_PREFIX = 'cart_';

	/**
	 * Full table name for the current site.
	 *
	 * @return string
	 */
	public function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'sd_ai_abandoned_carts';
	}

	/**
	 * Create or upgrade the table when the stored schema version is out of date.
	 *
	 * @return void
	 */
	public function maybe_install(): void {
		if ( self::DB_VERSION === get_option( self::OPTION_DB_VERSION ) ) {
			return;
		}
		$this->install();
	}

	/**
	 * Create the table with dbDelta and record the schema version.
	 *
	 * @return void
	 */
	public function install(): void {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = $this->table();
		$charset = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  session_key varchar(64) NOT NULL,
  email varchar(190) NOT NULL,
  first_name varchar(100) NOT NULL DEFAULT '',
  cart_items longtext NOT NULL,
  cart_total decimal(19,4) NOT NULL DEFAULT 0,
  cart_subtotal decimal(19,4) NOT NULL DEFAULT 0,
  token varchar(48) NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'active',
  stop_reason varchar(60) NOT NULL DEFAULT '',
  step_sent tinyint(3) unsigned NOT NULL DEFAULT 0,
  sent_1 datetime NULL DEFAULT NULL,
  sent_2 datetime NULL DEFAULT NULL,
  sent_3 datetime NULL DEFAULT NULL,
  coupon varchar(64) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  last_activity datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY session_key (session_key),
  UNIQUE KEY token (token),
  KEY email (email),
  KEY last_activity (last_activity)
) {$charset};";

		dbDelta( $sql );
		update_option( self::OPTION_DB_VERSION, self::DB_VERSION, false );
	}

	/**
	 * Register the daily retention cleanup (handler + recurring schedule).
	 *
	 * @return void
	 */
	public function register_cleanup(): void {
		add_action( self::CLEANUP_HOOK, [ $this, 'cleanup' ] );
		add_action( 'init', [ $this, 'schedule_cleanup' ], 20 );
	}

	/**
	 * Ensure the recurring cleanup action exists.
	 *
	 * @return void
	 */
	public function schedule_cleanup(): void {
		if ( ! function_exists( 'as_schedule_recurring_action' ) || ! function_exists( 'as_next_scheduled_action' ) ) {
			return;
		}
		if ( false === as_next_scheduled_action( self::CLEANUP_HOOK, [], RecoveryScheduler::GROUP ) ) {
			as_schedule_recurring_action( time() + HOUR_IN_SECONDS, DAY_IN_SECONDS, self::CLEANUP_HOOK, [], RecoveryScheduler::GROUP );
		}
	}

	/**
	 * Delete rows whose last activity is older than the retention window.
	 *
	 * @return int Rows deleted.
	 */
	public function cleanup(): int {
		global $wpdb;
		$cutoff  = gmdate( 'Y-m-d H:i:s', time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS ) );
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$this->table()} WHERE last_activity < %s", $cutoff ) );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Create or update the single row for a session.
	 *
	 * A stopped row, or a row whose email changed, is reset so the sequence
	 * restarts for the current cart and email.
	 *
	 * @param string                           $session_key WooCommerce session/customer key.
	 * @param string                           $email       Lower-cased, validated email.
	 * @param string                           $first_name  First name or empty string.
	 * @param array<int, array<string, mixed>> $items       Cart snapshot lines.
	 * @param float                            $total       Cart total.
	 * @param float                            $subtotal    Cart subtotal.
	 * @return int Row ID, or 0 on failure.
	 */
	public function upsert( string $session_key, string $email, string $first_name, array $items, float $total, float $subtotal ): int {
		global $wpdb;

		$now      = gmdate( 'Y-m-d H:i:s' );
		$json     = (string) wp_json_encode( $items );
		$existing = $this->find_by_session( $session_key );

		if ( $existing ) {
			$reset = 'active' !== $existing->status || strtolower( (string) $existing->email ) !== $email;
			$data  = [
				'email'         => $email,
				'first_name'    => '' !== $first_name ? $first_name : ( $reset ? '' : (string) $existing->first_name ),
				'cart_items'    => $json,
				'cart_total'    => $total,
				'cart_subtotal' => $subtotal,
				'last_activity' => $now,
			];
			if ( $reset ) {
				$data += [
					'status'      => 'active',
					'stop_reason' => '',
					'step_sent'   => 0,
					'sent_1'      => null,
					'sent_2'      => null,
					'sent_3'      => null,
					'coupon'      => '',
				];
			}
			$wpdb->update( $this->table(), $data, [ 'id' => (int) $existing->id ] );
			return (int) $existing->id;
		}

		$inserted = $wpdb->insert(
			$this->table(),
			[
				'session_key'   => $session_key,
				'email'         => $email,
				'first_name'    => $first_name,
				'cart_items'    => $json,
				'cart_total'    => $total,
				'cart_subtotal' => $subtotal,
				'token'         => self::TOKEN_PREFIX . wp_generate_password( 32, false ),
				'status'        => 'active',
				'created_at'    => $now,
				'last_activity' => $now,
			]
		);
		if ( false === $inserted ) {
			// A concurrent request created the row first.
			$again = $this->find_by_session( $session_key );
			return $again ? (int) $again->id : 0;
		}
		return (int) $wpdb->insert_id;
	}

	/**
	 * Find a row by ID.
	 *
	 * @param int $id Row ID.
	 * @return object|null
	 */
	public function find( int $id ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", $id ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Find a row by session key.
	 *
	 * @param string $session_key Session key.
	 * @return object|null
	 */
	public function find_by_session( string $session_key ): ?object {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE session_key = %s", $session_key ) );
		return is_object( $row ) ? $row : null;
	}

	/**
	 * Find a row by cart-snapshot token (constant-time compared).
	 *
	 * @param string $token Token including the `cart_` prefix.
	 * @return object|null
	 */
	public function find_by_token( string $token ): ?object {
		global $wpdb;
		if ( strlen( $token ) < 20 || 0 !== strpos( $token, self::TOKEN_PREFIX ) ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE token = %s", $token ) );
		if ( ! is_object( $row ) || ! hash_equals( (string) $row->token, $token ) ) {
			return null;
		}
		return $row;
	}

	/**
	 * All rows for an email address.
	 *
	 * @param string $email Email address.
	 * @return array<int, object>
	 */
	public function find_by_email( string $email ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE email = %s ORDER BY id ASC", strtolower( trim( $email ) ) ) );
		return is_array( $rows ) ? $rows : [];
	}

	/**
	 * Delete every row for an email address (privacy eraser).
	 *
	 * @param string $email Email address.
	 * @return int Rows deleted.
	 */
	public function delete_by_email( string $email ): int {
		global $wpdb;
		$deleted = $wpdb->delete( $this->table(), [ 'email' => strtolower( trim( $email ) ) ] );
		return is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Stop one row unconditionally.
	 *
	 * @param int    $id     Row ID.
	 * @param string $status New status (`stopped`, `ordered`, `recovered`).
	 * @param string $reason Short reason.
	 * @return void
	 */
	public function stop( int $id, string $status, string $reason = '' ): void {
		global $wpdb;
		$wpdb->update(
			$this->table(),
			[
				'status'      => $status,
				'stop_reason' => substr( $reason, 0, 60 ),
			],
			[ 'id' => $id ]
		);
	}

	/**
	 * Stop active rows that belong to a session or an email (order placed).
	 *
	 * @param string $session_key Session key (may be empty).
	 * @param string $email       Email (may be empty).
	 * @param string $status      New status.
	 * @param string $reason      Short reason.
	 * @return int Rows changed.
	 */
	public function stop_active_by_session_or_email( string $session_key, string $email, string $status, string $reason ): int {
		global $wpdb;
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, stop_reason = %s WHERE status = 'active' AND ( session_key = %s OR email = %s )",
				$status,
				substr( $reason, 0, 60 ),
				$session_key,
				strtolower( trim( $email ) )
			)
		);
		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Stop the active row for a session (cart emptied).
	 *
	 * @param string $session_key Session key.
	 * @param string $status      New status.
	 * @param string $reason      Short reason.
	 * @return int Rows changed.
	 */
	public function stop_active_by_session( string $session_key, string $status, string $reason ): int {
		global $wpdb;
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$this->table()} SET status = %s, stop_reason = %s WHERE status = 'active' AND session_key = %s",
				$status,
				substr( $reason, 0, 60 ),
				$session_key
			)
		);
		return is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Record that a step was sent.
	 *
	 * @param int $id   Row ID.
	 * @param int $step Step number (1-3).
	 * @return void
	 */
	public function mark_sent( int $id, int $step ): void {
		global $wpdb;
		if ( $step < 1 || $step > 3 ) {
			return;
		}
		$wpdb->update(
			$this->table(),
			[
				'step_sent'     => $step,
				'sent_' . $step => gmdate( 'Y-m-d H:i:s' ),
			],
			[ 'id' => $id ]
		);
	}

	/**
	 * Store the coupon code issued for a row.
	 *
	 * @param int    $id   Row ID.
	 * @param string $code Coupon code.
	 * @return void
	 */
	public function set_coupon( int $id, string $code ): void {
		global $wpdb;
		$wpdb->update( $this->table(), [ 'coupon' => $code ], [ 'id' => $id ] );
	}

	/**
	 * Move a row to the current session (restore link opened in a new browser)
	 * and record activity, so one email keeps one live sequence.
	 *
	 * @param int    $id          Row ID.
	 * @param string $session_key New session key.
	 * @return void
	 */
	public function adopt_session( int $id, string $session_key ): void {
		global $wpdb;
		$other = $this->find_by_session( $session_key );
		$data  = [ 'last_activity' => gmdate( 'Y-m-d H:i:s' ) ];
		if ( ! $other ) {
			$data['session_key'] = $session_key;
		} elseif ( (int) $other->id !== $id ) {
			// The browser already has its own row; keep this one's activity only.
			unset( $data['session_key'] );
		}
		$wpdb->update( $this->table(), $data, [ 'id' => $id ] );
	}

	/**
	 * Whether another active row for the same email is more recent.
	 *
	 * @param object $row Row.
	 * @return bool
	 */
	public function has_newer_active_row( object $row ): bool {
		global $wpdb;
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$this->table()} WHERE email = %s AND status = 'active' AND id <> %d AND ( last_activity > %s OR ( last_activity = %s AND id > %d ) )",
				(string) $row->email,
				(int) $row->id,
				(string) $row->last_activity,
				(string) $row->last_activity,
				(int) $row->id
			)
		);
		return (int) $count > 0;
	}

	/**
	 * Carts captured since a timestamp.
	 *
	 * @param int $since Unix timestamp.
	 * @return int
	 */
	public function count_captured( int $since ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE created_at >= %s", gmdate( 'Y-m-d H:i:s', $since ) ) );
	}

	/**
	 * Emails of a step sent since a timestamp.
	 *
	 * @param int $step  Step number (1-3).
	 * @param int $since Unix timestamp.
	 * @return int
	 */
	public function count_sent( int $step, int $since ): int {
		global $wpdb;
		if ( $step < 1 || $step > 3 ) {
			return 0;
		}
		$column = 'sent_' . $step;
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} WHERE {$column} >= %s", gmdate( 'Y-m-d H:i:s', $since ) ) );
	}

	/**
	 * Decode a row's cart snapshot.
	 *
	 * @param object $row Row.
	 * @return array<int, array{product_id:int,variation_id:int,qty:int,variation:array<string,string>,name:string}>
	 */
	public static function items( object $row ): array {
		$decoded = json_decode( (string) $row->cart_items, true );
		if ( ! is_array( $decoded ) ) {
			return [];
		}
		$out = [];
		foreach ( $decoded as $line ) {
			if ( ! is_array( $line ) || empty( $line['product_id'] ) ) {
				continue;
			}
			$out[] = [
				'product_id'   => (int) $line['product_id'],
				'variation_id' => (int) ( $line['variation_id'] ?? 0 ),
				'qty'          => max( 1, (int) ( $line['qty'] ?? 1 ) ),
				'variation'    => is_array( $line['variation'] ?? null ) ? array_map( 'strval', $line['variation'] ) : [],
				'name'         => (string) ( $line['name'] ?? '' ),
			];
		}
		return $out;
	}

	/**
	 * UTC datetime string to Unix timestamp (0 for empty).
	 *
	 * @param mixed $value Datetime string or null.
	 * @return int
	 */
	public static function to_ts( $value ): int {
		$value = (string) $value;
		return '' === $value ? 0 : (int) strtotime( $value . ' UTC' );
	}
}
