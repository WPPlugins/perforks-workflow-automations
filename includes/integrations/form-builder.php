<?php
/**
 * Create a form in a form plugin (Contact Form 7, Mammoth Forms, WPForms, Fluent Forms, Ninja Forms,
 * Formidable Forms, Forminator) from a simple list of fields.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read the field list of the "Create a form" step. One field per line:
 *   Label | type | required
 *   Country | select: Greece, Cyprus, Other | required
 * Types: text, email, tel, url, number, date, textarea, select, radio, checkbox (default text).
 *
 * @param string $text Lines.
 * @return array[]|WP_Error Each: label, type, required (bool), options (string[]), key.
 */
function autoany_parse_form_fields( $text ) {
	$types  = array( 'text', 'email', 'tel', 'url', 'number', 'date', 'textarea', 'select', 'radio', 'checkbox' );
	$fields = array();
	$keys   = array();
	foreach ( preg_split( '/\r\n|\r|\n/', (string) $text ) as $n => $line ) {
		if ( '' === trim( $line ) ) {
			continue;
		}
		$parts    = array_map( 'trim', explode( '|', $line ) );
		$label    = sanitize_text_field( $parts[0] );
		$type     = 'text';
		$options  = array();
		$required = false;
		foreach ( array_slice( $parts, 1 ) as $part ) {
			if ( in_array( strtolower( $part ), array( 'required', '*', 'yes' ), true ) ) {
				$required = true;
				continue;
			}
			$bits = array_map( 'trim', explode( ':', $part, 2 ) );
			if ( in_array( strtolower( $bits[0] ), $types, true ) ) {
				$type = strtolower( $bits[0] );
				if ( isset( $bits[1] ) ) {
					$options = array_values( array_filter( array_map( 'sanitize_text_field', explode( ',', str_replace( '"', '', $bits[1] ) ) ), 'strlen' ) );
				}
			}
		}
		if ( '' === $label ) {
			/* translators: %d: line number. */
			return new WP_Error( 'autoany_form_label', sprintf( __( 'Line %d of the fields has no label.', 'perforks-workflow-automations' ), $n + 1 ) );
		}
		if ( in_array( $type, array( 'select', 'radio' ), true ) && ! $options ) {
			/* translators: %s: field label. */
			return new WP_Error( 'autoany_form_options', sprintf( __( 'The field "%s" needs choices, e.g. "select: A, B, C".', 'perforks-workflow-automations' ), $label ) );
		}
		$key = sanitize_key( remove_accents( str_replace( ' ', '-', $label ) ) );
		$key = '' === $key || is_numeric( $key[0] ) ? 'field-' . ( count( $fields ) + 1 ) : $key;
		$try = $key;
		// Some plugins turn "-" into "_": "First name" and "First_name" must not end up with the same key.
		for ( $i = 2; isset( $keys[ str_replace( '-', '_', $try ) ] ); $i++ ) {
			$try = $key . '-' . $i;
		}
		$keys[ str_replace( '-', '_', $try ) ] = true;
		$fields[]     = array(
			'label'    => $label,
			'type'     => $type,
			'required' => $required,
			'options'  => $options,
			'key'      => $try,
		);
		if ( count( $fields ) > 50 ) {
			return new WP_Error( 'autoany_form_many', __( 'A form can have up to 50 fields.', 'perforks-workflow-automations' ) );
		}
	}
	if ( ! $fields ) {
		return new WP_Error( 'autoany_form_empty', __( 'Add at least one field, one per line.', 'perforks-workflow-automations' ) );
	}
	return $fields;
}

/**
 * Note the key a plugin saved for a field, by label (a repeated label gets " (2)", " (3)"...).
 * The step returns this list, so recipes know the {{trigger.fields.<key>}} of each field.
 *
 * @param array  $keys  Label => key, changed in place.
 * @param string $label Field label.
 * @param string $key   Key the plugin saved.
 */
function autoany_form_note_key( array &$keys, $label, $key ) {
	$name = $label;
	for ( $i = 2; isset( $keys[ $name ] ); $i++ ) {
		$name = $label . ' (' . $i . ')';
	}
	$keys[ $name ] = (string) $key;
}

/**
 * Create a Contact Form 7 form: its form-tags, a mail that lists every field, and Reply-To from the first email field.
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @param string  $to     Mail recipient.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_cf7_form( $title, array $fields, $to ) {
	if ( ! class_exists( 'WPCF7_ContactForm' ) || ! function_exists( 'wpcf7_save_contact_form' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'Contact Form 7 is not active.', 'perforks-workflow-automations' ) );
	}
	if ( ! current_user_can( 'wpcf7_edit_contact_forms' ) ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create Contact Form 7 forms.', 'perforks-workflow-automations' ) );
	}
	$form  = '';
	$body  = '';
	$reply = '';
	$keys  = array();
	foreach ( $fields as $f ) {
		// Square brackets would open or close a form-tag or mail-tag, and a double quote would end a choice.
		$f['label']   = trim( str_replace( array( '[', ']' ), '', $f['label'] ) );
		$f['options'] = array_values( array_filter( array_map( 'trim', str_replace( array( '[', ']', '"' ), '', $f['options'] ) ), 'strlen' ) );
		if ( in_array( $f['type'], array( 'select', 'radio' ), true ) && ! $f['options'] ) {
			/* translators: %s: field label. */
			return new WP_Error( 'autoany_form_options', sprintf( __( 'The field "%s" needs choices without square brackets or double quotes.', 'perforks-workflow-automations' ), $f['label'] ) );
		}
		autoany_form_note_key( $keys, $f['label'], $f['key'] );
		$star = $f['required'] && 'radio' !== $f['type'] ? '*' : '';
		$opts = '';
		foreach ( $f['options'] as $option ) {
			$opts .= ' "' . $option . '"';
		}
		$tag   = 'checkbox' === $f['type'] && ! $f['options'] ? 'acceptance ' . $f['key'] . ( $f['required'] ? '' : ' optional' ) . ']' . esc_html( $f['label'] ) . '[/acceptance' : $f['type'] . $star . ' ' . $f['key'] . ( 'radio' === $f['type'] ? ' use_label_element default:1' : '' ) . $opts;
		$form .= 'checkbox' === $f['type'] && ! $f['options'] ? '[' . $tag . "]\n\n" : '<label> ' . esc_html( $f['label'] ) . "\n    [" . $tag . "] </label>\n\n";
		$body .= $f['label'] . ': [' . $f['key'] . "]\n";
		if ( '' === $reply && 'email' === $f['type'] ) {
			$reply = 'Reply-To: [' . $f['key'] . ']';
		}
	}
	$form    .= '[submit "' . str_replace( '"', '', __( 'Send', 'perforks-workflow-automations' ) ) . '"]';
	$template = WPCF7_ContactForm::get_template( array( 'title' => $title ) );
	$mail     = (array) $template->prop( 'mail' );
	/* translators: %s: form title. */
	$mail['subject']            = '[_site_title] ' . sprintf( __( 'New entry: %s', 'perforks-workflow-automations' ), $title );
	$mail['body']               = $body . "\n--\n[_site_title] ([_site_url])";
	$mail['recipient']          = $to;
	$mail['additional_headers'] = $reply;
	$cf                         = wpcf7_save_contact_form(
		array(
			'title' => $title,
			'form'  => $form,
			'mail'  => $mail,
		)
	);
	if ( ! $cf || ! $cf->id() ) {
		return new WP_Error( 'autoany_form_save', __( 'Contact Form 7 did not save the form.', 'perforks-workflow-automations' ) );
	}
	$saved = wpcf7_contact_form( $cf->id() ); // Loaded again: the short id (hash) in the shortcode is made on saving.
	return array(
		'id'        => (int) $cf->id(),
		'shortcode' => $saved ? $saved->shortcode() : '[contact-form-7 id="' . (int) $cf->id() . '"]',
		'keys'      => $keys,
	);
}

/**
 * Create a Mammoth Forms form.
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_mammoth_form( $title, array $fields ) {
	if ( ! class_exists( 'Mammoth_Forms' ) || ! method_exists( 'Mammoth_Forms', 'create' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'Mammoth Forms is not active.', 'perforks-workflow-automations' ) );
	}
	$cap = class_exists( 'Mammoth_Admin' ) && method_exists( 'Mammoth_Admin', 'capability' ) ? Mammoth_Admin::capability() : 'manage_options';
	if ( ! current_user_can( $cap ) ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create Mammoth Forms forms.', 'perforks-workflow-automations' ) );
	}
	$map    = array(
		'tel'  => 'text',
		'url'  => 'text',
		'date' => 'text',
	);
	$config = array( 'fields' => array() );
	$keys   = array();
	foreach ( array_values( $fields ) as $i => $f ) {
		$type = isset( $map[ $f['type'] ] ) ? $map[ $f['type'] ] : $f['type'];
		if ( 'checkbox' === $type && $f['options'] ) {
			$type = 'checkboxes';
		}
		$one = array(
			'id'       => 'f' . ( $i + 1 ),
			'type'     => $type,
			'key'      => str_replace( '-', '_', $f['key'] ),
			'label'    => $f['label'],
			'width'    => 100,
			'required' => $f['required'] ? 'yes' : 'no',
		);
		if ( $f['options'] ) {
			$one['options'] = array();
			foreach ( $f['options'] as $option ) {
				$one['options'][] = array(
					'label' => $option,
					'value' => $option,
				);
			}
		}
		$config['fields'][] = $one;
		autoany_form_note_key( $keys, $f['label'], $one['key'] );
	}
	$id = (int) Mammoth_Forms::create( $title, $config );
	if ( $id <= 0 ) {
		return new WP_Error( 'autoany_form_save', __( 'Mammoth Forms did not save the form.', 'perforks-workflow-automations' ) );
	}
	return array(
		'id'        => $id,
		'shortcode' => '[mammoth id="' . $id . '"]',
		'keys'      => $keys,
	);
}

/**
 * The field type a form plugin uses for each type of the field list ("" = the plugin has no such field).
 *
 * @param string $plugin Plugin: wpforms, fluentform, ninja, formidable, forminator.
 * @param array  $field  Parsed field.
 * @return string
 */
function autoany_form_field_type( $plugin, array $field ) {
	$maps = array(
		// WPForms Lite has no phone, website or date field (they are WPForms Pro fields): plain text instead.
		'wpforms'    => array(
			'tel'  => 'text',
			'url'  => 'text',
			'date' => 'text',
		),
		// The phone field is a Fluent Forms Pro field: plain text instead.
		'fluentform' => array(
			'text'     => 'input_text',
			'email'    => 'input_email',
			'tel'      => 'input_text',
			'url'      => 'input_url',
			'number'   => 'input_number',
			'date'     => 'input_date',
			'textarea' => 'textarea',
			'select'   => 'select',
			'radio'    => 'input_radio',
			'checkbox' => 'input_checkbox',
		),
		// Ninja Forms has no website field: plain text instead.
		'ninja'      => array(
			'text'     => 'textbox',
			'email'    => 'email',
			'tel'      => 'phone',
			'url'      => 'textbox',
			'number'   => 'number',
			'date'     => 'date',
			'textarea' => 'textarea',
			'select'   => 'listselect',
			'radio'    => 'listradio',
			'checkbox' => 'listcheckbox',
		),
		// The date field is a Formidable Forms Pro field: plain text instead.
		'formidable' => array(
			'tel'  => 'phone',
			'date' => 'text',
		),
		'forminator' => array(
			'tel' => 'phone',
		),
	);
	$type = isset( $maps[ $plugin ][ $field['type'] ] ) ? $maps[ $plugin ][ $field['type'] ] : $field['type'];
	if ( 'ninja' === $plugin && 'checkbox' === $field['type'] && ! $field['options'] ) {
		$type = 'checkbox'; // One box to tick, e.g. a consent.
	}
	return $type;
}

/**
 * Choices of a field: its own, or for a lone checkbox ("I agree") one choice with its label.
 *
 * @param array $field Parsed field.
 * @return string[]
 */
function autoany_form_field_choices( array $field ) {
	if ( $field['options'] ) {
		return $field['options'];
	}
	return 'checkbox' === $field['type'] ? array( $field['label'] ) : array();
}

/**
 * Create a WPForms form (WPForms Lite or Pro).
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_wpforms_form( $title, array $fields ) {
	$handler = function_exists( 'wpforms' ) && function_exists( 'wpforms_current_user_can' ) && method_exists( wpforms(), 'obj' ) ? wpforms()->obj( 'form' ) : null;
	if ( ! $handler || ! method_exists( $handler, 'add' ) || ! method_exists( $handler, 'update' ) || ! method_exists( $handler, 'get' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'WPForms is not active.', 'perforks-workflow-automations' ) );
	}
	if ( ! wpforms_current_user_can( 'create_forms' ) ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create WPForms forms.', 'perforks-workflow-automations' ) );
	}
	// "builder => false": WPForms adds its default notification (to the site admin) and confirmation message.
	$id   = $handler->add( $title, array(), array( 'builder' => false ) );
	$data = $id && ! is_wp_error( $id ) ? $handler->get( $id, array( 'content_only' => true ) ) : false;
	if ( ! is_array( $data ) ) {
		return new WP_Error( 'autoany_form_save', __( 'WPForms did not save the form.', 'perforks-workflow-automations' ) );
	}
	$data['fields'] = array();
	$keys           = array();
	foreach ( array_values( $fields ) as $i => $f ) {
		$fid = (string) ( $i + 1 );
		autoany_form_note_key( $keys, $f['label'], $fid );
		$one = array(
			'id'          => $fid,
			'type'        => autoany_form_field_type( 'wpforms', $f ),
			'label'       => $f['label'],
			'description' => '',
			'required'    => $f['required'] ? '1' : '',
			'size'        => 'medium',
			'placeholder' => '',
			'css'         => '',
		);
		$choices = autoany_form_field_choices( $f );
		if ( in_array( $f['type'], array( 'select', 'radio', 'checkbox' ), true ) ) {
			$one['choices'] = array();
			foreach ( $choices as $n => $choice ) {
				$one['choices'][ $n + 1 ] = array(
					'label' => $choice,
					'value' => '',
					'image' => '',
				);
			}
			if ( 'select' === $f['type'] ) {
				$one['style'] = 'classic';
			}
			if ( 'checkbox' === $f['type'] && ! $f['options'] ) {
				$one['label_hide'] = '1'; // The box says it already.
			}
		}
		$data['fields'][ $fid ] = $one;
	}
	$data['field_id'] = count( $data['fields'] ) + 1;
	if ( ! $handler->update( $id, $data ) ) {
		return new WP_Error( 'autoany_form_save', __( 'WPForms did not save the form.', 'perforks-workflow-automations' ) );
	}
	return array(
		'id'        => (int) $id,
		'shortcode' => '[wpforms id="' . (int) $id . '"]',
		'keys'      => $keys,
	);
}

/**
 * Create a Fluent Forms form from the plugin's own field defaults.
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_fluentform_form( $title, array $fields ) {
	if ( ! class_exists( '\FluentForm\App\Services\Form\FormService' ) || ! function_exists( 'fluentformLoadFile' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'Fluent Forms is not active.', 'perforks-workflow-automations' ) );
	}
	if ( ! class_exists( '\FluentForm\App\Modules\Acl\Acl' ) || ! \FluentForm\App\Modules\Acl\Acl::hasPermission( 'fluentform_forms_manager' ) ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create Fluent Forms forms.', 'perforks-workflow-automations' ) );
	}
	$defaults = fluentformLoadFile( 'Services/FormBuilder/DefaultElements.php' );
	$elements = is_array( $defaults ) && isset( $defaults['general'] ) ? $defaults['general'] : array();
	$items    = array();
	$keys     = array();
	foreach ( array_values( $fields ) as $i => $f ) {
		$type = autoany_form_field_type( 'fluentform', $f );
		if ( ! isset( $elements[ $type ]['settings'], $elements[ $type ]['attributes'] ) ) {
			/* translators: %s: field label. */
			return new WP_Error( 'autoany_form_type', sprintf( __( 'Fluent Forms has no field for "%s".', 'perforks-workflow-automations' ), $f['label'] ) );
		}
		$item                                  = $elements[ $type ];
		$item['attributes']['name']            = str_replace( '-', '_', $f['key'] );
		autoany_form_note_key( $keys, $f['label'], $item['attributes']['name'] );
		$item['attributes']['placeholder']     = '';
		$item['settings']['label']             = $f['label'];
		$item['settings']['admin_field_label'] = $f['label'];
		$item['uniqElKey']                     = 'el_' . str_replace( '.', '', uniqid( (string) $i, true ) );
		$item['settings']['validation_rules']['required']['value'] = (bool) $f['required'];
		if ( 'input_date' === $type ) {
			$item['settings']['date_format']     = 'Y-m-d';
			$item['settings']['is_time_enabled'] = false;
		}
		if ( isset( $item['settings']['advanced_options'] ) ) {
			$item['settings']['advanced_options'] = array();
			foreach ( autoany_form_field_choices( $f ) as $choice ) {
				$item['settings']['advanced_options'][] = array(
					'label'      => $choice,
					'value'      => $choice,
					'calc_value' => '',
					'image'      => '',
				);
			}
		}
		$items[] = $item;
	}
	try {
		$service = new \FluentForm\App\Services\Form\FormService();
		$form    = $service->store(
			array(
				'type'       => 'form',
				'predefined' => 'blank_form',
			)
		);
	} catch ( Exception $e ) {
		return new WP_Error( 'autoany_form_save', __( 'Fluent Forms did not save the form.', 'perforks-workflow-automations' ) );
	}
	$layout = is_object( $form ) && ! empty( $form->id ) ? json_decode( (string) $form->form_fields, true ) : null;
	if ( ! is_array( $layout ) ) {
		return new WP_Error( 'autoany_form_save', __( 'Fluent Forms did not save the form.', 'perforks-workflow-automations' ) );
	}
	$layout['fields'] = $items;
	if ( isset( $layout['submitButton']['settings']['button_ui'] ) ) {
		$layout['submitButton']['settings']['button_ui']['text'] = __( 'Send', 'perforks-workflow-automations' );
	}
	$form->title       = $title;
	$form->form_fields = wp_json_encode( $layout );
	$form->save();
	return array(
		'id'        => (int) $form->id,
		'shortcode' => '[fluentform id="' . (int) $form->id . '"]',
		'keys'      => $keys,
	);
}

/**
 * Create a Ninja Forms form: its fields, a submit button, "Record Submission" and a success message.
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_ninja_form( $title, array $fields ) {
	if ( ! function_exists( 'Ninja_Forms' ) || ! class_exists( 'WPN_Helper' ) || ! method_exists( 'WPN_Helper', 'build_nf_cache' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'Ninja Forms is not active.', 'perforks-workflow-automations' ) );
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Ninja Forms' own capability filter for managing forms.
	if ( ! current_user_can( apply_filters( 'ninja_forms_admin_all_forms_capabilities', 'manage_options' ) ) ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create Ninja Forms forms.', 'perforks-workflow-automations' ) );
	}
	$form = Ninja_Forms()->form()->get();
	$form->update_settings(
		array(
			'title'             => $title,
			'key'               => '',
			'created_at'        => current_time( 'mysql' ),
			'default_label_pos' => 'above',
			'show_title'        => 1,
			'clear_complete'    => 1,
			'hide_complete'     => 1,
		)
	)->save();
	$form_id = (int) $form->get_id();
	if ( $form_id <= 0 ) {
		return new WP_Error( 'autoany_form_save', __( 'Ninja Forms did not save the form.', 'perforks-workflow-automations' ) );
	}
	$list = array();
	foreach ( array_values( $fields ) as $i => $f ) {
		$type     = autoany_form_field_type( 'ninja', $f );
		$settings = array(
			'label'      => $f['label'],
			'key'        => str_replace( '-', '_', $f['key'] ),
			'type'       => $type,
			'label_pos'  => 'above',
			'required'   => $f['required'] ? 1 : 0,
			'order'      => $i + 1,
			'created_at' => current_time( 'mysql' ),
		);
		if ( 0 === strpos( $type, 'list' ) ) {
			$settings['options'] = array();
			foreach ( autoany_form_field_choices( $f ) as $n => $choice ) {
				$settings['options'][] = array(
					'label'    => $choice,
					'value'    => $choice,
					'calc'     => '',
					'selected' => 0,
					'order'    => $n,
				);
			}
		}
		if ( 'checkbox' === $type ) {
			$settings['checked_value']   = __( 'Yes', 'perforks-workflow-automations' );
			$settings['unchecked_value'] = __( 'No', 'perforks-workflow-automations' );
		}
		$list[] = $settings;
	}
	$list[] = array(
		'label'            => __( 'Send', 'perforks-workflow-automations' ),
		'key'              => 'submit',
		'type'             => 'submit',
		'processing_label' => __( 'Sending', 'perforks-workflow-automations' ),
		'order'            => count( $list ) + 1,
		'created_at'       => current_time( 'mysql' ),
	);
	$keys = array();
	foreach ( $list as $settings ) {
		$field = Ninja_Forms()->form( $form_id )->field()->get();
		$field->update_settings( $settings )->save();
		if ( 'submit' !== $settings['type'] ) {
			$saved = $field->get_setting( 'key' );
			autoany_form_note_key( $keys, $settings['label'], '' !== (string) $saved ? $saved : $settings['key'] );
		}
	}
	$actions = array(
		array(
			'type'   => 'save',
			'label'  => __( 'Record Submission', 'perforks-workflow-automations' ),
			'active' => 1,
		),
		array(
			'type'        => 'successmessage',
			'label'       => __( 'Success Message', 'perforks-workflow-automations' ),
			'active'      => 1,
			'success_msg' => '<p>' . esc_html__( 'Thank you, your message was sent.', 'perforks-workflow-automations' ) . '</p>',
		),
	);
	foreach ( $actions as $settings ) {
		$settings['created_at'] = current_time( 'mysql' );
		Ninja_Forms()->form( $form_id )->action()->get()->update_settings( $settings )->save();
	}
	WPN_Helper::build_nf_cache( $form_id ); // Ninja Forms shows forms from this cache.
	return array(
		'id'        => $form_id,
		'shortcode' => '[ninja_form id=' . $form_id . ']',
		'keys'      => $keys,
	);
}

/**
 * Create a Formidable Forms form: its fields, a submit button and the default "On submit" message.
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_formidable_form( $title, array $fields ) {
	if ( ! class_exists( 'FrmForm' ) || ! class_exists( 'FrmField' ) || ! class_exists( 'FrmFieldsHelper' ) || ! method_exists( 'FrmFieldsHelper', 'setup_new_vars' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'Formidable Forms is not active.', 'perforks-workflow-automations' ) );
	}
	// Formidable's own check: its "frm_edit_forms" capability, which it also grants to every administrator.
	$denied = method_exists( 'FrmAppHelper', 'permission_nonce_error' ) ? false !== FrmAppHelper::permission_nonce_error( 'frm_edit_forms' ) : ! current_user_can( 'frm_edit_forms' );
	if ( $denied ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create Formidable Forms forms.', 'perforks-workflow-automations' ) );
	}
	$form_id = (int) FrmForm::create(
		array(
			'name'        => $title,
			'description' => '',
			'form_key'    => '',
			'options'     => array(
				'antispam'           => 1,
				'on_submit_migrated' => 1,
			),
		)
	);
	if ( $form_id <= 0 ) {
		return new WP_Error( 'autoany_form_save', __( 'Formidable Forms did not save the form.', 'perforks-workflow-automations' ) );
	}
	$keys = array();
	foreach ( array_values( $fields ) as $f ) {
		$values              = FrmFieldsHelper::setup_new_vars( autoany_form_field_type( 'formidable', $f ), $form_id );
		$values['name']      = $f['label'];
		$values['field_key'] = str_replace( '-', '_', $f['key'] );
		$values['required']  = $f['required'] ? 1 : 0;
		if ( in_array( $f['type'], array( 'select', 'radio', 'checkbox' ), true ) ) {
			$values['options'] = array();
			foreach ( autoany_form_field_choices( $f ) as $choice ) {
				$values['options'][] = array(
					'label' => $choice,
					'value' => $choice,
				);
			}
		}
		$field_id = FrmField::create( $values );
		if ( ! $field_id ) {
			/* translators: %s: field label. */
			return new WP_Error( 'autoany_form_save', sprintf( __( 'Formidable Forms did not save the field "%s".', 'perforks-workflow-automations' ), $f['label'] ) );
		}
		// Formidable keeps field keys unique on the whole site, so "email" may have been saved as "email2".
		$saved = FrmField::getOne( $field_id );
		autoany_form_note_key( $keys, $f['label'], $saved && isset( $saved->field_key ) ? $saved->field_key : $values['field_key'] );
	}
	if ( class_exists( 'FrmSubmitHelper' ) && defined( 'FrmSubmitHelper::FIELD_TYPE' ) && method_exists( 'FrmFieldsHelper', 'get_default_field_options' ) ) {
		FrmField::create(
			array(
				'type'          => FrmSubmitHelper::FIELD_TYPE,
				'name'          => __( 'Send', 'perforks-workflow-automations' ),
				'field_order'   => FrmSubmitHelper::DEFAULT_ORDER,
				'form_id'       => $form_id,
				'field_options' => FrmFieldsHelper::get_default_field_options( FrmSubmitHelper::FIELD_TYPE ),
				'description'   => '',
				'default_value' => '',
				'options'       => array(),
			)
		);
	}
	if ( class_exists( 'FrmFormActionsController' ) && class_exists( 'FrmOnSubmitAction' ) && isset( FrmOnSubmitAction::$slug ) ) {
		$action = FrmFormActionsController::get_form_actions( FrmOnSubmitAction::$slug );
		if ( is_object( $action ) && method_exists( $action, 'create' ) ) {
			$action->create( $form_id );
		}
	}
	return array(
		'id'        => $form_id,
		'shortcode' => '[formidable id=' . $form_id . ']',
		'keys'      => $keys,
	);
}

/**
 * Create a Forminator form through Forminator_API.
 *
 * @param string  $title  Title.
 * @param array[] $fields Parsed fields.
 * @return array|WP_Error id, shortcode.
 */
function autoany_create_forminator_form( $title, array $fields ) {
	if ( ! class_exists( 'Forminator_API' ) || ! method_exists( 'Forminator_API', 'add_form' ) ) {
		return new WP_Error( 'autoany_form_plugin', __( 'Forminator is not active.', 'perforks-workflow-automations' ) );
	}
	$allowed = function_exists( 'forminator_is_user_allowed' ) ? forminator_is_user_allowed( 'forminator-cform' ) : current_user_can( 'manage_options' );
	if ( ! $allowed ) {
		return new WP_Error( 'autoany_form_cap', __( 'The recipe owner may not create Forminator forms.', 'perforks-workflow-automations' ) );
	}
	$wrappers = array();
	$count    = array();
	$keys     = array();
	foreach ( array_values( $fields ) as $i => $f ) {
		$type           = autoany_form_field_type( 'forminator', $f );
		$count[ $type ] = isset( $count[ $type ] ) ? $count[ $type ] + 1 : 1;
		$object         = class_exists( 'Forminator_Core' ) && method_exists( 'Forminator_Core', 'get_field_object' ) ? Forminator_Core::get_field_object( $type ) : null;
		$one            = is_object( $object ) && method_exists( $object, 'defaults' ) ? (array) $object->defaults() : array();
		$one            = array_merge(
			$one,
			array(
				'element_id'  => $type . '-' . $count[ $type ],
				'type'        => $type,
				'cols'        => '12',
				'required'    => $f['required'] ? 'true' : '',
				'field_label' => $f['label'],
				'placeholder' => '',
			)
		);
		autoany_form_note_key( $keys, $f['label'], $one['element_id'] );
		if ( 'textarea' === $type ) {
			$one['input_type'] = 'paragraph';
		}
		if ( in_array( $type, array( 'select', 'radio', 'checkbox' ), true ) ) {
			$one['options'] = array();
			foreach ( autoany_form_field_choices( $f ) as $choice ) {
				$one['options'][] = array(
					'label' => $choice,
					'value' => $choice,
					'key'   => function_exists( 'forminator_unique_key' ) ? forminator_unique_key() : uniqid(),
				);
			}
		}
		$wrappers[] = array(
			'wrapper_id' => 'wrapper-' . ( $i + 1 ) . '-' . wp_rand( 1000, 9999 ),
			'fields'     => array( $one ),
		);
	}
	$id = Forminator_API::add_form(
		$title,
		$wrappers,
		array(
			'formName'             => $title,
			'form-type'            => 'default',
			'submission-behaviour' => 'behaviour-thankyou',
			'thankyou-message'     => __( 'Thank you, your message was sent.', 'perforks-workflow-automations' ),
			'submitData'           => array(
				'custom-submit-text' => __( 'Send', 'perforks-workflow-automations' ),
			),
			'enable-ajax'          => 'true',
			'validation-inline'    => true,
		)
	);
	if ( is_wp_error( $id ) || ! $id ) {
		return new WP_Error( 'autoany_form_save', __( 'Forminator did not save the form.', 'perforks-workflow-automations' ) );
	}
	return array(
		'id'        => (int) $id,
		'shortcode' => '[forminator_form id="' . (int) $id . '"]',
		'keys'      => $keys,
	);
}

add_action(
	'autoany_register',
	function () {
		AutoAny_Registry::action(
			'forms/create',
			array(
				'label'          => __( 'Create a form', 'perforks-workflow-automations' ),
				'group'          => __( 'Forms', 'perforks-workflow-automations' ),
				'requires'       => function () {
					return class_exists( 'WPCF7_ContactForm' ) || class_exists( 'Mammoth_Forms' ) || function_exists( 'wpforms' ) || defined( 'FLUENTFORM' ) || class_exists( 'Ninja_Forms' ) || class_exists( 'FrmForm' ) || class_exists( 'Forminator_API' );
				},
				'requires_label' => 'Contact Form 7 / Mammoth Forms / WPForms / Fluent Forms / Ninja Forms / Formidable Forms / Forminator',
				'fields'         => array(
					'plugin' => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Form plugin', 'perforks-workflow-automations' ),
						'default' => 'cf7',
						'options' => array(
							'cf7'        => 'Contact Form 7',
							'mammoth'    => 'Mammoth Forms',
							'wpforms'    => 'WPForms',
							'fluentform' => 'Fluent Forms',
							'ninja'      => 'Ninja Forms',
							'formidable' => 'Formidable Forms',
							'forminator' => 'Forminator',
						),
						'help'    => __( 'The form is made with that plugin, which must be active. Field types it lacks become the nearest one: phone, website and date become plain text in WPForms Lite, a phone in Fluent Forms (free) is plain text, a website in Ninja Forms is plain text and a date in Formidable Forms (free) is plain text. Only Contact Form 7 and WPForms send each entry by email as they are made; in the others, add a notification in the form plugin or use the form-submitted trigger. The step lists the key each field got (label => key), for {{trigger.fields.<key>}} in a form-submitted recipe; Formidable Forms keeps keys unique on the whole site, so it may add a number, e.g. email2.', 'perforks-workflow-automations' ),
					),
					'title'  => array(
						'type'     => 'text',
						'label'    => __( 'Form title', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'fields' => array(
						'tokens'   => false,
						'type'     => 'textarea',
						'label'    => __( 'Fields, one per line: Label | type | required', 'perforks-workflow-automations' ),
						'default'  => "Name | text | required\nEmail | email | required\nPhone | tel\nSubject | select: Question, Offer, Other\nMessage | textarea | required",
						'help'     => __( 'Types: text, email, tel, url, number, date, textarea, select, radio, checkbox. Choices after a colon: "select: A, B, C". To show the form, use the "new page" option below, or write the plugin shortcode with the form ID the step gives, e.g. [contact-form-7 id="{{steps.N.id}}"] or [wpforms id="{{steps.N.id}}"].', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'page'   => array(
						'type'  => 'text',
						'label' => __( 'Also put it on a new page with this title (empty = no page)', 'perforks-workflow-automations' ),
					),
					'slug'   => array(
						'type'    => 'text',
						'label'   => __( 'Slug of that page (empty = from the title)', 'perforks-workflow-automations' ),
					),
					'status' => array(
						'tokens'  => false,
						'type'    => 'select',
						'label'   => __( 'Status of that page', 'perforks-workflow-automations' ),
						'default' => 'draft',
						'options' => array(
							'draft'   => __( 'Draft', 'perforks-workflow-automations' ),
							'publish' => __( 'Published', 'perforks-workflow-automations' ),
						),
					),
					'to'     => array(
						'type'       => 'text',
						'label'      => __( 'Send entries to (Contact Form 7)', 'perforks-workflow-automations' ),
						'default'    => '{{site.admin_email}}',
						'recipients' => true,
						'show_if'    => array( 'plugin' => array( 'cf7' ) ),
					),
				),
				'run'            => function ( $args ) {
					$fields = autoany_parse_form_fields( $args['fields'] );
					if ( is_wp_error( $fields ) ) {
						return $fields;
					}
					$title    = wp_strip_all_tags( (string) $args['title'] );
					$creators = array(
						'mammoth'    => 'autoany_create_mammoth_form',
						'wpforms'    => 'autoany_create_wpforms_form',
						'fluentform' => 'autoany_create_fluentform_form',
						'ninja'      => 'autoany_create_ninja_form',
						'formidable' => 'autoany_create_formidable_form',
						'forminator' => 'autoany_create_forminator_form',
					);
					if ( '' === $title ) {
						return new WP_Error( 'autoany_form_title', __( 'The form needs a title.', 'perforks-workflow-automations' ) );
					}
					if ( isset( $creators[ $args['plugin'] ] ) ) {
						$made = call_user_func( $creators[ $args['plugin'] ], $title, $fields );
					} else {
						$to = '' !== trim( (string) $args['to'] ) ? (string) $args['to'] : (string) get_option( 'admin_email' );
						foreach ( autoany_csv( $to ) as $address ) {
							if ( ! is_email( $address ) ) {
								/* translators: %s: address. */
								return new WP_Error( 'autoany_email', sprintf( __( '"%s" is not a valid email address.', 'perforks-workflow-automations' ), $address ) );
							}
						}
						$made = autoany_create_cf7_form( $title, $fields, implode( ', ', autoany_csv( $to ) ) );
					}
					if ( is_wp_error( $made ) ) {
						return $made;
					}
					/* translators: 1: form id, 2: number of fields. */
					$message = sprintf( _n( 'Created form #%1$d with %2$d field', 'Created form #%1$d with %2$d fields', count( $fields ), 'perforks-workflow-automations' ), $made['id'], count( $fields ) );
					$out     = array(
						'id'        => $made['id'],
						'shortcode' => $made['shortcode'],
						'keys'      => isset( $made['keys'] ) ? $made['keys'] : array(),
					);
					if ( '' !== trim( (string) $args['page'] ) ) {
						// The page holds the shortcode this step made; no trigger data goes into its content.
						$type   = get_post_type_object( 'page' );
						$status = 'publish' === $args['status'] ? 'publish' : 'draft';
						if ( ! current_user_can( $type->cap->create_posts ) || ( 'publish' === $status && ! current_user_can( $type->cap->publish_posts ) ) ) {
							return new WP_Error( 'autoany_post_cap', __( 'The recipe owner may not create this kind of content.', 'perforks-workflow-automations' ) );
						}
						$extra = autoany_post_extras( array( 'slug' => $args['slug'] ), $type );
						if ( is_wp_error( $extra ) ) {
							return $extra;
						}
						$page = wp_insert_post(
							wp_slash(
								array_merge(
									array(
										'post_type'    => 'page',
										'post_title'   => wp_strip_all_tags( (string) $args['page'] ),
										'post_content' => $made['shortcode'],
										'post_status'  => $status,
										'post_author'  => get_current_user_id(),
									),
									$extra
								)
							),
							true
						);
						if ( is_wp_error( $page ) ) {
							return $page;
						}
						$out['page_id']  = (int) $page;
						$out['page_url'] = get_permalink( $page );
						/* translators: %s: page address. */
						$message .= ' ' . sprintf( __( 'and put it on the page %s', 'perforks-workflow-automations' ), $out['page_url'] );
					}
					return array( 'message' => $message ) + $out;
				},
			)
		);
	}
);
