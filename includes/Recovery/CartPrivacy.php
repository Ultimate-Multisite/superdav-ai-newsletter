<?php
/**
 * WordPress personal data exporter and eraser for abandoned carts.
 *
 * @package SdAiNewsletter
 */

declare(strict_types=1);

namespace SdAiNewsletter\Recovery;

/**
 * Registers the exporter and eraser so stored abandoned carts show up in
 * Tools → Export/Erase Personal Data.
 */
final class CartPrivacy {

	/**
	 * Abandoned-cart repository.
	 *
	 * @var AbandonedCartRepository
	 */
	private AbandonedCartRepository $carts;

	/**
	 * Constructor.
	 *
	 * @param AbandonedCartRepository $carts Abandoned-cart repository.
	 */
	public function __construct( AbandonedCartRepository $carts ) {
		$this->carts = $carts;
	}

	/**
	 * Register the exporter and eraser.
	 *
	 * @return void
	 */
	public function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'add_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'add_eraser' ] );
	}

	/**
	 * Add the exporter.
	 *
	 * @param mixed $exporters Registered exporters.
	 * @return array<string, mixed>
	 */
	public function add_exporter( $exporters ): array {
		$exporters = is_array( $exporters ) ? $exporters : [];

		$exporters['sd-ai-abandoned-carts'] = [
			'exporter_friendly_name' => __( 'AI Newsletter abandoned carts', 'superdav-ai-newsletter' ),
			'callback'               => [ $this, 'export' ],
		];
		return $exporters;
	}

	/**
	 * Add the eraser.
	 *
	 * @param mixed $erasers Registered erasers.
	 * @return array<string, mixed>
	 */
	public function add_eraser( $erasers ): array {
		$erasers = is_array( $erasers ) ? $erasers : [];

		$erasers['sd-ai-abandoned-carts'] = [
			'eraser_friendly_name' => __( 'AI Newsletter abandoned carts', 'superdav-ai-newsletter' ),
			'callback'             => [ $this, 'erase' ],
		];
		return $erasers;
	}

	/**
	 * Export the abandoned carts stored for an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number (unused: a handful of rows per email at most).
	 * @return array{data:array<int, array<string, mixed>>,done:bool}
	 */
	public function export( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature required by the exporter API.
		$data = [];
		foreach ( $this->carts->find_by_email( (string) $email ) as $row ) {
			$lines = [];
			foreach ( AbandonedCartRepository::items( $row ) as $line ) {
				$lines[] = $line['name'] . ' × ' . $line['qty'];
			}

			$fields = [
				[
					'name'  => __( 'Email', 'superdav-ai-newsletter' ),
					'value' => (string) $row->email,
				],
				[
					'name'  => __( 'First name', 'superdav-ai-newsletter' ),
					'value' => (string) $row->first_name,
				],
				[
					'name'  => __( 'Cart contents', 'superdav-ai-newsletter' ),
					'value' => implode( ', ', $lines ),
				],
				[
					'name'  => __( 'Cart total', 'superdav-ai-newsletter' ),
					'value' => (string) $row->cart_total,
				],
				[
					'name'  => __( 'Status', 'superdav-ai-newsletter' ),
					'value' => (string) $row->status,
				],
				[
					'name'  => __( 'Captured (UTC)', 'superdav-ai-newsletter' ),
					'value' => (string) $row->created_at,
				],
				[
					'name'  => __( 'Last activity (UTC)', 'superdav-ai-newsletter' ),
					'value' => (string) $row->last_activity,
				],
				[
					'name'  => __( 'Reminder emails sent', 'superdav-ai-newsletter' ),
					'value' => (string) (int) $row->step_sent,
				],
			];

			$data[] = [
				'group_id'    => 'sd-ai-abandoned-carts',
				'group_label' => __( 'Abandoned carts', 'superdav-ai-newsletter' ),
				'item_id'     => 'sd-ai-abandoned-cart-' . (int) $row->id,
				'data'        => $fields,
			];
		}

		return [
			'data' => $data,
			'done' => true,
		];
	}

	/**
	 * Erase the abandoned carts stored for an email address.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number (unused).
	 * @return array{items_removed:bool,items_retained:bool,messages:array<int,string>,done:bool}
	 */
	public function erase( $email, $page = 1 ): array { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- Signature required by the eraser API.
		$removed = $this->carts->delete_by_email( (string) $email );

		return [
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => [],
			'done'           => true,
		];
	}
}
