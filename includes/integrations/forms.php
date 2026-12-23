<?php
/**
 * A form was submitted: WPForms, Mammoth Forms, Fluent Forms, Ninja Forms, Formidable Forms and Forminator.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shape of every form trigger's context: form, fields (key => text), all (one line per field).
 *
 * @param int    $id     Form id.
 * @param string $title  Form title.
 * @param array  $fields Key => array( 'label' => ..., 'value' => ... ).
 * @param array  $extra  Extra keys.
 * @return array
 */
function autoany_form_context( $id, $title, array $fields, array $extra = array() ) {
	$values = array();
	$lines  = array();
	foreach ( $fields as $key => $field ) {
		$value          = is_array( $field['value'] ) ? implode( ', ', array_filter( $field['value'], 'is_scalar' ) ) : (string) $field['value'];
		$values[ $key ] = $value;
		$lines[]        = ( '' !== (string) $field['label'] ? $field['label'] : $key ) . ': ' . $value;
	}
	return array_merge(
		array(
			'form'   => array(
				'id'    => (int) $id,
				'title' => (string) $title,
			),
			'fields' => $values,
			'all'    => implode( "\n", $lines ),
		),
		$extra
	);
}

/**
 * Whether a field type holds a secret that must never reach a trigger's context:
 * passwords, payment card or gateway data, captcha answers.
 *
 * @param string $type Field type of any form plugin.
 * @return bool
 */
function autoany_form_secret_type( $type ) {
	return (bool) preg_match( '/pass|credit|card|stripe|paypal|square|razorpay|mollie|paystack|authorize|captcha|turnstile|honeypot/i', (string) $type );
}

/**
 * One line of text from a field value that may be nested (name parts, address lines, choices).
 *
 * @param mixed $value Value.
 * @return string
 */
function autoany_form_flat( $value ) {
	if ( is_scalar( $value ) || null === $value ) {
		return (string) $value;
	}
	$parts = array();
	foreach ( (array) $value as $part ) {
		$part = autoany_form_flat( is_object( $part ) ? (array) $part : $part );
		if ( '' !== trim( $part ) ) {
			$parts[] = $part;
		}
	}
	return implode( ', ', $parts );
}

add_action(
	'autoany_register',
	function () {
		$group = __( 'Forms', 'perforks-workflow-automations' );

		AutoAny_Registry::trigger(
			'wpforms/submitted',
			array(
				'label'          => __( 'WPForms: form submitted', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'wpforms_process_complete',
				'accepted_args'  => 4,
				'requires'       => function () {
					return function_exists( 'wpforms' );
				},
				'requires_label' => 'WPForms',
				'fields'         => array(
					'form_id' => array(
						'type'    => 'int',
						'label'   => __( 'Form', 'perforks-workflow-automations' ),
						'suggest' => 'wpforms_forms',
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $fields, , $form_data, $entry_id ) = array_pad( $hook_args, 4, 0 );
					$form_id = isset( $form_data['id'] ) ? (int) $form_data['id'] : 0;
					if ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form_id ) {
						return false;
					}
					$out = array();
					foreach ( (array) $fields as $field_id => $field ) {
						if ( isset( $field['type'] ) && autoany_form_secret_type( $field['type'] ) ) {
							continue;
						}
						$out[ (string) $field_id ] = array(
							'label' => isset( $field['name'] ) ? (string) $field['name'] : '',
							'value' => isset( $field['value'] ) ? $field['value'] : '',
						);
					}
					$title = isset( $form_data['settings']['form_title'] ) ? $form_data['settings']['form_title'] : '';
					return autoany_form_context( $form_id, $title, $out, array( 'entry_id' => (int) $entry_id ) );
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.1', 'trigger.all', 'trigger.entry_id' ),
			)
		);

		AutoAny_Registry::trigger(
			'mammoth/submitted',
			array(
				'label'          => __( 'Mammoth Forms: form submitted', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'mammoth_after_submit',
				'accepted_args'  => 5,
				'requires'       => function () {
					return class_exists( 'Mammoth_Submit' );
				},
				'requires_label' => 'Mammoth Forms',
				'fields'         => array(
					'form_id' => array(
						'type'    => 'int',
						'label'   => __( 'Form', 'perforks-workflow-automations' ),
						'suggest' => 'mammoth_forms',
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $entry_id, $form, $raw, $calcs, $visible ) = array_pad( $hook_args, 5, array() );
					$form_id = is_array( $form ) && isset( $form['id'] ) ? (int) $form['id'] : 0;
					if ( ! $form_id || ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form_id ) ) {
						return false;
					}
					$fields = array();
					if ( isset( $form['config'] ) && method_exists( 'Mammoth_Submit', 'display_values' ) ) {
						$fields = (array) Mammoth_Submit::display_values( $form['config'], (array) $raw, (array) $visible );
					}
					$totals = array();
					foreach ( (array) $calcs as $key => $value ) {
						if ( is_scalar( $value ) ) {
							$totals[ $key ] = $value;
						}
					}
					return autoany_form_context(
						$form_id,
						isset( $form['title'] ) ? $form['title'] : '',
						$fields,
						array(
							'entry_id' => (int) $entry_id,
							'calcs'    => $totals,
						)
					);
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.email', 'trigger.all', 'trigger.calcs.total', 'trigger.entry_id' ),
			)
		);

		AutoAny_Registry::trigger(
			'fluentform/submitted',
			array(
				'label'          => __( 'Fluent Forms: form submitted', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'fluentform/submission_inserted',
				'accepted_args'  => 3,
				'requires'       => function () {
					return defined( 'FLUENTFORM' );
				},
				'requires_label' => 'Fluent Forms',
				'fields'         => array(
					'form_id' => array(
						'type'  => 'int',
						'label' => __( 'Form ID (Fluent Forms → Forms; empty = any form)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $entry_id, $data, $form ) = array_pad( $hook_args, 3, null );
					$form_id = is_object( $form ) && isset( $form->id ) ? (int) $form->id : 0;
					if ( ! $form_id || ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form_id ) ) {
						return false;
					}
					$inputs = class_exists( '\FluentForm\App\Modules\Form\FormFieldsParser' ) ? (array) \FluentForm\App\Modules\Form\FormFieldsParser::getEntryInputs( $form, array( 'admin_label', 'element' ) ) : array();
					$fields = array();
					foreach ( $inputs as $name => $input ) {
						$element = isset( $input['element'] ) ? (string) $input['element'] : '';
						if ( autoany_form_secret_type( $element ) ) {
							continue;
						}
						$fields[ (string) $name ] = array(
							'label' => isset( $input['admin_label'] ) ? (string) $input['admin_label'] : '',
							'value' => is_array( $data ) && isset( $data[ $name ] ) ? autoany_form_flat( $data[ $name ] ) : '',
						);
					}
					return autoany_form_context( $form_id, isset( $form->title ) ? $form->title : '', $fields, array( 'entry_id' => (int) $entry_id ) );
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.email', 'trigger.all', 'trigger.entry_id' ),
			)
		);

		AutoAny_Registry::trigger(
			'ninja-forms/submitted',
			array(
				'label'          => __( 'Ninja Forms: form submitted', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'ninja_forms_after_submission',
				'requires'       => function () {
					return class_exists( 'Ninja_Forms' );
				},
				'requires_label' => 'Ninja Forms',
				'fields'         => array(
					'form_id' => array(
						'type'  => 'int',
						'label' => __( 'Form ID (Ninja Forms → Dashboard; empty = any form)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$data    = isset( $hook_args[0] ) && is_array( $hook_args[0] ) ? $hook_args[0] : array();
					$form_id = isset( $data['form_id'] ) ? (int) $data['form_id'] : 0;
					if ( ! $form_id || ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form_id ) ) {
						return false;
					}
					$skip   = array( 'submit', 'html', 'hr', 'note', 'spam', 'confirm' );
					$fields = array();
					foreach ( isset( $data['fields'] ) ? (array) $data['fields'] : array() as $field ) {
						$type = isset( $field['type'] ) ? (string) $field['type'] : '';
						if ( ! is_array( $field ) || in_array( $type, $skip, true ) || autoany_form_secret_type( $type ) ) {
							continue;
						}
						$key            = isset( $field['key'] ) && '' !== (string) $field['key'] ? (string) $field['key'] : (string) ( isset( $field['id'] ) ? $field['id'] : count( $fields ) + 1 );
						$fields[ $key ] = array(
							'label' => isset( $field['label'] ) ? wp_strip_all_tags( (string) $field['label'] ) : '',
							'value' => isset( $field['value'] ) ? autoany_form_flat( $field['value'] ) : '',
						);
					}
					return autoany_form_context(
						$form_id,
						isset( $data['settings']['title'] ) ? $data['settings']['title'] : '',
						$fields,
						array( 'entry_id' => isset( $data['actions']['save']['sub_id'] ) ? (int) $data['actions']['save']['sub_id'] : 0 )
					);
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.email', 'trigger.all', 'trigger.entry_id' ),
			)
		);

		AutoAny_Registry::trigger(
			'formidable/submitted',
			array(
				'label'          => __( 'Formidable Forms: form submitted', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'frm_after_create_entry',
				'accepted_args'  => 2,
				'requires'       => function () {
					return class_exists( 'FrmEntry' );
				},
				'requires_label' => 'Formidable Forms',
				'fields'         => array(
					'form_id' => array(
						'type'  => 'int',
						'label' => __( 'Form ID (Formidable → Forms; empty = any form)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $entry_id, $form_id ) = array_map( 'absint', array_pad( $hook_args, 2, 0 ) );
					if ( ! $entry_id || ! $form_id || ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form_id ) ) {
						return false;
					}
					if ( ! class_exists( 'FrmEntry' ) || ! class_exists( 'FrmField' ) || ! class_exists( 'FrmForm' ) ) {
						return false;
					}
					$entry = FrmEntry::getOne( $entry_id, true );
					if ( ! $entry || ! empty( $entry->is_draft ) ) {
						return false; // Drafts are saved, not submitted.
					}
					$metas  = isset( $entry->metas ) ? (array) $entry->metas : array();
					$skip   = array( 'submit', 'html', 'divider', 'end_divider', 'break', 'summary', 'form' );
					$fields = array();
					foreach ( (array) FrmField::get_all_for_form( $form_id ) as $field ) {
						if ( ! is_object( $field ) || in_array( $field->type, $skip, true ) || autoany_form_secret_type( $field->type ) ) {
							continue;
						}
						$value = isset( $metas[ $field->id ] ) ? $metas[ $field->id ] : '';
						if ( 'file' === $field->type ) {
							// Uploads are stored as attachment ids: give their addresses, never their contents.
							$value = array_filter( array_map( 'wp_get_attachment_url', array_map( 'absint', (array) $value ) ) );
						}
						$fields[ (string) $field->field_key ] = array(
							'label' => (string) $field->name,
							'value' => autoany_form_flat( $value ),
						);
					}
					$form = FrmForm::getOne( $form_id );
					return autoany_form_context( $form_id, $form && isset( $form->name ) ? $form->name : '', $fields, array( 'entry_id' => $entry_id ) );
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.email', 'trigger.all', 'trigger.entry_id' ),
			)
		);

		AutoAny_Registry::trigger(
			'forminator/submitted',
			array(
				'label'          => __( 'Forminator: form submitted', 'perforks-workflow-automations' ),
				'group'          => $group,
				'hook'           => 'forminator_custom_form_submit_before_set_fields',
				'accepted_args'  => 3,
				'requires'       => function () {
					return class_exists( 'Forminator_API' );
				},
				'requires_label' => 'Forminator',
				'fields'         => array(
					'form_id' => array(
						'type'  => 'int',
						'label' => __( 'Form ID (Forminator → Forms; empty = any form)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					list( $entry, $form_id, $items ) = array_pad( $hook_args, 3, null );
					$form_id = (int) $form_id;
					if ( ! $form_id || ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $form_id ) ) {
						return false;
					}
					// Only finished submissions: not spam, a saved draft, an abandoned form or a payment still pending.
					if ( ! is_object( $entry ) || ! isset( $entry->status ) || 'active' !== $entry->status ) {
						return false;
					}
					$model  = class_exists( 'Forminator_Base_Form_Model' ) ? Forminator_Base_Form_Model::get_model( $form_id ) : null;
					$labels = array();
					foreach ( is_object( $model ) && method_exists( $model, 'get_fields' ) ? (array) $model->get_fields() : array() as $field ) {
						if ( is_object( $field ) && isset( $field->slug ) ) {
							$labels[ (string) $field->slug ] = (string) $field->field_label;
						}
					}
					$fields = array();
					foreach ( (array) $items as $item ) {
						$name = is_array( $item ) && isset( $item['name'] ) ? (string) $item['name'] : '';
						$type = preg_replace( '/-\d+$/', '', $name );
						if ( '' === $name || '_' === $name[0] || autoany_form_secret_type( $type ) ) {
							continue;
						}
						$value = isset( $item['value'] ) ? $item['value'] : '';
						if ( 'upload' === $type ) {
							// Keep only the addresses of the uploaded files, not their paths on the server.
							$file  = is_array( $value ) && isset( $value['file'] ) ? (array) $value['file'] : array();
							$value = isset( $file['file_url'] ) ? $file['file_url'] : '';
						}
						$fields[ $name ] = array(
							'label' => isset( $labels[ $name ] ) ? $labels[ $name ] : '',
							'value' => autoany_form_flat( $value ),
						);
					}
					$title = is_object( $model ) && isset( $model->settings['formName'] ) ? $model->settings['formName'] : get_the_title( $form_id );
					return autoany_form_context( $form_id, $title, $fields, array( 'entry_id' => isset( $entry->entry_id ) ? (int) $entry->entry_id : 0 ) );
				},
				'tokens'         => array( 'trigger.form.title', 'trigger.fields.email-1', 'trigger.all', 'trigger.entry_id' ),
			)
		);
	}
);
