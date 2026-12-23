<?php
/**
 * WooCommerce: order triggers with fresh order data.
 *
 * WooCommerce fires "new order" while the order is still empty, so these triggers only remember the order id at
 * hook time and read the full order when the recipe actually runs (hydrate).
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plain data about an order.
 *
 * @param int $order_id Order id.
 * @return array
 */
function autoany_order_context( $order_id ) {
	$order = function_exists( 'wc_get_order' ) && (int) $order_id > 0 ? wc_get_order( (int) $order_id ) : null;
	if ( ! $order ) {
		return array( 'id' => (int) $order_id );
	}
	$items = array();
	foreach ( $order->get_items() as $item ) {
		$items[] = $item->get_quantity() . ' × ' . $item->get_name();
	}
	return array(
		'id'         => $order->get_id(),
		'number'     => $order->get_order_number(),
		'status'     => $order->get_status(),
		'total'      => $order->get_total(),
		'currency'   => $order->get_currency(),
		'items'      => implode( ', ', $items ),
		'item_count' => $order->get_item_count(),
		'email'      => $order->get_billing_email(),
		'name'       => trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
		'phone'      => $order->get_billing_phone(),
		'payment'    => $order->get_payment_method_title(),
		'edit_url'   => $order->get_edit_order_url(),
	);
}

add_action(
	'autoany_register',
	function () {
		$group    = 'WooCommerce';
		$requires = function () {
			return class_exists( 'WooCommerce' );
		};
		$tokens   = array( 'trigger.order.number', 'trigger.order.total', 'trigger.order.items', 'trigger.order.email', 'trigger.order.name', 'trigger.order.status', 'trigger.order.edit_url' );

		AutoAny_Registry::trigger(
			'woo/new_order',
			array(
				'label'          => __( 'WooCommerce: new order', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'woocommerce_new_order',
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'context'        => function ( $hook_args ) {
					return array( 'order_id' => (int) $hook_args[0] );
				},
				'hydrate'        => function ( $context ) {
					$context['order'] = autoany_order_context( isset( $context['order_id'] ) ? $context['order_id'] : 0 ); // A re-run or an older queued job may lack the id.
					return $context;
				},
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'woo/order_status',
			array(
				'label'          => __( 'WooCommerce: order status changes', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'woocommerce_order_status_changed',
				'accepted_args'  => 3,
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'fields'         => array(
					'to' => array(
						'type'    => 'list',
						'label'   => __( 'Only when the new status is (none ticked = any)', 'perforks-workflow-automations' ),
						'suggest' => 'order_statuses',
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$to = (string) $hook_args[2];
					if ( ! empty( $args['to'] ) && ! in_array( $to, (array) $args['to'], true ) ) {
						return false;
					}
					return array(
						'order_id' => (int) $hook_args[0],
						'from'     => (string) $hook_args[1],
						'to'       => $to,
					);
				},
				'hydrate'        => function ( $context ) {
					$context['order'] = autoany_order_context( isset( $context['order_id'] ) ? $context['order_id'] : 0 ); // A re-run or an older queued job may lack the id.
					return $context;
				},
				'tokens'         => array_merge( array( 'trigger.from', 'trigger.to' ), $tokens ),
			)
		);

		$stock_context  = function ( $hook_args ) {
			$product = $hook_args[0];
			if ( ! is_object( $product ) || ! method_exists( $product, 'get_id' ) ) {
				return false;
			}
			return array(
				'product' => array(
					'id'       => $product->get_id(),
					'name'     => $product->get_name(),
					'sku'      => $product->get_sku(),
					'stock'    => $product->get_stock_quantity(),
					'url'      => get_permalink( $product->get_id() ),
					'edit_url' => admin_url( 'post.php?post=' . (int) $product->get_id() . '&action=edit' ),
				),
			);
		};
		$product_tokens = array( 'trigger.product.name', 'trigger.product.sku', 'trigger.product.stock', 'trigger.product.edit_url' );

		AutoAny_Registry::trigger(
			'woo/low_stock',
			array(
				'label'          => __( 'WooCommerce: product is low in stock', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'woocommerce_low_stock',
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'context'        => $stock_context,
				'tokens'         => $product_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'woo/out_of_stock',
			array(
				'label'          => __( 'WooCommerce: product is out of stock', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'woocommerce_no_stock',
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'context'        => $stock_context,
				'tokens'         => $product_tokens,
			)
		);

		$order_for_step = function ( $id ) {
			if ( ! current_user_can( 'edit_shop_orders' ) && ! current_user_can( 'manage_woocommerce' ) ) {
				return new WP_Error( 'autoany_woo_cap', __( 'The recipe owner may not edit orders.', 'perforks-workflow-automations' ) );
			}
			$order = (int) $id > 0 ? wc_get_order( (int) $id ) : false; // Never 0: WooCommerce would fall back to the "current" post.
			if ( ! $order ) {
				/* translators: %s: order id. */
				return new WP_Error( 'autoany_woo_order', sprintf( __( 'Order %s does not exist.', 'perforks-workflow-automations' ), (string) $id ) );
			}
			return $order;
		};

		AutoAny_Registry::action(
			'woo/create_coupon',
			array(
				'label'          => __( 'WooCommerce: create a coupon', 'perforks-workflow-automations' ),
				'group'          => $group,
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'fields'         => array(
					'code'          => array(
						'type'  => 'text',
						'label' => __( 'Code (empty = random)', 'perforks-workflow-automations' ),
					),
					'discount_type' => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Discount type', 'perforks-workflow-automations' ),
						'default' => 'percent',
						'options' => array(
							'percent'       => __( 'Percentage', 'perforks-workflow-automations' ),
							'fixed_cart'    => __( 'Fixed amount on the cart', 'perforks-workflow-automations' ),
							'fixed_product' => __( 'Fixed amount per product', 'perforks-workflow-automations' ),
						),
					),
					'amount'        => array(
						'type'    => 'text',
						'label'   => __( 'Amount', 'perforks-workflow-automations' ),
						'default' => '10',
					),
					'expires_days'  => array(
						'type'    => 'int',
						'label'   => __( 'Expires after N days (0 = never)', 'perforks-workflow-automations' ),
						'default' => 30,
					),
					'usage_limit'   => array(
						'type'    => 'int',
						'label'   => __( 'Usage limit (0 = unlimited)', 'perforks-workflow-automations' ),
						'default' => 1,
					),
					'email'         => array(
						'type'       => 'text',
						'label'      => __( 'Only for this email (e.g. {{trigger.order.email}})', 'perforks-workflow-automations' ),
						'recipients' => true, // A token from visitor data may give one address, never a list.
					),
					'free_shipping' => array(
						'type'  => 'bool',
						'label' => __( 'Free shipping', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) {
					if ( ! current_user_can( 'edit_shop_coupons' ) && ! current_user_can( 'manage_woocommerce' ) ) {
						return new WP_Error( 'autoany_woo_cap', __( 'The recipe owner may not create coupons.', 'perforks-workflow-automations' ) );
					}
					$code = wc_format_coupon_code( '' !== trim( (string) $args['code'] ) ? $args['code'] : strtoupper( wp_generate_password( 8, false ) ) );
					if ( wc_get_coupon_id_by_code( $code ) ) {
						/* translators: %s: coupon code. */
						return new WP_Error( 'autoany_woo_coupon_exists', sprintf( __( 'A coupon with the code %s already exists.', 'perforks-workflow-automations' ), $code ) );
					}
					$amount = wc_format_decimal( $args['amount'] );
					if ( ! is_numeric( $amount ) || $amount <= 0 || ( 'percent' === $args['discount_type'] && $amount > 100 ) ) {
						return new WP_Error( 'autoany_woo_amount', __( 'The coupon amount must be a number above zero (and at most 100 for a percentage).', 'perforks-workflow-automations' ) );
					}
					$coupon = new WC_Coupon();
					$coupon->set_code( $code );
					$coupon->set_discount_type( $args['discount_type'] );
					$coupon->set_amount( $amount );
					$coupon->set_free_shipping( (bool) $args['free_shipping'] );
					if ( (int) $args['usage_limit'] > 0 ) {
						$coupon->set_usage_limit( (int) $args['usage_limit'] );
					}
					if ( (int) $args['expires_days'] > 0 ) {
						$coupon->set_date_expires( time() + (int) $args['expires_days'] * DAY_IN_SECONDS );
					}
					$emails = AutoAny_Settings::parse_emails( $args['email'] );
					if ( $emails ) {
						$coupon->set_email_restrictions( $emails );
					}
					$id = $coupon->save();
					if ( ! $id ) {
						return new WP_Error( 'autoany_woo_coupon', __( 'The coupon could not be saved.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: coupon code. */
						'message' => sprintf( __( 'Coupon %s created', 'perforks-workflow-automations' ), $code ),
						'code'    => $code,
						'id'      => (int) $id,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'woo/order_note',
			array(
				'label'          => __( 'WooCommerce: add a note to an order', 'perforks-workflow-automations' ),
				'group'          => $group,
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'fields'         => array(
					'order_id'    => array(
						'type'     => 'int',
						'label'    => __( 'Order ID (e.g. {{trigger.order_id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'note'        => array(
						'type'     => 'textarea',
						'label'    => __( 'Note', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'to_customer' => array(
						'type'  => 'bool',
						'label' => __( 'Send it to the customer too', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $order_for_step ) {
					$order = $order_for_step( $args['order_id'] );
					if ( is_wp_error( $order ) ) {
						return $order;
					}
					$order->add_order_note( $args['note'], $args['to_customer'] ? 1 : 0 );
					/* translators: %s: order number. */
					return array( 'message' => sprintf( __( 'Note added to order %s', 'perforks-workflow-automations' ), $order->get_order_number() ) );
				},
			)
		);

		AutoAny_Registry::action(
			'woo/set_order_status',
			array(
				'label'          => __( 'WooCommerce: change an order status', 'perforks-workflow-automations' ),
				'group'          => $group,
				'requires'       => $requires,
				'requires_label' => 'WooCommerce',
				'fields'         => array(
					'order_id' => array(
						'type'     => 'int',
						'label'    => __( 'Order ID (e.g. {{trigger.order_id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'status'   => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'New status', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'order_statuses',
					),
					'note'     => array(
						'type'  => 'text',
						'label' => __( 'Note for the order history (optional)', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $order_for_step ) {
					$order = $order_for_step( $args['order_id'] );
					if ( is_wp_error( $order ) ) {
						return $order;
					}
					$status = preg_replace( '/^wc-/', '', (string) $args['status'] );
					if ( ! array_key_exists( 'wc-' . $status, wc_get_order_statuses() ) ) {
						/* translators: %s: status. */
						return new WP_Error( 'autoany_woo_status', sprintf( __( 'Unknown order status "%s".', 'perforks-workflow-automations' ), $status ) );
					}
					$from = $order->get_status();
					$order->update_status( $status, $args['note'] );
					/* translators: 1: order number, 2: old status, 3: new status. */
					return array( 'message' => sprintf( __( 'Order %1$s: %2$s → %3$s', 'perforks-workflow-automations' ), $order->get_order_number(), $from, $status ) );
				},
			)
		);
	}
);
