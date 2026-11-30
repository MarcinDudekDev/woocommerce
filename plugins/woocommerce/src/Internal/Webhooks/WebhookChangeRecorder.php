<?php
/**
 * Records what each request changed on an order, for webhook delivery filters.
 *
 * @package WooCommerce\Internal\Webhooks
 */

declare( strict_types = 1 );

namespace Automattic\WooCommerce\Internal\Webhooks;

use Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer;
use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Automattic\WooCommerce\Utilities\OrderUtil;

/**
 * Collects order field, meta and item changes during a request, so the queued-delivery filter in
 * wc_webhook_execute_queue() can see what an order.updated delivery is about. HPOS without sync only.
 *
 * @internal
 */
final class WebhookChangeRecorder {

	public const FEATURE_ID = 'webhook_change_tracking';

	/**
	 * Order id => array( 'props' => [ name => true ], 'meta' => [ key => true ], 'items' => bool, 'untracked' => bool ).
	 *
	 * @var array
	 */
	private array $orders = array();

	/**
	 * Order id => number of saves of it in progress.
	 *
	 * @var int[]
	 */
	private array $save_depth = array();

	/**
	 * Order item id => order id, for item meta written after the item row.
	 *
	 * @var int[]
	 */
	private array $item_orders = array();

	/**
	 * Whether the hooks are attached.
	 *
	 * @var bool
	 */
	private bool $active = false;

	/**
	 * Attach the recorder once features are known.
	 */
	public function register(): void {
		add_action( 'init', array( $this, 'maybe_attach' ), 20 );
	}

	/**
	 * Attach the collectors when the feature is on and orders live in HPOS tables without sync.
	 *
	 * @internal
	 */
	public function maybe_attach(): void {
		if ( $this->active || ! FeaturesUtil::feature_is_enabled( self::FEATURE_ID ) || ! OrderUtil::custom_orders_table_usage_is_enabled()
			|| wc_get_container()->get( DataSynchronizer::class )->data_sync_is_enabled() ) {
			return;
		}
		$this->active = true;

		add_action( 'woocommerce_before_order_object_save', array( $this, 'before_order_save' ), PHP_INT_MAX );
		add_filter( 'woocommerce_orders_table_datastore_extra_db_rows_for_order', array( $this, 'order_db_rows' ), PHP_INT_MAX, 2 );
		add_action( 'woocommerce_after_order_object_save', array( $this, 'after_order_save' ) );
		foreach ( array( 'added', 'updated', 'deleted' ) as $verb ) {
			add_action( "{$verb}_order_meta", array( $this, 'order_meta_changed' ), 10, 3 );
			add_action( "{$verb}_order_item_meta", array( $this, 'item_meta_changed' ), 10, 2 );
		}
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'before_item_save' ), PHP_INT_MAX );
		add_action( 'woocommerce_new_order_item', array( $this, 'item_added' ), 10, 3 );
		add_action( 'woocommerce_update_order_item', array( $this, 'item_updated' ), 10, 2 );
		add_action( 'woocommerce_before_delete_order_item', array( $this, 'item_deleted' ) );
		add_action( 'woocommerce_removed_order_items', array( $this, 'items_removed' ) );
	}

	/**
	 * What this request changed on an order, or null when unknown: recorder off, order not seen, or an order
	 * webhook fired from outside a tracked order save (admin edit, refund, manual trigger).
	 *
	 * @param int $order_id Order id.
	 * @return array|null Keys: props (string[]), meta (string[]), items (bool).
	 */
	public function get_order_changes( int $order_id ): ?array {
		$order = $this->orders[ $order_id ] ?? null;
		if ( ! $this->active || ! $order || $order['untracked'] ) {
			return null;
		}
		return array(
			'props' => array_keys( $order['props'] ),
			'meta'  => array_keys( $order['meta'] ),
			'items' => $order['items'],
		);
	}

	/**
	 * Note an order webhook trigger. Only woocommerce_update_order fired inside a tracked save, outside the admin
	 * order edit screen, keeps the order's changes known.
	 *
	 * @param \WC_Webhook $webhook The webhook.
	 * @param mixed       $arg     The hook argument.
	 */
	public function note_trigger( \WC_Webhook $webhook, $arg ): void {
		if ( ! $this->active || 'order' !== $webhook->get_resource() || ! is_numeric( $arg ) ) {
			return;
		}
		$id = (int) $arg;
		if ( 'woocommerce_update_order' !== current_filter() || empty( $this->save_depth[ $id ] ) || doing_action( 'woocommerce_process_shop_order_meta' ) ) {
			$this->mark( $id )['untracked'] = true;
		}
	}

	/**
	 * Forget everything recorded (new request in tests).
	 */
	public function reset(): void {
		$this->orders      = array();
		$this->save_depth  = array();
		$this->item_orders = array();
	}

	/**
	 * Record field changes as an order save starts, and count the save as in progress.
	 *
	 * @internal
	 * @param \WC_Order $order The order.
	 */
	public function before_order_save( $order ): void {
		$id = (int) $order->get_id();
		if ( $id <= 0 ) {
			return;
		}
		$this->mark_props( $order );
		$this->save_depth[ $id ] = ( $this->save_depth[ $id ] ?? 0 ) + 1;
	}

	/**
	 * Record field changes made by other before-save callbacks, from inside the HPOS write.
	 *
	 * @internal
	 * @param array     $rows  Extra rows, returned untouched.
	 * @param \WC_Order $order The order.
	 * @return array
	 */
	public function order_db_rows( $rows, $order ) {
		$this->mark_props( $order );
		return $rows;
	}

	/**
	 * Count an order save as finished.
	 *
	 * @internal
	 * @param \WC_Order $order The order.
	 */
	public function after_order_save( $order ): void {
		$id = (int) $order->get_id();
		if ( ! empty( $this->save_depth[ $id ] ) ) {
			--$this->save_depth[ $id ];
		}
	}

	/**
	 * Record an order meta change.
	 *
	 * @internal
	 * @param int    $meta_id  Meta id.
	 * @param int    $order_id Order id.
	 * @param string $meta_key Meta key.
	 */
	public function order_meta_changed( $meta_id, $order_id, $meta_key ): void {
		if ( (int) $order_id > 0 ) {
			$this->mark( (int) $order_id )['meta'][ (string) $meta_key ] = true;
		}
	}

	/**
	 * Record an item meta change as an item change.
	 *
	 * @internal
	 * @param int $meta_id Meta id.
	 * @param int $item_id Order item id.
	 */
	public function item_meta_changed( $meta_id, $item_id ): void {
		$this->mark_items( $this->item_orders[ (int) $item_id ] ?? wc_get_order_id_by_order_item_id( $item_id ) );
	}

	/**
	 * Remember the item's order (its meta is written next) and record a new or changed item.
	 *
	 * @internal
	 * @param \WC_Order_Item $item The item.
	 */
	public function before_item_save( $item ): void {
		$this->item_orders[ (int) $item->get_id() ] = (int) $item->get_order_id();
		if ( ! $item->get_id() || $item->get_changes() ) {
			$this->mark_items( $item->get_order_id() );
		}
	}

	/**
	 * Record an item added to an order.
	 *
	 * @internal
	 * @param int            $item_id  Item id.
	 * @param \WC_Order_Item $item     Item.
	 * @param int            $order_id Order id.
	 */
	public function item_added( $item_id, $item, $order_id ): void {
		$this->mark_items( $order_id );
	}

	/**
	 * Record an item changed by wc_update_order_item(), which writes by SQL and passes an args array.
	 * The CRUD path passes the item object and is covered by before_item_save().
	 *
	 * @internal
	 * @param int   $item_id Item id.
	 * @param mixed $args    Updated columns on the SQL path.
	 */
	public function item_updated( $item_id, $args = null ): void {
		if ( is_array( $args ) ) {
			$this->mark_items( wc_get_order_id_by_order_item_id( $item_id ) );
		}
	}

	/**
	 * Record an item deleted from an order.
	 *
	 * @internal
	 * @param int $item_id Item id.
	 */
	public function item_deleted( $item_id ): void {
		$this->mark_items( wc_get_order_id_by_order_item_id( $item_id ) );
	}

	/**
	 * Record items removed from an order.
	 *
	 * @internal
	 * @param \WC_Order $order The order.
	 */
	public function items_removed( $order ): void {
		$this->mark_items( $order->get_id() );
	}

	/**
	 * The record for an order, created on first use.
	 *
	 * @param int $order_id Order id.
	 * @return array Reference to the record.
	 */
	private function &mark( int $order_id ): array {
		if ( ! isset( $this->orders[ $order_id ] ) ) {
			$this->orders[ $order_id ] = array(
				'props'     => array(),
				'meta'      => array(),
				'items'     => false,
				'untracked' => false,
			);
		}
		return $this->orders[ $order_id ];
	}

	/**
	 * Record the order's unsaved field changes.
	 *
	 * @param \WC_Order $order The order.
	 */
	private function mark_props( $order ): void {
		$id = (int) $order->get_id();
		if ( $id <= 0 ) {
			return;
		}
		$record = &$this->mark( $id );
		foreach ( array_keys( (array) $order->get_changes() ) as $prop ) {
			$record['props'][ $prop ] = true;
		}
	}

	/**
	 * Record an item change on an order.
	 *
	 * @param mixed $order_id Order id.
	 */
	private function mark_items( $order_id ): void {
		if ( (int) $order_id > 0 ) {
			$this->mark( (int) $order_id )['items'] = true;
		}
	}
}
