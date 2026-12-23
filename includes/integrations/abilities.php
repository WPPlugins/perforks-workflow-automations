<?php
/**
 * WordPress Abilities API (6.9+): run any ability that any plugin registered.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'autoany_register',
	function () {
		AutoAny_Registry::action(
			'abilities/execute',
			array(
				'label'          => __( 'Run a WordPress ability of any plugin', 'perforks-workflow-automations' ),
				'group'          => __( 'Any plugin', 'perforks-workflow-automations' ),
				'requires'       => function () {
					return function_exists( 'wp_get_ability' );
				},
				'requires_label' => __( 'WordPress 6.9 or newer (Abilities API)', 'perforks-workflow-automations' ),
				'dangerous'      => true,
				'fields'         => array(
					'ability' => array(
						'tokens'   => false,
						'type'     => 'text',
						'label'    => __( 'Ability', 'perforks-workflow-automations' ),
						'required' => true,
						'suggest'  => 'abilities',
					),
					'input'   => array(
						'type'    => 'json',
						'label'   => __( 'Input', 'perforks-workflow-automations' ),
						'suggest' => 'ability_input',
					),
				),
				'run'            => function ( $args ) {
					// wp_has_ability() first: wp_get_ability() raises a "doing it wrong" notice for an unknown name.
					$ability = function_exists( 'wp_has_ability' ) && wp_has_ability( (string) $args['ability'] ) ? wp_get_ability( (string) $args['ability'] ) : null;
					if ( ! $ability ) {
						/* translators: %s: ability. */
						return new WP_Error( 'autoany_ability', sprintf( __( 'Ability "%s" is not registered.', 'perforks-workflow-automations' ), $args['ability'] ) );
					}
					$input  = $args['input'];
					$schema = $ability->get_input_schema();
					if ( empty( $schema ) || '' === $input || null === $input || array() === $input ) {
						// A schema-less ability takes no input, so a stale saved input (from before it changed) is ignored.
						// Nothing filled in: null lets the ability apply its schema default (and is the only value a schema-less
						// ability accepts). An object or array schema without a default gets an empty value, which is what {} means.
						$wants_empty = $schema && ! array_key_exists( 'default', $schema ) && isset( $schema['type'] ) && array_intersect( (array) $schema['type'], array( 'object', 'array' ) );
						$input       = $wants_empty ? array() : null;
					}
					$result = $ability->execute( $input ); // Runs the ability's own permission check for the recipe owner.
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					return array(
						/* translators: %s: ability. */
						'message' => sprintf( __( 'Ran %s', 'perforks-workflow-automations' ), $args['ability'] ),
						'result'  => autoany_plain( $result ),
					);
				},
			)
		);
	}
);
