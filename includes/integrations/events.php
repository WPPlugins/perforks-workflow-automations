<?php
/**
 * The Events Calendar: create an event. Simply Schedule Appointments: appointment booked, cancelled, rescheduled.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plain data about a Simply Schedule Appointments appointment. Links that carry the customer's private edit key
 * and web-meeting passwords are left out.
 *
 * @param int $appointment_id Appointment id.
 * @return array|null Null when the appointment cannot be read.
 */
function autoany_ssa_appointment( $appointment_id ) {
	$ssa = function_exists( 'ssa' ) && (int) $appointment_id > 0 ? ssa() : null;
	if ( ! $ssa || empty( $ssa->appointment_model ) || ! method_exists( $ssa->appointment_model, 'get' ) ) {
		return null;
	}
	try {
		$row = $ssa->appointment_model->get( (int) $appointment_id );
	} catch ( Exception $e ) {
		return null;
	}
	if ( ! is_array( $row ) || empty( $row['id'] ) ) {
		return null;
	}
	$fields = array();
	$name   = '';
	$email  = '';
	$phone  = '';
	$info   = isset( $row['customer_information'] ) && is_array( $row['customer_information'] ) ? $row['customer_information'] : array();
	foreach ( $info as $key => $value ) {
		if ( ! is_scalar( $value ) ) {
			continue;
		}
		$fields[ (string) $key ] = (string) $value;
		$lower                   = strtolower( (string) $key );
		if ( 'name' === $lower ) {
			$name = (string) $value;
		} elseif ( 'email' === $lower ) {
			$email = (string) $value;
		} elseif ( 'phone' === $lower ) {
			$phone = (string) $value;
		}
	}
	$type_id = isset( $row['appointment_type_id'] ) ? (int) $row['appointment_type_id'] : 0;
	$type    = '';
	if ( $type_id && ! empty( $ssa->appointment_type_model ) && method_exists( $ssa->appointment_type_model, 'get' ) ) {
		try {
			$type_row = $ssa->appointment_type_model->get( $type_id );
			$type     = is_array( $type_row ) && isset( $type_row['title'] ) ? (string) $type_row['title'] : '';
		} catch ( Exception $e ) {
			$type = '';
		}
	}
	$edit_url = method_exists( $ssa->appointment_model, 'get_admin_edit_url' ) ? (string) $ssa->appointment_model->get_admin_edit_url( (int) $row['id'] ) : '';
	return autoany_plain(
		array(
			'id'       => (int) $row['id'],
			'status'   => isset( $row['status'] ) ? (string) $row['status'] : '',
			'type'     => $type,
			'type_id'  => $type_id,
			'start'    => autoany_ssa_local_time( isset( $row['start_date'] ) ? $row['start_date'] : '' ),
			'end'      => autoany_ssa_local_time( isset( $row['end_date'] ) ? $row['end_date'] : '' ),
			'name'     => $name,
			'email'    => $email,
			'phone'    => $phone,
			'fields'   => $fields,
			'timezone' => isset( $row['customer_timezone'] ) ? (string) $row['customer_timezone'] : '',
			'edit_url' => $edit_url,
		)
	);
}

/**
 * A UTC date as Simply Schedule Appointments stores it, in the site's time zone ("2026-12-01 14:30").
 *
 * @param string $utc UTC date (Y-m-d H:i:s).
 * @return string
 */
function autoany_ssa_local_time( $utc ) {
	$ts = '' !== (string) $utc ? strtotime( $utc . ' UTC' ) : false;
	return $ts ? wp_date( 'Y-m-d H:i', $ts ) : '';
}

add_action(
	'autoany_register',
	function () {

		/* ---------- The Events Calendar ---------- */

		$r_tec = function () {
			return class_exists( 'Tribe__Events__Main' ) && function_exists( 'tribe_events' );
		};

		AutoAny_Registry::action(
			'tec/create_event',
			array(
				'label'          => __( 'The Events Calendar: create an event', 'perforks-workflow-automations' ),
				'group'          => 'The Events Calendar',
				'requires'       => $r_tec,
				'requires_label' => 'The Events Calendar',
				'fields'         => array(
					'title'       => array(
						'type'     => 'text',
						'label'    => __( 'Title', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'description' => array(
						'type'  => 'html',
						'label' => __( 'Description', 'perforks-workflow-automations' ),
					),
					'start'       => array(
						'type'     => 'datetime',
						'label'    => __( 'Start (YYYY-MM-DD HH:MM, site time zone)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'end'         => array(
						'type'  => 'datetime',
						'label' => __( 'End (empty = one hour after the start)', 'perforks-workflow-automations' ),
					),
					'all_day'     => array(
						'type'  => 'bool',
						'label' => __( 'All-day event', 'perforks-workflow-automations' ),
					),
					'venue_id'    => array(
						'tokens' => false,
						'type'   => 'int',
						'label'  => __( 'Venue ID (Events → Venues; 0 = none or by name)', 'perforks-workflow-automations' ),
					),
					'venue_name'  => array(
						'tokens' => false, // It picks (or creates) a venue: never from visitor data.
						'type'   => 'text',
						'label'  => __( 'Venue name (used when the Venue ID is 0: an existing venue with this exact name, or a new one)', 'perforks-workflow-automations' ),
					),
					'status'      => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Status', 'perforks-workflow-automations' ),
						'default' => 'draft',
						'options' => array(
							'draft'   => __( 'Draft', 'perforks-workflow-automations' ),
							'pending' => __( 'Pending review', 'perforks-workflow-automations' ),
							'private' => __( 'Private', 'perforks-workflow-automations' ),
							'publish' => __( 'Published', 'perforks-workflow-automations' ),
						),
					),
				),
				'run'            => function ( $args ) {
					$type = get_post_type_object( Tribe__Events__Main::POSTTYPE );
					if ( ! $type || ! current_user_can( $type->cap->create_posts ) || ( in_array( $args['status'], array( 'publish', 'private' ), true ) && ! current_user_can( $type->cap->publish_posts ) ) ) {
						return new WP_Error( 'autoany_tec_cap', __( 'The recipe owner may not create events with this status.', 'perforks-workflow-automations' ) );
					}
					$title = trim( wp_strip_all_tags( (string) $args['title'] ) );
					if ( '' === $title ) {
						return new WP_Error( 'autoany_tec_title', __( 'The event needs a title.', 'perforks-workflow-automations' ) );
					}
					$start = AutoAny_Schedule::parse_local( $args['start'] );
					$end   = '' !== trim( (string) $args['end'] ) ? AutoAny_Schedule::parse_local( $args['end'] ) : ( $start ? $start + HOUR_IN_SECONDS : null );
					if ( ! $start || ! $end ) {
						return new WP_Error( 'autoany_tec_date', __( 'The start or end date is not valid; use YYYY-MM-DD HH:MM.', 'perforks-workflow-automations' ) );
					}
					if ( $end < $start ) {
						return new WP_Error( 'autoany_tec_date_order', __( 'The event cannot end before it starts.', 'perforks-workflow-automations' ) );
					}

					$venue_id = 0;
					if ( (int) $args['venue_id'] > 0 ) {
						$venue = get_post( (int) $args['venue_id'] );
						if ( ! $venue || Tribe__Events__Main::VENUE_POST_TYPE !== $venue->post_type ) {
							/* translators: %d: venue id. */
							return new WP_Error( 'autoany_tec_venue', sprintf( __( 'Venue %d does not exist.', 'perforks-workflow-automations' ), (int) $args['venue_id'] ) );
						}
						$venue_id = (int) $venue->ID;
					} elseif ( '' !== trim( (string) $args['venue_name'] ) ) {
						$name  = trim( wp_strip_all_tags( (string) $args['venue_name'] ) );
						$found = get_posts(
							array(
								'post_type'        => Tribe__Events__Main::VENUE_POST_TYPE,
								'title'            => $name,
								// A public event never shows a venue that is not public itself.
								'post_status'      => 'publish' === $args['status'] ? array( 'publish' ) : array( 'publish', 'private', 'draft', 'pending' ),
								'numberposts'      => 1,
								'fields'           => 'ids',
								'suppress_filters' => false,
							)
						);
						if ( $found ) {
							$venue_id = (int) $found[0];
						} else {
							$vtype = get_post_type_object( Tribe__Events__Main::VENUE_POST_TYPE );
							if ( ! $vtype || ! current_user_can( $vtype->cap->create_posts ) || ! function_exists( 'tribe_venues' ) ) {
								return new WP_Error( 'autoany_tec_venue_cap', __( 'The recipe owner may not create venues.', 'perforks-workflow-automations' ) );
							}
							// The new venue is as visible as the event: a draft event does not publish a venue.
							$venue    = tribe_venues()->set_args(
								array(
									'venue'  => wp_slash( $name ),
									'status' => 'pending' === $args['status'] ? 'draft' : $args['status'],
								)
							)->create();
							$venue_id = $venue instanceof WP_Post ? (int) $venue->ID : 0;
							if ( ! $venue_id ) {
								return new WP_Error( 'autoany_tec_venue_create', __( 'The venue could not be created.', 'perforks-workflow-automations' ) );
							}
						}
					}

					$data = array(
						'title'        => wp_slash( $title ), // The ORM hands its fields to wp_insert_post(), which unslashes them.
						'post_content' => wp_slash( (string) $args['description'] ),
						'status'       => $args['status'],
						'start_date'   => wp_date( 'Y-m-d H:i:s', $start ),
						'end_date'     => wp_date( 'Y-m-d H:i:s', $end ),
						'timezone'     => wp_timezone_string(),
						'all_day'      => (bool) $args['all_day'],
					);
					if ( $venue_id ) {
						$data['venue'] = $venue_id;
					}
					$event = tribe_events()->set_args( $data )->create();
					if ( ! $event instanceof WP_Post ) {
						return new WP_Error( 'autoany_tec_create', __( 'The Events Calendar did not create the event.', 'perforks-workflow-automations' ) );
					}
					return array(
						/* translators: %s: event title. */
						'message'  => sprintf( __( 'Event "%s" created', 'perforks-workflow-automations' ), get_the_title( $event ) ),
						'id'       => (int) $event->ID,
						'url'      => (string) get_permalink( $event ),
						'venue_id' => $venue_id,
					);
				},
			)
		);

		/* ---------- Simply Schedule Appointments ---------- */

		$g_ssa  = 'Simply Schedule Appointments';
		$r_ssa  = function () {
			return function_exists( 'ssa' ) && class_exists( 'SSA_Appointment_Model' );
		};
		$fields = array(
			'type_id' => array(
				'type'  => 'int',
				'label' => __( 'Only for this appointment type ID (0 = any type)', 'perforks-workflow-automations' ),
			),
		);
		$tokens = array( 'trigger.appointment.name', 'trigger.appointment.email', 'trigger.appointment.phone', 'trigger.appointment.start', 'trigger.appointment.type', 'trigger.appointment.fields.Name', 'trigger.appointment.edit_url' );
		$ctx    = function ( $hook_args, $args ) {
			list( $appointment_id, , $before ) = array_pad( $hook_args, 3, array() );
			$appointment                       = autoany_ssa_appointment( $appointment_id );
			if ( ! $appointment || ( ! empty( $args['type_id'] ) && (int) $args['type_id'] !== (int) $appointment['type_id'] ) ) {
				return false;
			}
			$out = array( 'appointment' => $appointment );
			if ( is_array( $before ) && ! empty( $before['start_date'] ) ) {
				$out['previous_start'] = autoany_ssa_local_time( $before['start_date'] );
			}
			return $out;
		};

		AutoAny_Registry::trigger(
			'ssa/booked',
			array(
				'label'          => __( 'Simply Schedule Appointments: appointment booked', 'perforks-workflow-automations' ),
				'group'          => $g_ssa,
				'hook'           => 'ssa/appointment/booked',
				'accepted_args'  => 3,
				'requires'       => $r_ssa,
				'requires_label' => $g_ssa,
				'fields'         => $fields,
				'context'        => function ( $hook_args, $args ) use ( $ctx ) {
					$out = $ctx( $hook_args, $args );
					if ( $out ) {
						unset( $out['previous_start'] ); // Before booking, the "start" was only a reserved slot.
					}
					return $out;
				},
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'ssa/canceled',
			array(
				'label'          => __( 'Simply Schedule Appointments: appointment cancelled', 'perforks-workflow-automations' ),
				'group'          => $g_ssa,
				'hook'           => 'ssa/appointment/canceled',
				'accepted_args'  => 3,
				'requires'       => $r_ssa,
				'requires_label' => $g_ssa,
				'fields'         => $fields,
				'context'        => $ctx,
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'ssa/rescheduled',
			array(
				'label'          => __( 'Simply Schedule Appointments: appointment rescheduled', 'perforks-workflow-automations' ),
				'group'          => $g_ssa,
				'hook'           => 'ssa/appointment/rescheduled',
				'accepted_args'  => 3,
				'requires'       => $r_ssa,
				'requires_label' => $g_ssa,
				'fields'         => $fields,
				'context'        => $ctx,
				'tokens'         => array_merge( array( 'trigger.previous_start' ), $tokens ),
			)
		);
	}
);
