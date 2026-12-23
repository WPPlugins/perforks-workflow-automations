<?php
/**
 * Mailing lists: MailPoet, FluentCRM, Newsletter and Mailchimp for WP.
 *
 * Every step goes through the plugin's own public API and keeps the plugin's own confirmation (double opt-in)
 * behaviour unless the recipe author explicitly chooses otherwise. Mailchimp for WP only gets triggers: its
 * actions would talk to the Mailchimp service with the site's API key, which the plugin's own forms already do.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Positive integer ids from a list field.
 *
 * @param mixed $value List of ids.
 * @return int[]
 */
function autoany_marketing_ids( $value ) {
	$ids = array();
	foreach ( (array) $value as $id ) {
		if ( is_numeric( $id ) && (int) $id > 0 ) {
			$ids[] = (int) $id;
		}
	}
	return array_values( array_unique( $ids ) );
}

/**
 * Plain data about a MailPoet subscriber entity.
 *
 * @param object $subscriber MailPoet SubscriberEntity.
 * @return array
 */
function autoany_mailpoet_subscriber_context( $subscriber ) {
	if ( ! is_object( $subscriber ) || ! method_exists( $subscriber, 'getEmail' ) ) {
		return array();
	}
	return array(
		'id'         => method_exists( $subscriber, 'getId' ) ? (int) $subscriber->getId() : 0,
		'email'      => (string) $subscriber->getEmail(),
		'first_name' => method_exists( $subscriber, 'getFirstName' ) ? (string) $subscriber->getFirstName() : '',
		'last_name'  => method_exists( $subscriber, 'getLastName' ) ? (string) $subscriber->getLastName() : '',
		'status'     => method_exists( $subscriber, 'getStatus' ) ? (string) $subscriber->getStatus() : '',
	);
}

/**
 * Plain data about a FluentCRM contact.
 *
 * @param object $contact FluentCRM Subscriber model.
 * @return array
 */
function autoany_fluentcrm_contact_context( $contact ) {
	if ( ! is_object( $contact ) || ! isset( $contact->email ) ) {
		return array();
	}
	$first = isset( $contact->first_name ) ? (string) $contact->first_name : '';
	$last  = isset( $contact->last_name ) ? (string) $contact->last_name : '';
	return array(
		'id'         => isset( $contact->id ) ? (int) $contact->id : 0,
		'email'      => (string) $contact->email,
		'first_name' => $first,
		'last_name'  => $last,
		'full_name'  => trim( $first . ' ' . $last ),
		'status'     => isset( $contact->status ) ? (string) $contact->status : '',
	);
}

/**
 * Titles of some of a FluentCRM contact's tags or lists.
 *
 * @param object $contact  FluentCRM Subscriber model.
 * @param string $relation "tags" or "lists".
 * @param int[]  $ids      Ids to name.
 * @return string Comma separated titles.
 */
function autoany_fluentcrm_titles( $contact, $relation, array $ids ) {
	$titles = array();
	$items  = is_object( $contact ) && isset( $contact->{$relation} ) ? $contact->{$relation} : array();
	foreach ( $items as $item ) {
		if ( is_object( $item ) && isset( $item->id, $item->title ) && in_array( (int) $item->id, $ids, true ) ) {
			$titles[] = (string) $item->title;
		}
	}
	return implode( ', ', $titles );
}

/**
 * Plain data about a subscriber of the Newsletter plugin.
 *
 * @param object $user TNP_User (or the stdClass the plugin uses for it).
 * @return array|false False when the hook did not pass a subscriber.
 */
function autoany_newsletter_user_context( $user ) {
	if ( ! is_object( $user ) || empty( $user->email ) ) {
		return false;
	}
	$lists = array();
	if ( class_exists( 'Newsletter' ) && method_exists( 'Newsletter', 'instance' ) && method_exists( Newsletter::instance(), 'get_lists' ) ) {
		foreach ( (array) Newsletter::instance()->get_lists() as $list ) {
			$key = 'list_' . ( is_object( $list ) && isset( $list->id ) ? (int) $list->id : 0 );
			if ( ! empty( $user->{$key} ) && isset( $list->name ) ) {
				$lists[] = (string) $list->name;
			}
		}
	}
	return array(
		'subscriber' => array(
			'id'      => isset( $user->id ) ? (int) $user->id : 0,
			'email'   => (string) $user->email,
			'name'    => isset( $user->name ) ? (string) $user->name : '',
			'surname' => isset( $user->surname ) ? (string) $user->surname : '',
			'status'  => isset( $user->status ) ? (string) $user->status : '',
			'lists'   => implode( ', ', $lists ),
		),
	);
}

/**
 * Whether the current user may manage the subscribers of the Newsletter plugin: an administrator, or a role the
 * plugin's settings allow (Newsletter → Settings → Roles).
 *
 * @return bool
 */
function autoany_newsletter_user_can() {
	if ( current_user_can( 'manage_options' ) ) {
		return true;
	}
	if ( ! class_exists( 'Newsletter' ) || ! method_exists( Newsletter::instance(), 'get_main_option' ) ) {
		return false;
	}
	$roles = Newsletter::instance()->get_main_option( 'roles' );
	foreach ( (array) $roles as $role ) {
		if ( is_string( $role ) && '' !== $role && current_user_can( $role ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Per-address throttle: a recipe that a visitor can trigger again and again (a form posted in a loop) must not
 * subscribe, or mail a confirmation to, the same address more than once in a while. The first call in the
 * window takes the slot.
 *
 * @param string $plugin Plugin key.
 * @param string $email  Email address.
 * @return bool True when the address was handled recently (skip it).
 */
function autoany_marketing_throttled( $plugin, $email ) {
	$key = 'autoany_sub_' . md5( $plugin . '|' . strtolower( trim( (string) $email ) ) );
	if ( get_transient( $key ) ) {
		return true;
	}
	set_transient( $key, 1, 15 * MINUTE_IN_SECONDS );
	return false;
}

add_action(
	'autoany_register',
	function () {
		$email_field = array(
			'type'       => 'text',
			'label'      => __( 'Email address', 'perforks-workflow-automations' ),
			'required'   => true,
			'recipients' => true, // A token from visitor data may give one address, never a list.
		);
		$keep_names  = array(
			'type'    => 'bool',
			'label'   => __( 'Also replace the name of someone already on the list', 'perforks-workflow-automations' ),
			'default' => false,
			'help'    => __( 'Off: a person who is already a subscriber keeps the name they have, whatever the trigger data says.', 'perforks-workflow-automations' ),
		);

		/* ---------- MailPoet ---------- */

		$mailpoet = function () {
			return class_exists( '\MailPoet\API\API' );
		};

		AutoAny_Registry::action(
			'mailpoet/add_subscriber',
			array(
				'label'          => __( 'MailPoet: add or update a subscriber in lists', 'perforks-workflow-automations' ),
				'group'          => 'MailPoet',
				'requires'       => $mailpoet,
				'requires_label' => 'MailPoet',
				'fields'         => array(
					'email'       => $email_field,
					'first_name'  => array(
						'type'  => 'text',
						'label' => __( 'First name', 'perforks-workflow-automations' ),
					),
					'last_name'   => array(
						'type'  => 'text',
						'label' => __( 'Last name', 'perforks-workflow-automations' ),
					),
					'lists'       => array(
						'type'     => 'list',
						'tokens'   => false,
						'required' => true,
						'label'    => __( 'List IDs (MailPoet → Lists: the number in the list\'s link)', 'perforks-workflow-automations' ),
					),
					'tags'        => array(
						'type'   => 'text',
						'tokens' => false,
						'label'  => __( 'Tags (comma separated names, optional)', 'perforks-workflow-automations' ),
					),
					'update_name' => $keep_names,
				),
				'run'            => function ( $args ) {
					if ( ! current_user_can( 'mailpoet_manage_subscribers' ) ) {
						return new WP_Error( 'autoany_mailpoet_cap', __( 'The recipe owner may not manage MailPoet subscribers.', 'perforks-workflow-automations' ) );
					}
					$email = sanitize_email( $args['email'] );
					if ( ! is_email( $email ) ) {
						return new WP_Error( 'autoany_mailpoet_email', __( 'No valid email address.', 'perforks-workflow-automations' ) );
					}
					$lists = autoany_marketing_ids( $args['lists'] );
					if ( ! $lists ) {
						return new WP_Error( 'autoany_mailpoet_lists', __( 'Choose at least one list.', 'perforks-workflow-automations' ) );
					}
					$names = array_filter(
						array(
							'first_name' => (string) $args['first_name'],
							'last_name'  => (string) $args['last_name'],
						),
						'strlen'
					);
					$mail_error = '';
					try {
						$api      = \MailPoet\API\API::MP( 'v1' );
						$existing = null;
						try {
							$existing = $api->getSubscriber( $email );
						} catch ( \Exception $e ) {
							$existing = null; // Not a subscriber yet.
						}
						$created = ! $existing;
						$status  = $existing && isset( $existing['status'] ) ? (string) $existing['status'] : '';
						if ( in_array( $status, array( 'unsubscribed', 'bounced', 'inactive' ), true ) ) {
							// Someone who left the list (or whose address bounces) is never put back by a recipe.
							return array(
								/* translators: 1: email address, 2: MailPoet status. */
								'message' => sprintf( __( 'Left %1$s alone: their MailPoet status is "%2$s".', 'perforks-workflow-automations' ), $email, $status ),
								'id'      => (int) $existing['id'],
								'status'  => $status,
								'created' => false,
								'skipped' => true,
							);
						}
						if ( 'subscribed' !== $status && autoany_marketing_throttled( 'mailpoet', $email ) ) {
							// A new or unconfirmed subscriber would get a confirmation email again.
							return array(
								/* translators: %s: email address. */
								'message' => sprintf( __( '%s was already handled in the last 15 minutes; nothing was done.', 'perforks-workflow-automations' ), $email ),
								'created' => false,
								'skipped' => true,
							);
						}
						try {
							// MailPoet sends its confirmation email (when sign-up confirmation is on) as its own forms do.
							if ( $existing ) {
								if ( $names && $args['update_name'] ) {
									$api->updateSubscriber( $existing['id'], $names );
								}
								$api->subscribeToLists( $existing['id'], $lists );
							} else {
								$api->addSubscriber( array_merge( array( 'email' => $email ), $names ), $lists );
							}
						} catch ( \MailPoet\API\MP\v1\APIException $e ) {
							// The subscriber is saved and in the lists; only MailPoet's email failed. Finish the step, then report it.
							if ( \MailPoet\API\MP\v1\APIException::CONFIRMATION_FAILED_TO_SEND !== $e->getCode() ) {
								throw $e;
							}
							$mail_error = wp_strip_all_tags( $e->getMessage() );
						}
						$tags = autoany_csv( $args['tags'] );
						if ( $tags && method_exists( $api, 'tagSubscriber' ) ) {
							foreach ( $tags as $tag ) {
								$api->tagSubscriber( $email, $tag );
							}
						}
						$subscriber = $api->getSubscriber( $email );
					} catch ( \Exception $e ) {
						/* translators: %s: error message from MailPoet. */
						return new WP_Error( 'autoany_mailpoet', sprintf( __( 'MailPoet: %s', 'perforks-workflow-automations' ), wp_strip_all_tags( $e->getMessage() ) ) );
					}
					if ( '' !== $mail_error ) {
						/* translators: %s: error message from MailPoet. */
						return new WP_Error( 'autoany_mailpoet_mail', sprintf( __( 'MailPoet: %s', 'perforks-workflow-automations' ), $mail_error ) );
					}
					return array(
						'message' => $created
							/* translators: %s: email address. */
							? sprintf( __( 'Added %s to MailPoet.', 'perforks-workflow-automations' ), $email )
							/* translators: %s: email address. */
							: sprintf( __( 'Updated %s in MailPoet.', 'perforks-workflow-automations' ), $email ),
						'id'      => isset( $subscriber['id'] ) ? (int) $subscriber['id'] : 0,
						'status'  => isset( $subscriber['status'] ) ? (string) $subscriber['status'] : '',
						'created' => $created,
					);
				},
			)
		);

		AutoAny_Registry::trigger(
			'mailpoet/subscribed',
			array(
				'label'          => __( 'MailPoet: someone subscribed to a list', 'perforks-workflow-automations' ),
				'group'          => 'MailPoet',
				'hook'           => 'mailpoet_segment_subscribed',
				'requires'       => $mailpoet,
				'requires_label' => 'MailPoet',
				'fields'         => array(
					'lists' => array(
						'type'   => 'list',
						'tokens' => false,
						'label'  => __( 'Only these list IDs (empty = any list)', 'perforks-workflow-automations' ),
						'help'   => __( 'MailPoet fires this once the subscription is confirmed.', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$link = isset( $hook_args[0] ) ? $hook_args[0] : null;
					if ( ! is_object( $link ) || ! method_exists( $link, 'getSegment' ) || ! method_exists( $link, 'getSubscriber' ) ) {
						return false;
					}
					$segment = $link->getSegment();
					$list_id = is_object( $segment ) && method_exists( $segment, 'getId' ) ? (int) $segment->getId() : 0;
					$only    = autoany_marketing_ids( isset( $args['lists'] ) ? $args['lists'] : array() );
					if ( $only && ! in_array( $list_id, $only, true ) ) {
						return false;
					}
					return array(
						'subscriber' => autoany_mailpoet_subscriber_context( $link->getSubscriber() ),
						'list'       => array(
							'id'   => $list_id,
							'name' => is_object( $segment ) && method_exists( $segment, 'getName' ) ? (string) $segment->getName() : '',
						),
					);
				},
				'tokens'         => array( 'trigger.subscriber.email', 'trigger.subscriber.first_name', 'trigger.subscriber.last_name', 'trigger.subscriber.id', 'trigger.list.id', 'trigger.list.name' ),
			)
		);

		/* ---------- FluentCRM ---------- */

		$fluentcrm      = function () {
			return function_exists( 'FluentCrmApi' );
		};
		$fluentcrm_can  = function () {
			if ( class_exists( '\FluentCrm\App\Services\PermissionManager' ) && method_exists( '\FluentCrm\App\Services\PermissionManager', 'currentUserCan' ) ) {
				return (bool) \FluentCrm\App\Services\PermissionManager::currentUserCan( 'fcrm_manage_contacts' );
			}
			return current_user_can( 'manage_options' );
		};
		$contact_tokens = array( 'trigger.contact.email', 'trigger.contact.first_name', 'trigger.contact.last_name', 'trigger.contact.full_name', 'trigger.contact.status', 'trigger.contact.id' );

		AutoAny_Registry::action(
			'fluentcrm/add_contact',
			array(
				'label'          => __( 'FluentCRM: add or update a contact', 'perforks-workflow-automations' ),
				'group'          => 'FluentCRM',
				'requires'       => $fluentcrm,
				'requires_label' => 'FluentCRM',
				'fields'         => array(
					'email'       => $email_field,
					'first_name'  => array(
						'type'  => 'text',
						'label' => __( 'First name', 'perforks-workflow-automations' ),
					),
					'last_name'   => array(
						'type'  => 'text',
						'label' => __( 'Last name', 'perforks-workflow-automations' ),
					),
					'lists'       => array(
						'type'   => 'list',
						'tokens' => false,
						'label'  => __( 'List IDs (FluentCRM → Contacts → Lists)', 'perforks-workflow-automations' ),
					),
					'tags'        => array(
						'type'   => 'list',
						'tokens' => false,
						'label'  => __( 'Tag IDs (FluentCRM → Contacts → Tags)', 'perforks-workflow-automations' ),
					),
					'status'      => array(
						'type'    => 'select',
						'tokens'  => false,
						'label'   => __( 'Status of a new contact', 'perforks-workflow-automations' ),
						'default' => 'pending',
						'options' => array(
							'pending'    => __( 'Pending: FluentCRM sends its double opt-in email', 'perforks-workflow-automations' ),
							'subscribed' => __( 'Subscribed without confirmation (only for people who already agreed)', 'perforks-workflow-automations' ),
						),
						'help'    => __( 'Only a new contact can be subscribed without confirmation. An existing contact who is not subscribed yet gets the double opt-in email; one who unsubscribed, bounced or complained is left alone.', 'perforks-workflow-automations' ),
					),
					'update_name' => $keep_names,
				),
				'run'            => function ( $args ) use ( $fluentcrm_can ) {
					if ( ! $fluentcrm_can() ) {
						return new WP_Error( 'autoany_fluentcrm_cap', __( 'The recipe owner may not manage FluentCRM contacts.', 'perforks-workflow-automations' ) );
					}
					$email = sanitize_email( $args['email'] );
					if ( ! is_email( $email ) ) {
						return new WP_Error( 'autoany_fluentcrm_email', __( 'No valid email address.', 'perforks-workflow-automations' ) );
					}
					$status = 'subscribed' === $args['status'] ? 'subscribed' : 'pending';
					$api    = FluentCrmApi( 'contacts' );
					if ( ! is_object( $api ) ) {
						return new WP_Error( 'autoany_fluentcrm', __( 'The FluentCRM contacts API is not available.', 'perforks-workflow-automations' ) );
					}
					$existing = $api->getContact( $email );
					if ( $existing ) {
						$old    = isset( $existing->status ) ? (string) $existing->status : '';
						$strict = function_exists( 'fluentcrm_strict_statues' ) ? (array) fluentcrm_strict_statues() : array( 'unsubscribed', 'bounced', 'complained' );
						if ( in_array( $old, $strict, true ) ) {
							return array(
								/* translators: 1: email address, 2: FluentCRM status. */
								'message' => sprintf( __( 'Left %1$s alone: their FluentCRM status is "%2$s".', 'perforks-workflow-automations' ), $email, $old ),
								'id'      => (int) $existing->id,
								'status'  => $old,
								'created' => false,
								'skipped' => true,
							);
						}
						// Only a new contact may be created as subscribed: an existing one is asked to confirm (or stays subscribed).
						$status = 'subscribed' === $old ? '' : 'pending';
					}
					$data = array( 'email' => $email );
					if ( '' !== $status ) {
						$data['status'] = $status;
					}
					if ( ! $existing || $args['update_name'] ) {
						$data += array_filter(
							array(
								'first_name' => (string) $args['first_name'],
								'last_name'  => (string) $args['last_name'],
							),
							'strlen'
						);
					}
					$lists = autoany_marketing_ids( $args['lists'] );
					$tags  = autoany_marketing_ids( $args['tags'] );
					if ( $lists ) {
						$data['lists'] = $lists; // Numbers only: FluentCRM would create a list from a name.
					}
					if ( $tags ) {
						$data['tags'] = $tags;
					}
					try {
						$contact = $api->createOrUpdate( $data );
					} catch ( \Exception $e ) {
						/* translators: %s: error message from FluentCRM. */
						return new WP_Error( 'autoany_fluentcrm', sprintf( __( 'FluentCRM: %s', 'perforks-workflow-automations' ), wp_strip_all_tags( $e->getMessage() ) ) );
					}
					if ( ! is_object( $contact ) ) {
						return new WP_Error( 'autoany_fluentcrm', __( 'FluentCRM did not save the contact.', 'perforks-workflow-automations' ) );
					}
					$optin = false;
					if ( 'pending' === $status && 'pending' === $contact->status && method_exists( $contact, 'sendDoubleOptinEmail' ) && ! autoany_marketing_throttled( 'fluentcrm', $email ) ) {
						$optin = (bool) $contact->sendDoubleOptinEmail(); // As FluentCRM's own forms do; at most once per address in 15 minutes.
					}
					return array(
						'message'     => $existing
							/* translators: %s: email address. */
							? sprintf( __( 'Updated %s in FluentCRM.', 'perforks-workflow-automations' ), $email )
							/* translators: %s: email address. */
							: sprintf( __( 'Added %s to FluentCRM.', 'perforks-workflow-automations' ), $email ),
						'id'          => (int) $contact->id,
						'status'      => (string) $contact->status,
						'created'     => ! $existing,
						'optin_email' => $optin,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'fluentcrm/tags',
			array(
				'label'          => __( 'FluentCRM: add or remove tags and lists of a contact', 'perforks-workflow-automations' ),
				'group'          => 'FluentCRM',
				'requires'       => $fluentcrm,
				'requires_label' => 'FluentCRM',
				'fields'         => array(
					'email' => array_merge( $email_field, array( 'label' => __( 'Email address of an existing contact', 'perforks-workflow-automations' ) ) ),
					'mode'  => array(
						'type'    => 'select',
						'tokens'  => false,
						'label'   => __( 'Change', 'perforks-workflow-automations' ),
						'default' => 'add',
						'options' => array(
							'add'    => __( 'Add these tags and lists', 'perforks-workflow-automations' ),
							'remove' => __( 'Remove these tags and lists', 'perforks-workflow-automations' ),
						),
					),
					'tags'  => array(
						'type'   => 'list',
						'tokens' => false,
						'label'  => __( 'Tag IDs (FluentCRM → Contacts → Tags)', 'perforks-workflow-automations' ),
					),
					'lists' => array(
						'type'   => 'list',
						'tokens' => false,
						'label'  => __( 'List IDs (FluentCRM → Contacts → Lists)', 'perforks-workflow-automations' ),
					),
				),
				'run'            => function ( $args ) use ( $fluentcrm_can ) {
					if ( ! $fluentcrm_can() ) {
						return new WP_Error( 'autoany_fluentcrm_cap', __( 'The recipe owner may not manage FluentCRM contacts.', 'perforks-workflow-automations' ) );
					}
					$tags  = autoany_marketing_ids( $args['tags'] );
					$lists = autoany_marketing_ids( $args['lists'] );
					if ( ! $tags && ! $lists ) {
						return new WP_Error( 'autoany_fluentcrm_ids', __( 'Choose at least one tag or list.', 'perforks-workflow-automations' ) );
					}
					$email   = sanitize_email( $args['email'] );
					$api     = FluentCrmApi( 'contacts' );
					$contact = is_email( $email ) && is_object( $api ) ? $api->getContact( $email ) : null;
					if ( ! is_object( $contact ) ) {
						/* translators: %s: email address. */
						return new WP_Error( 'autoany_fluentcrm_contact', sprintf( __( 'There is no FluentCRM contact with the address %s.', 'perforks-workflow-automations' ), $email ) );
					}
					$remove = 'remove' === $args['mode'];
					try {
						if ( $remove ) {
							$contact->detachTags( $tags );
							$contact->detachLists( $lists );
						} else {
							$contact->attachTags( $tags ); // Both return early for an empty list.
							$contact->attachLists( $lists );
						}
					} catch ( \Exception $e ) {
						/* translators: %s: error message from FluentCRM. */
						return new WP_Error( 'autoany_fluentcrm', sprintf( __( 'FluentCRM: %s', 'perforks-workflow-automations' ), wp_strip_all_tags( $e->getMessage() ) ) );
					}
					return array(
						'message' => $remove
							/* translators: %s: email address. */
							? sprintf( __( 'Removed the tags and lists from %s.', 'perforks-workflow-automations' ), $email )
							/* translators: %s: email address. */
							: sprintf( __( 'Added the tags and lists to %s.', 'perforks-workflow-automations' ), $email ),
						'id'      => (int) $contact->id,
					);
				},
			)
		);

		AutoAny_Registry::trigger(
			'fluentcrm/contact_created',
			array(
				'label'          => __( 'FluentCRM: a contact was created', 'perforks-workflow-automations' ),
				'group'          => 'FluentCRM',
				'hook'           => 'fluent_crm/contact_created',
				'requires'       => $fluentcrm,
				'requires_label' => 'FluentCRM',
				'context'        => function ( $hook_args ) {
					$contact = autoany_fluentcrm_contact_context( isset( $hook_args[0] ) ? $hook_args[0] : null );
					return $contact ? array( 'contact' => $contact ) : false;
				},
				'tokens'         => $contact_tokens,
			)
		);

		foreach ( array(
			'tags'  => array( 'fluentcrm/tag_applied', 'fluent_crm/contact_added_to_tags', __( 'FluentCRM: tags were added to a contact', 'perforks-workflow-automations' ), __( 'Only these tag IDs (empty = any tag)', 'perforks-workflow-automations' ) ),
			'lists' => array( 'fluentcrm/list_applied', 'fluent_crm/contact_added_to_lists', __( 'FluentCRM: a contact was added to lists', 'perforks-workflow-automations' ), __( 'Only these list IDs (empty = any list)', 'perforks-workflow-automations' ) ),
		) as $relation => $def ) {
			AutoAny_Registry::trigger(
				$def[0],
				array(
					'label'          => $def[2],
					'group'          => 'FluentCRM',
					'hook'           => $def[1],
					'accepted_args'  => 2,
					'requires'       => $fluentcrm,
					'requires_label' => 'FluentCRM',
					'fields'         => array(
						'ids' => array(
							'type'   => 'list',
							'tokens' => false,
							'label'  => $def[3],
						),
					),
					'context'        => function ( $hook_args, $args ) use ( $relation ) {
						$contact = isset( $hook_args[0] ) ? $hook_args[0] : null;
						$added   = autoany_marketing_ids( isset( $hook_args[1] ) ? $hook_args[1] : array() );
						$only    = autoany_marketing_ids( isset( $args['ids'] ) ? $args['ids'] : array() );
						if ( $only ) {
							$added = array_values( array_intersect( $added, $only ) );
							if ( ! $added ) {
								return false;
							}
						}
						$data = autoany_fluentcrm_contact_context( $contact );
						if ( ! $data ) {
							return false;
						}
						return array(
							'contact' => $data,
							'ids'     => implode( ', ', $added ),
							'names'   => autoany_fluentcrm_titles( $contact, $relation, $added ),
						);
					},
					'tokens'         => array_merge( $contact_tokens, array( 'trigger.ids', 'trigger.names' ) ),
				)
			);
		}

		/* ---------- Newsletter ---------- */

		$newsletter        = function () {
			return class_exists( 'NewsletterSubscription' ) && class_exists( 'Newsletter' );
		};
		$newsletter_tokens = array( 'trigger.subscriber.email', 'trigger.subscriber.name', 'trigger.subscriber.surname', 'trigger.subscriber.status', 'trigger.subscriber.lists', 'trigger.subscriber.id' );

		AutoAny_Registry::action(
			'newsletter/subscribe',
			array(
				'label'          => __( 'Newsletter: subscribe someone', 'perforks-workflow-automations' ),
				'group'          => 'Newsletter',
				'requires'       => $newsletter,
				'requires_label' => 'Newsletter',
				'fields'         => array(
					'email'   => $email_field,
					'name'    => array(
						'type'  => 'text',
						'label' => __( 'First name', 'perforks-workflow-automations' ),
					),
					'surname' => array(
						'type'  => 'text',
						'label' => __( 'Last name', 'perforks-workflow-automations' ),
					),
					'lists'   => array(
						'type'   => 'list',
						'tokens' => false,
						'label'  => __( 'List numbers (Newsletter → Lists; empty = only the lists Newsletter adds by itself)', 'perforks-workflow-automations' ),
					),
					'optin'   => array(
						'type'    => 'select',
						'tokens'  => false,
						'label'   => __( 'Confirmation', 'perforks-workflow-automations' ),
						'default' => 'default',
						'options' => array(
							'default' => __( 'As set in Newsletter (single or double opt-in)', 'perforks-workflow-automations' ),
							'double'  => __( 'Double opt-in: Newsletter emails a confirmation link', 'perforks-workflow-automations' ),
							'single'  => __( 'Single opt-in without confirmation (only for people who already agreed)', 'perforks-workflow-automations' ),
						),
					),
				),
				'run'            => function ( $args ) {
					if ( ! autoany_newsletter_user_can() ) {
						return new WP_Error( 'autoany_newsletter_cap', __( 'The recipe owner may not manage Newsletter subscribers.', 'perforks-workflow-automations' ) );
					}
					$email = sanitize_email( $args['email'] );
					if ( ! is_email( $email ) ) {
						return new WP_Error( 'autoany_newsletter_email', __( 'No valid email address.', 'perforks-workflow-automations' ) );
					}
					$module = NewsletterSubscription::instance();
					if ( ! method_exists( $module, 'get_default_subscription' ) || ! method_exists( $module, 'subscribe2' ) ) {
						return new WP_Error( 'autoany_newsletter', __( 'This Newsletter version does not offer its subscription API.', 'perforks-workflow-automations' ) );
					}
					$known = array();
					foreach ( (array) Newsletter::instance()->get_lists() as $list ) {
						if ( is_object( $list ) && isset( $list->id ) ) {
							$known[] = (int) $list->id;
						}
					}
					$lists   = autoany_marketing_ids( $args['lists'] );
					$unknown = array_diff( $lists, $known );
					if ( $unknown ) {
						/* translators: %s: list numbers. */
						return new WP_Error( 'autoany_newsletter_list', sprintf( __( 'Newsletter has no list %s.', 'perforks-workflow-automations' ), implode( ', ', $unknown ) ) );
					}
					if ( autoany_marketing_throttled( 'newsletter', $email ) ) {
						// Newsletter re-creates an unconfirmed subscriber and mails them again on every call.
						return array(
							/* translators: %s: email address. */
							'message' => sprintf( __( '%s was already handled in the last 15 minutes; nothing was done.', 'perforks-workflow-automations' ), $email ),
							'skipped' => true,
						);
					}
					$subscription = $module->get_default_subscription(); // Opt-in mode, forced lists and language as Newsletter is set up.
					if ( 'default' !== $args['optin'] ) {
						$subscription->optin = 'single' === $args['optin'] ? 'single' : 'double';
					}
					// Newsletter's spam checks (blocked addresses, links in the name, Akismet) stay on. Only its flood check
					// is off: this runs in the background, where every request has the server's IP. The per-address
					// throttle below takes its place.
					$subscription->floodcheck  = false;
					$subscription->data->email = $email;
					if ( '' !== (string) $args['name'] ) {
						$subscription->data->name = (string) $args['name'];
					}
					if ( '' !== (string) $args['surname'] ) {
						$subscription->data->surname = (string) $args['surname'];
					}
					foreach ( $lists as $list_id ) {
						$subscription->data->lists[ (string) $list_id ] = 1;
					}
					$user = $module->subscribe2( $subscription );
					if ( is_wp_error( $user ) ) {
						/* translators: %s: error message from Newsletter. */
						return new WP_Error( 'autoany_newsletter', sprintf( __( 'Newsletter: %s', 'perforks-workflow-automations' ), $user->get_error_message() ) );
					}
					if ( ! is_object( $user ) ) {
						return new WP_Error( 'autoany_newsletter', __( 'Newsletter did not accept the subscription.', 'perforks-workflow-automations' ) );
					}
					$confirmed = isset( $user->status ) && 'C' === $user->status;
					return array(
						'message' => $confirmed
							/* translators: %s: email address. */
							? sprintf( __( 'Subscribed %s.', 'perforks-workflow-automations' ), $email )
							/* translators: %s: email address. */
							: sprintf( __( 'Subscription of %s started: Newsletter asked them to confirm it.', 'perforks-workflow-automations' ), $email ),
						'id'      => isset( $user->id ) ? (int) $user->id : 0,
						'status'  => isset( $user->status ) ? (string) $user->status : '',
					);
				},
			)
		);

		AutoAny_Registry::trigger(
			'newsletter/subscribed',
			array(
				'label'          => __( 'Newsletter: someone subscribed (maybe not confirmed yet)', 'perforks-workflow-automations' ),
				'group'          => 'Newsletter',
				'hook'           => 'newsletter_user_subscribed',
				'requires'       => $newsletter,
				'requires_label' => 'Newsletter',
				'context'        => function ( $hook_args ) {
					return autoany_newsletter_user_context( isset( $hook_args[0] ) ? $hook_args[0] : null );
				},
				'tokens'         => $newsletter_tokens,
			)
		);

		AutoAny_Registry::trigger(
			'newsletter/confirmed',
			array(
				'label'          => __( 'Newsletter: a subscription was confirmed', 'perforks-workflow-automations' ),
				'group'          => 'Newsletter',
				'hook'           => 'newsletter_user_confirmed',
				'requires'       => $newsletter,
				'requires_label' => 'Newsletter',
				'context'        => function ( $hook_args ) {
					return autoany_newsletter_user_context( isset( $hook_args[0] ) ? $hook_args[0] : null );
				},
				'tokens'         => $newsletter_tokens,
			)
		);

		/* ---------- Mailchimp for WP (triggers only) ---------- */

		$mc4wp = function () {
			return defined( 'MC4WP_VERSION' );
		};

		AutoAny_Registry::trigger(
			'mc4wp/form_subscribed',
			array(
				'label'          => __( 'Mailchimp for WP: someone subscribed through a form', 'perforks-workflow-automations' ),
				'group'          => 'Mailchimp for WP',
				'hook'           => 'mc4wp_form_subscribed',
				'accepted_args'  => 3,
				'requires'       => $mc4wp,
				'requires_label' => 'Mailchimp for WP',
				'fields'         => array(
					'form_id' => array(
						'type'   => 'int',
						'tokens' => false,
						'label'  => __( 'Only this form ID (0 = any form; Mailchimp for WP → Form)', 'perforks-workflow-automations' ),
					),
				),
				'context'        => function ( $hook_args, $args ) {
					$form = isset( $hook_args[0] ) ? $hook_args[0] : null;
					$id   = is_object( $form ) && isset( $form->ID ) ? (int) $form->ID : 0;
					if ( ! empty( $args['form_id'] ) && (int) $args['form_id'] !== $id ) {
						return false;
					}
					$fields = array();
					$data   = isset( $hook_args[2] ) && is_array( $hook_args[2] ) ? $hook_args[2] : array();
					foreach ( $data as $key => $value ) {
						// Keys starting with "_" are the plugin's own (honeypot, timestamp, form id).
						if ( ! is_string( $key ) || 0 === strpos( $key, '_' ) || ( ! is_scalar( $value ) && ! is_array( $value ) ) ) {
							continue;
						}
						// Anti-bot tokens are not form data.
						if ( preg_match( '/captcha|turnstile/i', $key ) ) {
							continue;
						}
						$fields[ $key ] = array(
							'label' => $key,
							'value' => is_array( $value ) ? array_filter( $value, 'is_scalar' ) : (string) $value,
						);
					}
					return autoany_form_context(
						$id,
						is_object( $form ) && isset( $form->name ) ? (string) $form->name : '',
						$fields,
						array( 'email' => isset( $hook_args[1] ) ? (string) $hook_args[1] : '' )
					);
				},
				'tokens'         => array( 'trigger.email', 'trigger.form.id', 'trigger.form.title', 'trigger.fields.FNAME', 'trigger.fields.LNAME', 'trigger.all' ),
			)
		);

		AutoAny_Registry::trigger(
			'mc4wp/integration_subscribed',
			array(
				'label'          => __( 'Mailchimp for WP: someone subscribed through a sign-up checkbox', 'perforks-workflow-automations' ),
				'group'          => 'Mailchimp for WP',
				'hook'           => 'mc4wp_integration_subscribed',
				'accepted_args'  => 5,
				'requires'       => $mc4wp,
				'requires_label' => 'Mailchimp for WP',
				'context'        => function ( $hook_args ) {
					$integration = isset( $hook_args[0] ) ? $hook_args[0] : null;
					$merge       = array();
					$vars        = isset( $hook_args[2] ) ? $hook_args[2] : array();
					foreach ( (array) $vars as $key => $value ) {
						if ( is_string( $key ) && is_scalar( $value ) ) {
							$merge[ $key ] = autoany_cut( (string) $value, 500 );
						}
					}
					return array(
						'integration' => is_object( $integration ) && isset( $integration->name ) ? (string) $integration->name : '',
						'email'       => isset( $hook_args[1] ) ? (string) $hook_args[1] : '',
						'fields'      => $merge,
						'object_id'   => isset( $hook_args[4] ) ? (int) $hook_args[4] : 0,
					);
				},
				'tokens'         => array( 'trigger.email', 'trigger.integration', 'trigger.fields.FNAME', 'trigger.object_id' ),
			)
		);
	}
);
