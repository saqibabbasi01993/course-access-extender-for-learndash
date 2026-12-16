<?php
/**
 * Refund and cancellation handling.
 *
 * When "Take back days on refund" is on (off by default), a refunded or
 * cancelled extension order removes exactly the days that order granted.
 * Days bought by other orders are kept. Partial refunds take back the days
 * of the refunded quantity.
 *
 * Only orders processed by 1.2.1 or later carry the grant record this needs;
 * older orders are left unchanged.
 *
 * @package SKFreelancers\LearnDashCourseExtension
 * @since   1.2.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class CAEL_Refunds
 */
class CAEL_Refunds {

	/**
	 * Order meta key per order item: days already taken back.
	 * Format: _cael_reversed_{order_item_id}
	 */
	const REVERSED_META_PREFIX = '_cael_reversed_';

	/**
	 * Hook the refund events when the setting is on.
	 */
	public static function init() {
		if ( ! get_option( 'cael_reverse_on_refund', 0 ) ) {
			return;
		}
		add_action( 'woocommerce_order_status_refunded', array( __CLASS__, 'sync_order' ), 20, 1 );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'sync_order' ), 20, 1 );
		add_action( 'woocommerce_order_partially_refunded', array( __CLASS__, 'sync_order' ), 20, 1 );
	}

	/**
	 * Days that should be taken back for one grant.
	 *
	 * @param array $grant        Grant record from the order meta.
	 * @param bool  $whole_order  True when the whole order is refunded or cancelled.
	 * @param int   $refunded_qty Units refunded on this line (partial refunds).
	 * @return int
	 */
	public static function days_to_reverse( $grant, $whole_order, $refunded_qty ) {
		$qty      = max( 1, absint( isset( $grant['qty'] ) ? $grant['qty'] : 1 ) );
		$per_unit = absint( isset( $grant['days_per_unit'] ) ? $grant['days_per_unit'] : 0 );
		if ( ! $per_unit && ! empty( $grant['days'] ) ) {
			$per_unit = (int) floor( absint( $grant['days'] ) / $qty );
		}
		$units = $whole_order ? $qty : min( $qty, absint( $refunded_qty ) );
		return $units * $per_unit;
	}

	/**
	 * Bring the student's access in line with what is refunded on an order.
	 *
	 * Safe to run more than once: days already taken back are remembered per
	 * order item, so only the difference is removed.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function sync_order( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		if ( ! CAEL_Access_Extender::acquire_order_lock( $order->get_id() ) ) {
			return;
		}

		try {
			$order->read_meta_data( true );
			$whole   = in_array( $order->get_status(), array( 'refunded', 'cancelled' ), true );
			$changed = false;

			foreach ( $order->get_items() as $item_id => $item ) {
				$raw = $order->get_meta( CAEL_Access_Extender::GRANT_META_PREFIX . $item_id, true );
				if ( ! $raw ) {
					continue;
				}
				$grant = json_decode( (string) $raw, true );
				if ( ! is_array( $grant ) || empty( $grant['course'] ) || empty( $grant['user'] ) ) {
					continue;
				}

				$target = self::days_to_reverse( $grant, $whole, abs( (float) $order->get_qty_refunded_for_item( $item_id ) ) );
				$done   = absint( $order->get_meta( self::REVERSED_META_PREFIX . $item_id, true ) );
				$delta  = $target - $done;
				if ( $delta <= 0 ) {
					continue;
				}

				CAEL_Access_Extender::get_instance()->reverse_days(
					absint( $grant['user'] ),
					absint( $grant['course'] ),
					$delta,
					$order->get_id(),
					$item->get_product_id()
				);

				// Remember the attempt either way, so a student without access is not retried forever.
				$order->update_meta_data( self::REVERSED_META_PREFIX . $item_id, $done + $delta );
				$changed = true;
			}

			if ( $changed ) {
				$order->save();
			}
		} finally {
			CAEL_Access_Extender::release_order_lock( $order->get_id() );
		}
	}
}
