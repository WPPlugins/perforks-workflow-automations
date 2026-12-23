<?php
/**
 * Contact Form 7: a form was submitted.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'autoany_register',
	function () {
		AutoAny_Registry::trigger(
			'cf7/submitted',
			array(
				'label'          => __( 'Contact Form 7: form submitted', 'perforks-workflow-automations' ),
				'group'          => __( 'Forms', 'perforks-workflow-automations' ),
				'hook'           => 'wpcf7_mail_sent',
				'requires'       => function () {
					return class_exists( 'WPCF7_ContactForm' );
				},
				'requires_label' => 'Contact Form 7',
				'fields'         => array(
					'form_id' => array(
						'type'    => 'int',
						'label'   => __( 'Form', 'perforks-workflow-automations' ),
						'suggest' => 'cf7_forms',
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$form = $hook_args[0];
					if ( ! is_object( $form ) || ! method_exists( $form, 'id' ) ) {
						return false;
					}
					if ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== (int) $form->id() ) {
						return false;
					}
					$submission = class_exists( 'WPCF7_Submission' ) ? WPCF7_Submission::get_instance() : null;
					$data       = $submission ? (array) $submission->get_posted_data() : array();
					$fields     = array();
					foreach ( $data as $key => $value ) {
						$fields[ $key ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
					}
					$lines = array();
					foreach ( $fields as $key => $value ) {
						$lines[] = $key . ': ' . $value;
					}
					return array(
						'form'   => array(
							'id'    => (int) $form->id(),
							'title' => $form->title(),
						),
						'fields' => $fields,
						'all'    => implode( "\n", $lines ),
						'page'   => $submission ? (string) $submission->get_meta( 'url' ) : '',
					);
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.your-email', 'trigger.all', 'trigger.page' ),
			)
		);
	}
);
