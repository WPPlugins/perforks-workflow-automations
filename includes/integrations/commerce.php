<?php
/**
 * Integration: Easy Digital Downloads, Paid Memberships Pro and Ultimate Member.
 *
 * Order and membership data in trigger context is limited to ids, amounts, item and level names and the customer's
 * name and email: payment keys, transaction ids, card data and gateway settings never enter it.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * An Easy Digital Downloads amount as a plain number with the currency's decimals, e.g. "20.00".
 *
 * @param mixed  $amount   Amount.
 * @param string $currency Currency code (empty = the store currency).
 * @return string
 */
function autoany_edd_amount( $amount, $currency = '' ) {
	return function_exists( 'edd_format_amount' ) ? (string) edd_format_amount( (float) $amount, true, (string) $currency, 'data' ) : (string) $amount;
}

/**
 * Plain data about an Easy Digital Downloads order (no payment key, transaction id or IP address).
 *
 * @param int $order_id Order id.
 * @return array
 */
function autoany_edd_order_context( $order_id ) {
	$order = function_exists( 'edd_get_order' ) && (int) $order_id > 0 ? edd_get_order( (int) $order_id ) : false;
	if ( ! $order ) {
		return array( 'id' => (int) $order_id );
	}
	$items = array();
	$count = 0;
	foreach ( (array) $order->items as $item ) {
		$items[] = (int) $item->quantity . ' × ' . $item->product_name;
		$count  += (int) $item->quantity;
	}
	$name     = '';
	$customer = function_exists( 'edd_get_customer' ) && $order->customer_id ? edd_get_customer( $order->customer_id ) : false;
	if ( $customer && ! empty( $customer->name ) ) {
		$name = $customer->name;
	} elseif ( method_exists( $order, 'get_address' ) ) {
		$address = $order->get_address();
		$name    = $address ? trim( $address->first_name . ' ' . $address->last_name ) : '';
	}
	return array(
		'id'          => (int) $order->id,
		'number'      => method_exists( $order, 'get_number' ) ? (string) $order->get_number() : (string) $order->id,
		'status'      => (string) $order->status,
		'total'       => autoany_edd_amount( $order->total, $order->currency ),
		'subtotal'    => autoany_edd_amount( $order->subtotal, $order->currency ),
		'tax'         => autoany_edd_amount( $order->tax, $order->currency ),
		'discount'    => autoany_edd_amount( $order->discount, $order->currency ),
		'currency'    => (string) $order->currency,
		'items'       => implode( ', ', $items ),
		'item_count'  => $count,
		'email'       => (string) $order->email,
		'name'        => $name,
		'customer_id' => (int) $order->customer_id,
		'user_id'     => (int) $order->user_id,
		'gateway'     => function_exists( 'edd_get_gateway_admin_label' ) ? edd_get_gateway_admin_label( $order->gateway ) : (string) $order->gateway,
		'mode'        => (string) $order->mode,
		'date'        => (string) $order->date_created,
		'edit_url'    => function_exists( 'edd_get_admin_url' ) ? edd_get_admin_url(
			array(
				'page' => 'edd-payment-history',
				'view' => 'view-order-details',
				'id'   => (int) $order->id,
			)
		) : '',
	);
}

/**
 * Name of a Paid Memberships Pro level.
 *
 * @param int $level_id Level id.
 * @return string
 */
function autoany_pmpro_level_name( $level_id ) {
	$level = function_exists( 'pmpro_getLevel' ) && (int) $level_id > 0 ? pmpro_getLevel( (int) $level_id ) : null;
	return $level && isset( $level->name ) ? (string) $level->name : '';
}

/**
 * Whether a user holds administrative power, so membership and account steps must leave them alone.
 *
 * @param WP_User $user User.
 * @return bool
 */
function autoany_commerce_protected_user( $user ) {
	return in_array( 'administrator', (array) $user->roles, true ) || is_super_admin( $user->ID ) || user_can( $user, 'manage_options' ) || user_can( $user, 'promote_users' ) || user_can( $user, 'edit_users' );
}

add_action(
	'autoany_register',
	function () {
		/* ---------- Easy Digital Downloads ---------- */

		$edd          = 'Easy Digital Downloads';
		$edd_requires = function () {
			return class_exists( 'Easy_Digital_Downloads' );
		};
		$edd_tokens   = array( 'trigger.order_id', 'trigger.order.number', 'trigger.order.total', 'trigger.order.currency', 'trigger.order.items', 'trigger.order.email', 'trigger.order.name', 'trigger.order.status', 'trigger.order.edit_url' );
		$edd_hydrate  = function ( $context ) {
			$context['order'] = autoany_edd_order_context( isset( $context['order_id'] ) ? $context['order_id'] : 0 );
			return $context;
		};

		AutoAny_Registry::trigger(
			'edd/purchase',
			array(
				'label'          => __( 'Easy Digital Downloads: purchase completed', 'perforks-workflow-automations' ),
				'group'          => $edd,
				'hook'           => 'edd_complete_purchase', // Fires once per order, when it first becomes complete.
				'requires'       => $edd_requires,
				'requires_label' => $edd,
				'context'        => function ( $hook_args ) {
					return array( 'order_id' => (int) $hook_args[0] );
				},
				'hydrate'        => $edd_hydrate,
				'tokens'         => $edd_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'edd/refund',
			array(
				'label'          => __( 'Easy Digital Downloads: order refunded', 'perforks-workflow-automations' ),
				'group'          => $edd,
				'hook'           => 'edd_refund_order',
				'accepted_args'  => 3,
				'requires'       => $edd_requires,
				'requires_label' => $edd,
				'fields'         => array(
					'full_only' => array(
						'type'  => 'bool',
						'label' => __( 'Only full refunds', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$full = ! empty( $hook_args[2] );
					if ( ! empty( $args['full_only'] ) && ! $full ) {
						return false;
					}
					return array(
						'order_id'  => (int) $hook_args[0],
						'refund_id' => (int) $hook_args[1],
						'full'      => $full ? 1 : 0,
					);
				},
				'hydrate'        => function ( $context ) use ( $edd_hydrate ) {
					$context = $edd_hydrate( $context );
					$refund  = function_exists( 'edd_get_order' ) && ! empty( $context['refund_id'] ) ? edd_get_order( (int) $context['refund_id'] ) : false;
					if ( $refund ) {
						$context['refund_amount'] = autoany_edd_amount( abs( (float) $refund->total ), $refund->currency );
					}
					return $context;
				},
				'tokens'         => array_merge( array( 'trigger.refund_id', 'trigger.refund_amount', 'trigger.full' ), $edd_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'edd/new_customer',
			array(
				'label'          => __( 'Easy Digital Downloads: new customer', 'perforks-workflow-automations' ),
				'group'          => $edd,
				'hook'           => 'edd_customer_added',
				'requires'       => $edd_requires,
				'requires_label' => $edd,
				'context'        => function ( $hook_args ) {
					return array( 'customer_id' => (int) $hook_args[0] );
				},
				'hydrate'        => function ( $context ) {
					$customer = function_exists( 'edd_get_customer' ) && ! empty( $context['customer_id'] ) ? edd_get_customer( (int) $context['customer_id'] ) : false;
					if ( $customer ) {
						$context['customer'] = array(
							'id'       => (int) $customer->id,
							'name'     => (string) $customer->name,
							'email'    => (string) $customer->email,
							'user_id'  => (int) $customer->user_id,
							'edit_url' => function_exists( 'edd_get_admin_url' ) ? edd_get_admin_url(
								array(
									'page' => 'edd-customers',
									'view' => 'overview',
									'id'   => (int) $customer->id,
								)
							) : '',
						);
					}
					return $context;
				},
				'tokens'         => array( 'trigger.customer.id', 'trigger.customer.name', 'trigger.customer.email', 'trigger.customer.user_id', 'trigger.customer.edit_url' ),
			)
		);

		AutoAny_Registry::action(
			'edd/create_discount',
			array(
				'label'          => __( 'Easy Digital Downloads: create a discount code', 'perforks-workflow-automations' ),
				'group'          => $edd,
				'requires'       => $edd_requires,
				'requires_label' => $edd,
				'fields'         => array(
					'code'              => array(
						'type'  => 'text',
						'label' => __( 'Code (empty = random; letters, digits, - and _)', 'perforks-workflow-automations' ),
					),
					'name'              => array(
						'type'  => 'text',
						'label' => __( 'Name (empty = the code)', 'perforks-workflow-automations' ),
					),
					'type'              => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Discount type', 'perforks-workflow-automations' ),
						'default' => 'percent',
						'options' => array(
							'percent' => __( 'Percentage', 'perforks-workflow-automations' ),
							'flat'    => __( 'Fixed amount', 'perforks-workflow-automations' ),
						),
					),
					'amount'            => array(
						'tokens'  => false, // What a discount is worth and how long it lasts are fixed by the recipe author.
						'type'    => 'text',
						'label'   => __( 'Amount', 'perforks-workflow-automations' ),
						'default' => '10',
					),
					'expires_days'      => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'Expires after N days (0 = never)', 'perforks-workflow-automations' ),
						'default' => 30,
					),
					'max_uses'          => array(
						'tokens'  => false,
						'type'    => 'int',
						'label'   => __( 'Usage limit (0 = unlimited)', 'perforks-workflow-automations' ),
						'default' => 1,
					),
					'once_per_customer' => array(
						'tokens' => false,
						'type'   => 'bool',
						'label'  => __( 'Once per customer', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) {
					if ( ! current_user_can( 'manage_shop_discounts' ) ) {
						return new WP_Error( 'autoany_edd_cap', __( 'The recipe owner may not create discount codes.', 'perforks-workflow-automations' ) );
					}
					if ( ! function_exists( 'edd_add_discount' ) || ! function_exists( 'edd_get_discount_by_code' ) ) {
						return new WP_Error( 'autoany_edd_api', __( 'This version of Easy Digital Downloads cannot create discount codes this way.', 'perforks-workflow-automations' ) );
					}
					$given = trim( (string) $args['code'] );
					$code  = '' !== $given ? preg_replace( '/[^A-Za-z0-9_-]/', '', $given ) : strtoupper( wp_generate_password( 8, false ) );
					if ( '' === $code || strlen( $code ) > 50 || ( '' !== $given && $code !== $given ) ) {
						return new WP_Error( 'autoany_edd_code', __( 'A discount code may only contain letters, digits, - and _ (at most 50).', 'perforks-workflow-automations' ) );
					}
					if ( edd_get_discount_by_code( $code ) ) {
						/* translators: %s: discount code. */
						return new WP_Error( 'autoany_edd_code_exists', sprintf( __( 'A discount with the code %s already exists.', 'perforks-workflow-automations' ), $code ) );
					}
					$type   = 'flat' === $args['type'] ? 'flat' : 'percent';
					$amount = function_exists( 'edd_sanitize_amount' ) ? edd_sanitize_amount( (string) $args['amount'] ) : (string) $args['amount'];
					if ( ! is_numeric( $amount ) || (float) $amount <= 0 || ( 'percent' === $type && (float) $amount > 100 ) ) {
						return new WP_Error( 'autoany_edd_amount', __( 'The discount amount must be a number above zero (and at most 100 for a percentage).', 'perforks-workflow-automations' ) );
					}
					$name = trim( (string) $args['name'] );
					$data = array(
						'name'              => '' !== $name ? autoany_cut( $name, 200 ) : $code,
						'code'              => $code,
						'status'            => 'active',
						'type'              => $type,
						'amount'            => $amount,
						'scope'             => 'global',
						'max_uses'          => max( 0, (int) $args['max_uses'] ),
						'once_per_customer' => $args['once_per_customer'] ? 1 : 0,
					);
					if ( (int) $args['expires_days'] > 0 ) {
						$data['end_date'] = gmdate( 'Y-m-d H:i:s', time() + (int) $args['expires_days'] * DAY_IN_SECONDS ); // EDD stores UTC.
					}
					$id = edd_add_discount( $data );
					if ( ! $id ) {
						return new WP_Error( 'autoany_edd_discount', __( 'The discount code could not be saved.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: discount code. */
						'message' => sprintf( __( 'Discount code %s created', 'perforks-workflow-automations' ), $code ),
						'code'    => $code,
						'id'      => (int) $id,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'edd/order_note',
			array(
				'label'          => __( 'Easy Digital Downloads: add a note to an order', 'perforks-workflow-automations' ),
				'group'          => $edd,
				'requires'       => $edd_requires,
				'requires_label' => $edd,
				'fields'         => array(
					'order_id' => array(
						'type'     => 'int',
						'label'    => __( 'Order ID (e.g. {{trigger.order_id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'note'     => array(
						'type'     => 'textarea',
						'label'    => __( 'Note', 'perforks-workflow-automations' ),
						'required' => true,
					),
				),
				'run'            => function ( $args ) {
					if ( ! current_user_can( 'edit_shop_payments' ) ) {
						return new WP_Error( 'autoany_edd_cap', __( 'The recipe owner may not edit orders.', 'perforks-workflow-automations' ) );
					}
					$order = function_exists( 'edd_get_order' ) && (int) $args['order_id'] > 0 ? edd_get_order( (int) $args['order_id'] ) : false;
					if ( ! $order || 'sale' !== $order->type ) {
						/* translators: %s: order id. */
						return new WP_Error( 'autoany_edd_order', sprintf( __( 'Order %s does not exist.', 'perforks-workflow-automations' ), (string) $args['order_id'] ) );
					}
					$note = trim( (string) $args['note'] );
					if ( '' === $note || ! function_exists( 'edd_add_note' ) ) {
						return new WP_Error( 'autoany_edd_note', __( 'The note is empty.', 'perforks-workflow-automations' ) );
					}
					$note_id = edd_add_note(
						array(
							'object_id'   => (int) $order->id,
							'object_type' => 'order',
							'content'     => $note, // EDD filters the markup of every note it stores.
							'user_id'     => get_current_user_id(),
						)
					);
					if ( ! $note_id ) {
						return new WP_Error( 'autoany_edd_note', __( 'The note could not be saved.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: order number. */
						'message' => sprintf( __( 'Note added to order %s', 'perforks-workflow-automations' ), method_exists( $order, 'get_number' ) ? $order->get_number() : $order->id ),
						'id'      => (int) $note_id,
					);
				},
			)
		);

		/* ---------- Paid Memberships Pro ---------- */

		$pmpro          = 'Paid Memberships Pro';
		$pmpro_requires = function () {
			return defined( 'PMPRO_VERSION' );
		};
		$user_tokens    = array( 'trigger.user.id', 'trigger.user.email', 'trigger.user.display_name', 'trigger.user.login' );
		$level_field    = array(
			'tokens' => false,
			'type'   => 'int',
			'label'  => __( 'Only for level ID (0 = any; Memberships → Settings → Levels)', 'perforks-workflow-automations' ),
		);
		$old_levels     = function ( $user_id ) {
			// PMPro keeps each user's levels from before the first change in this request in this global (since 2.6).
			$old = isset( $GLOBALS['pmpro_old_user_levels'][ $user_id ] ) ? (array) $GLOBALS['pmpro_old_user_levels'][ $user_id ] : array();
			$ids = array();
			$out = array();
			foreach ( $old as $level ) {
				if ( is_object( $level ) && isset( $level->id ) ) {
					$ids[] = (int) $level->id;
					$out[] = isset( $level->name ) ? (string) $level->name : '';
				}
			}
			return array(
				'old_level_ids'   => implode( ', ', $ids ),
				'old_level_names' => implode( ', ', $out ),
			);
		};

		AutoAny_Registry::trigger(
			'pmpro/level_changed',
			array(
				'label'          => __( 'Paid Memberships Pro: user gets a membership level', 'perforks-workflow-automations' ),
				'group'          => $pmpro,
				'hook'           => 'pmpro_after_change_membership_level',
				'accepted_args'  => 2,
				'requires'       => $pmpro_requires,
				'requires_label' => $pmpro,
				'fields'         => array( 'level_id' => $level_field ),
				'context'        => function ( $hook_args, $args ) use ( $old_levels ) {
					$level_id = (int) $hook_args[0];
					$user_id  = isset( $hook_args[1] ) ? (int) $hook_args[1] : 0;
					if ( $level_id <= 0 || ( ! empty( $args['level_id'] ) && (int) $args['level_id'] !== $level_id ) ) {
						return false; // Level 0 is a cancellation: see the next trigger.
					}
					return array(
						'level' => array(
							'id'   => $level_id,
							'name' => autoany_pmpro_level_name( $level_id ),
						),
						'user'  => autoany_user_context( $user_id ),
					) + $old_levels( $user_id );
				},
				'tokens'         => array_merge( array( 'trigger.level.id', 'trigger.level.name', 'trigger.old_level_ids', 'trigger.old_level_names' ), $user_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'pmpro/membership_removed',
			array(
				'label'          => __( 'Paid Memberships Pro: membership cancelled or expired', 'perforks-workflow-automations' ),
				'group'          => $pmpro,
				'hook'           => 'pmpro_after_change_membership_level',
				'accepted_args'  => 3,
				'requires'       => $pmpro_requires,
				'requires_label' => $pmpro,
				'fields'         => array( 'level_id' => $level_field ),
				'context'        => function ( $hook_args, $args ) use ( $old_levels ) {
					$user_id   = isset( $hook_args[1] ) ? (int) $hook_args[1] : 0;
					$cancelled = isset( $hook_args[2] ) ? (int) $hook_args[2] : 0;
					if ( 0 !== (int) $hook_args[0] || ( ! empty( $args['level_id'] ) && (int) $args['level_id'] !== $cancelled ) ) {
						return false;
					}
					return array(
						'level' => array(
							'id'   => $cancelled,
							'name' => autoany_pmpro_level_name( $cancelled ),
						),
						'user'  => autoany_user_context( $user_id ),
					) + $old_levels( $user_id );
				},
				'tokens'         => array_merge( array( 'trigger.level.id', 'trigger.level.name', 'trigger.old_level_ids', 'trigger.old_level_names' ), $user_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'pmpro/membership_expired',
			array(
				'label'          => __( 'Paid Memberships Pro: membership expired', 'perforks-workflow-automations' ),
				'group'          => $pmpro,
				'hook'           => 'pmpro_membership_post_membership_expiry',
				'accepted_args'  => 2,
				'requires'       => $pmpro_requires,
				'requires_label' => $pmpro,
				'fields'         => array( 'level_id' => $level_field ),
				'context'        => function ( $hook_args, $args ) {
					$level_id = isset( $hook_args[1] ) ? (int) $hook_args[1] : 0;
					if ( ! empty( $args['level_id'] ) && (int) $args['level_id'] !== $level_id ) {
						return false;
					}
					return array(
						'level' => array(
							'id'   => $level_id,
							'name' => autoany_pmpro_level_name( $level_id ),
						),
						'user'  => autoany_user_context( (int) $hook_args[0] ),
					);
				},
				'tokens'         => array_merge( array( 'trigger.level.id', 'trigger.level.name' ), $user_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'pmpro/checkout',
			array(
				'label'          => __( 'Paid Memberships Pro: checkout completed', 'perforks-workflow-automations' ),
				'group'          => $pmpro,
				'hook'           => 'pmpro_after_checkout',
				'accepted_args'  => 2,
				'requires'       => $pmpro_requires,
				'requires_label' => $pmpro,
				'fields'         => array( 'level_id' => $level_field ),
				'context'        => function ( $hook_args, $args ) {
					$order = isset( $hook_args[1] ) && is_object( $hook_args[1] ) ? $hook_args[1] : null;
					if ( ! $order ) {
						return false;
					}
					$level_id = (int) $order->membership_id;
					if ( ! empty( $args['level_id'] ) && (int) $args['level_id'] !== $level_id ) {
						return false;
					}
					// Only these fields: never the payment or subscription transaction ids, card or billing data.
					return array(
						'order' => array(
							'id'       => (int) $order->id,
							'code'     => (string) $order->code,
							'total'    => (string) $order->total,
							'subtotal' => (string) $order->subtotal,
							'tax'      => (string) $order->tax,
							'status'   => (string) $order->status,
							'gateway'  => (string) $order->gateway,
							'edit_url' => admin_url( 'admin.php?page=pmpro-orders&id=' . (int) $order->id ),
						),
						'level' => array(
							'id'   => $level_id,
							'name' => autoany_pmpro_level_name( $level_id ),
						),
						'user'  => autoany_user_context( (int) $hook_args[0] ),
					);
				},
				'tokens'         => array_merge( array( 'trigger.order.id', 'trigger.order.code', 'trigger.order.total', 'trigger.order.gateway', 'trigger.level.id', 'trigger.level.name' ), $user_tokens ),
			)
		);

		$member_for_step = function ( $user_id ) {
			if ( ! current_user_can( 'pmpro_edit_members' ) ) {
				return new WP_Error( 'autoany_pmpro_cap', __( 'The recipe owner may not edit members.', 'perforks-workflow-automations' ) );
			}
			$user = autoany_editable_user( $user_id );
			if ( is_wp_error( $user ) ) {
				return $user;
			}
			if ( autoany_commerce_protected_user( $user ) ) {
				return new WP_Error( 'autoany_pmpro_admin', __( 'Administrators cannot be changed from a recipe.', 'perforks-workflow-automations' ) );
			}
			return $user;
		};
		$user_field      = array(
			'type'     => 'int',
			'label'    => __( 'User ID (e.g. {{trigger.user.id}})', 'perforks-workflow-automations' ),
			'required' => true,
		);

		AutoAny_Registry::action(
			'pmpro/change_level',
			array(
				'label'          => __( 'Paid Memberships Pro: give a user a membership level', 'perforks-workflow-automations' ),
				'group'          => $pmpro,
				'dangerous'      => true,
				'requires'       => $pmpro_requires,
				'requires_label' => $pmpro,
				'fields'         => array(
					'user_id'  => $user_field,
					'level_id' => array(
						'tokens'   => false,
						'type'     => 'int',
						'label'    => __( 'Level ID (Memberships → Settings → Levels)', 'perforks-workflow-automations' ),
						'required' => true,
						'help'     => __( 'Paid Memberships Pro removes the other levels this user has in the same level group and cancels their subscriptions at the payment gateway, as when you change the level yourself.', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $member_for_step ) {
					$user = $member_for_step( $args['user_id'] );
					if ( is_wp_error( $user ) ) {
						return $user;
					}
					$level_id = (int) $args['level_id'];
					$name     = autoany_pmpro_level_name( $level_id );
					if ( '' === $name || ! function_exists( 'pmpro_changeMembershipLevel' ) ) {
						/* translators: %s: level id. */
						return new WP_Error( 'autoany_pmpro_level', sprintf( __( 'Membership level %s does not exist.', 'perforks-workflow-automations' ), (string) $level_id ) );
					}
					if ( function_exists( 'pmpro_hasMembershipLevel' ) && pmpro_hasMembershipLevel( $level_id, $user->ID ) ) {
						/* translators: 1: user, 2: level name. */
						return array( 'message' => sprintf( __( '%1$s already has the level %2$s', 'perforks-workflow-automations' ), $user->user_login, $name ) );
					}
					if ( false === pmpro_changeMembershipLevel( $level_id, $user->ID ) ) {
						return new WP_Error( 'autoany_pmpro_change', __( 'Paid Memberships Pro could not change the level.', 'perforks-workflow-automations' ) );
					}
					/* translators: 1: user, 2: level name. */
					return array( 'message' => sprintf( __( '%1$s now has the level %2$s', 'perforks-workflow-automations' ), $user->user_login, $name ) );
				},
			)
		);

		AutoAny_Registry::action(
			'pmpro/cancel_level',
			array(
				'label'          => __( 'Paid Memberships Pro: cancel a membership', 'perforks-workflow-automations' ),
				'group'          => $pmpro,
				'dangerous'      => true,
				'requires'       => $pmpro_requires,
				'requires_label' => $pmpro,
				'fields'         => array(
					'user_id'  => $user_field,
					'level_id' => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Level ID (0 = every level the user has)', 'perforks-workflow-automations' ),
						'help'   => __( 'Paid Memberships Pro also cancels the matching subscription at the payment gateway, as when you cancel it yourself.', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $member_for_step ) {
					$user = $member_for_step( $args['user_id'] );
					if ( is_wp_error( $user ) ) {
						return $user;
					}
					if ( ! function_exists( 'pmpro_cancelMembershipLevel' ) || ! function_exists( 'pmpro_getMembershipLevelsForUser' ) ) {
						return new WP_Error( 'autoany_pmpro_api', __( 'This version of Paid Memberships Pro cannot cancel memberships this way.', 'perforks-workflow-automations' ) );
					}
					$have = array();
					foreach ( (array) pmpro_getMembershipLevelsForUser( $user->ID ) as $level ) {
						$have[] = (int) $level->id;
					}
					$level_id = (int) $args['level_id'];
					$cancel   = $level_id > 0 ? array_intersect( array( $level_id ), $have ) : $have;
					if ( ! $cancel ) {
						/* translators: %s: user login. */
						return array( 'message' => sprintf( __( '%s has no such membership to cancel', 'perforks-workflow-automations' ), $user->user_login ) );
					}
					$names = array();
					foreach ( $cancel as $id ) {
						if ( pmpro_cancelMembershipLevel( $id, $user->ID, 'admin_cancelled' ) ) {
							$names[] = autoany_pmpro_level_name( $id );
						}
					}
					if ( ! $names ) {
						return new WP_Error( 'autoany_pmpro_cancel', __( 'Paid Memberships Pro could not cancel the membership.', 'perforks-workflow-automations' ) );
					}
					/* translators: 1: user login, 2: level names. */
					return array( 'message' => sprintf( __( 'Cancelled for %1$s: %2$s', 'perforks-workflow-automations' ), $user->user_login, implode( ', ', $names ) ) );
				},
			)
		);

		/* ---------- Ultimate Member ---------- */

		$um          = 'Ultimate Member';
		$um_requires = function () {
			return class_exists( 'UM' ) && function_exists( 'UM' );
		};
		$um_status   = function ( $user_id ) {
			return (string) get_user_meta( (int) $user_id, 'account_status', true ); // Where Ultimate Member keeps it.
		};
		$um_statuses = array(
			'approved'                    => __( 'Approved', 'perforks-workflow-automations' ),
			'awaiting_admin_review'       => __( 'Pending administrator review', 'perforks-workflow-automations' ),
			'awaiting_email_confirmation' => __( 'Waiting for email confirmation', 'perforks-workflow-automations' ),
			'inactive'                    => __( 'Inactive', 'perforks-workflow-automations' ),
			'rejected'                    => __( 'Rejected', 'perforks-workflow-automations' ),
		);

		AutoAny_Registry::trigger(
			'um/registered',
			array(
				'label'          => __( 'Ultimate Member: user registers', 'perforks-workflow-automations' ),
				'group'          => $um,
				'hook'           => 'um_registration_complete',
				'accepted_args'  => 3,
				'requires'       => $um_requires,
				'requires_label' => $um,
				'fields'         => array(
					'form_id' => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Only for registration form ID (0 = any; Ultimate Member → Forms)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$form = isset( $hook_args[2] ) && is_array( $hook_args[2] ) && isset( $hook_args[2]['form_id'] ) ? (int) $hook_args[2]['form_id'] : 0;
					if ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form ) {
						return false;
					}
					// The submitted form data (which includes the password) is never stored.
					return array(
						'form_id' => $form,
						'user'    => autoany_user_context( (int) $hook_args[0] ),
					);
				},
				'hydrate'        => function ( $context ) use ( $um_status ) {
					// Ultimate Member sets the account status later in the same request, so it is read when the recipe runs.
					$context['status'] = isset( $context['user']['id'] ) ? $um_status( (int) $context['user']['id'] ) : '';
					return $context;
				},
				'tokens'         => array_merge( array( 'trigger.form_id', 'trigger.status' ), $user_tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'um/approved',
			array(
				'label'          => __( 'Ultimate Member: user is approved', 'perforks-workflow-automations' ),
				'group'          => $um,
				'hook'           => 'um_after_user_is_approved',
				'requires'       => $um_requires,
				'requires_label' => $um,
				'context'        => function ( $hook_args ) {
					return array( 'user' => autoany_user_context( (int) $hook_args[0] ) );
				},
				'tokens'         => $user_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'um/status_changed',
			array(
				'label'          => __( 'Ultimate Member: account status changes', 'perforks-workflow-automations' ),
				'group'          => $um,
				'hook'           => 'um_after_user_status_is_changed',
				'accepted_args'  => 3,
				'requires'       => $um_requires,
				'requires_label' => $um,
				'fields'         => array(
					'to' => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Only when the new status is', 'perforks-workflow-automations' ),
						'default' => '',
						'options' => array( '' => __( 'Any status', 'perforks-workflow-automations' ) ) + $um_statuses,
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$to = (string) $hook_args[0];
					if ( ! empty( $args['to'] ) && $args['to'] !== $to ) {
						return false;
					}
					return array(
						'to'   => $to,
						'from' => isset( $hook_args[2] ) ? (string) $hook_args[2] : '',
						'user' => autoany_user_context( isset( $hook_args[1] ) ? (int) $hook_args[1] : 0 ),
					);
				},
				'tokens'         => array_merge( array( 'trigger.from', 'trigger.to' ), $user_tokens ),
			)
		);

		AutoAny_Registry::action(
			'um/set_status',
			array(
				'label'          => __( 'Ultimate Member: approve, reject or deactivate a user', 'perforks-workflow-automations' ),
				'group'          => $um,
				'dangerous'      => true,
				'requires'       => $um_requires,
				'requires_label' => $um,
				'fields'         => array(
					'user_id' => array(
						'type'     => 'int',
						'label'    => __( 'User ID (e.g. {{trigger.user.id}})', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'status'  => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Do this', 'perforks-workflow-automations' ),
						'default' => 'approve',
						'options' => array(
							'approve'    => __( 'Approve', 'perforks-workflow-automations' ),
							'reject'     => __( 'Reject (only users pending review)', 'perforks-workflow-automations' ),
							'pending'    => __( 'Put back to pending review', 'perforks-workflow-automations' ),
							'deactivate' => __( 'Deactivate', 'perforks-workflow-automations' ),
							'reactivate' => __( 'Reactivate', 'perforks-workflow-automations' ),
						),
						'help'    => __( 'Ultimate Member sends its usual email for the change, if that email is turned on.', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $um_status ) {
					if ( ! current_user_can( 'edit_users' ) ) {
						return new WP_Error( 'autoany_um_cap', __( 'The recipe owner may not edit users.', 'perforks-workflow-automations' ) );
					}
					$user = autoany_editable_user( $args['user_id'] );
					if ( is_wp_error( $user ) ) {
						return $user;
					}
					if ( autoany_commerce_protected_user( $user ) || get_current_user_id() === $user->ID ) {
						return new WP_Error( 'autoany_um_admin', __( 'Administrators cannot be changed from a recipe.', 'perforks-workflow-automations' ) );
					}
					$methods = array(
						'approve'    => 'approve',
						'reject'     => 'reject',
						'pending'    => 'set_as_pending',
						'deactivate' => 'deactivate',
						'reactivate' => 'reactivate',
					);
					$method  = isset( $methods[ $args['status'] ] ) ? $methods[ $args['status'] ] : '';
					$users   = '' !== $method && method_exists( UM(), 'common' ) ? UM()->common()->users() : null;
					if ( ! $users || ! method_exists( $users, $method ) ) {
						return new WP_Error( 'autoany_um_api', __( 'This version of Ultimate Member cannot change the account status this way.', 'perforks-workflow-automations' ) );
					}
					$from = $um_status( $user->ID );
					if ( ! $users->$method( $user->ID ) ) {
						/* translators: 1: user login, 2: current status. */
						return new WP_Error( 'autoany_um_status', sprintf( __( 'Ultimate Member did not allow this change for %1$s (current status: %2$s).', 'perforks-workflow-automations' ), $user->user_login, '' !== $from ? $from : '-' ) );
					}
					$to = $um_status( $user->ID );
					return array(
						/* translators: 1: user login, 2: old status, 3: new status. */
						'message' => sprintf( __( '%1$s: %2$s → %3$s', 'perforks-workflow-automations' ), $user->user_login, '' !== $from ? $from : '-', $to ),
						'status'  => $to,
					);
				},
			)
		);
	}
);
