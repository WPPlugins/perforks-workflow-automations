<?php
/**
 * Ready-made recipes.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Templates create paused recipes that the administrator reviews and activates.
 */
final class AutoAny_Templates {

	/**
	 * All templates.
	 *
	 * @return array[]
	 */
	public static function all() {
		$today = wp_date( 'Y-m-d' );
		$all   = array(
			'weekly-updates'    => array(
				'name'        => __( 'Update plugins and translations every Sunday at 03:00', 'perforks-workflow-automations' ),
				'description' => __( 'Updates plugins one by one; if an update breaks the site it is rolled back automatically and you get an email.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/schedule',
						'args' => array(
							'mode' => 'weekly',
							'days' => array( 0 ),
							'time' => '03:00',
						),
					),
					'steps'   => array(
						array(
							'action' => 'updates/plugins',
							'args'   => array(
								'mode'   => 'all',
								'health' => true,
							),
						),
						array(
							'action'            => 'updates/translations',
							'continue_on_error' => true,
						),
					),
				),
			),
			'backup-then-update' => array(
				'name'        => __( 'Back up with UpdraftPlus, then update plugins (Sundays 02:00)', 'perforks-workflow-automations' ),
				'description' => __( 'Takes a full UpdraftPlus backup, waits 45 minutes for it to finish, then updates plugins.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/schedule',
						'args' => array(
							'mode' => 'weekly',
							'days' => array( 0 ),
							'time' => '02:00',
						),
					),
					'steps'   => array(
						array(
							'action' => 'updraftplus/backup',
							'args'   => array( 'what' => 'all' ),
						),
						array(
							'action' => 'core/delay',
							'args'   => array(
								'amount' => 45,
								'unit'   => 'minutes',
							),
						),
						array(
							'action' => 'updates/plugins',
							'args'   => array(
								'mode'   => 'all',
								'health' => true,
							),
						),
					),
				),
			),
			'wordfence-3-days'  => array(
				'name'        => __( 'Wordfence scan every 3 days at 04:00', 'perforks-workflow-automations' ),
				'description' => __( 'Starts a Wordfence malware scan every 3 days. Change the number of days to whatever you like.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/schedule',
						'args' => array(
							'mode'  => 'interval',
							'every' => 3,
							'unit'  => 'days',
							'start' => $today . ' 04:00',
						),
					),
					'steps'   => array( array( 'action' => 'wordfence/scan' ) ),
				),
			),
			'share-on-publish'  => array(
				'name'        => __( 'Share new posts and pages (webhook)', 'perforks-workflow-automations' ),
				'description' => __( 'Sends every newly published post or page to a webhook URL (e.g. Make, Zapier or n8n, which can post it to social networks). Add your URL before activating.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/post_published',
						'args' => array( 'post_types' => array( 'post', 'page' ) ),
					),
					'steps'   => array(
						array(
							'action' => 'core/webhook',
							'args'   => array(
								'url'    => 'https://example.com/your-webhook',
								'method' => 'POST',
								'body'   => array(
									'title' => '{{trigger.post.title}}',
									'url'   => '{{trigger.post.url}}',
									'text'  => '{{trigger.post.excerpt}}',
									'image' => '{{trigger.post.thumbnail}}',
								),
							),
						),
					),
				),
			),
			'email-on-publish'  => array(
				'name'        => __( 'Email me when a page or post is published', 'perforks-workflow-automations' ),
				'description' => __( 'Sends an email with the title and link of each new post or page.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array( 'id' => 'core/post_published' ),
					'steps'   => array(
						array(
							'action' => 'core/email',
							'args'   => array(
								'to'      => '{{site.admin_email}}',
								'subject' => '{{site.name}}: {{trigger.post.title}}',
								'body'    => '<p><a href="{{trigger.post.url}}">{{trigger.post.title}}</a></p><p>{{trigger.post.excerpt}}</p>',
							),
						),
					),
				),
			),
			'cf7-forward'       => array(
				'name'        => __( 'Forward Contact Form 7 submissions', 'perforks-workflow-automations' ),
				'description' => __( 'Emails every submission (all fields) to extra recipients.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array( 'id' => 'cf7/submitted' ),
					'steps'   => array(
						array(
							'action' => 'core/email',
							'args'   => array(
								'to'      => '{{site.admin_email}}',
								'subject' => '{{trigger.form.title}}',
								'body'    => '<pre>{{trigger.all}}</pre><p>{{trigger.page}}</p>',
							),
						),
					),
				),
			),
			'monthly-cleanup'   => array(
				'name'        => __( 'Clean up the database on the 1st of each month', 'perforks-workflow-automations' ),
				'description' => __( 'Removes expired transients, spam/trashed comments and keeps the last 5 revisions of each post.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/schedule',
						'args' => array(
							'mode'         => 'monthly',
							'day_of_month' => 1,
							'time'         => '04:30',
						),
					),
					'steps'   => array(
						array(
							'action' => 'core/cleanup',
							'args'   => array(
								'transients' => true,
								'spam'       => true,
								'revisions'  => 5,
							),
						),
					),
				),
			),
			'plugin-deactivated' => array(
				'name'        => __( 'Email me when a plugin is deactivated', 'perforks-workflow-automations' ),
				'description' => __( 'A security and maintenance alert: you hear about every plugin that is switched off, by anyone.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'core/plugin_deactivated', array(), '{{site.name}}: ' . __( 'plugin deactivated', 'perforks-workflow-automations' ), '<p>{{trigger.plugin}}</p>' ),
			),
			'updates-report'     => array(
				'name'        => __( 'Email me what was updated', 'perforks-workflow-automations' ),
				'description' => __( 'After WordPress, a plugin, a theme or translations are updated, by anyone or automatically, you get the list.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'core/updated', array(), '{{site.name}}: ' . __( 'updated', 'perforks-workflow-automations' ) . ' {{trigger.type}}', '<p>{{trigger.items}}</p>' ),
			),
			'woo-new-order'      => array(
				'name'        => __( 'WooCommerce: email me every new order', 'perforks-workflow-automations' ),
				'description' => __( 'Order number, customer, items and total, with a link to the order.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'woo/new_order', array(), '{{site.name}}: ' . __( 'new order', 'perforks-workflow-automations' ) . ' #{{trigger.order.number}} ({{trigger.order.total}})', '<p>{{trigger.order.name}} — {{trigger.order.email}}</p><p>{{trigger.order.items}}</p><p><a href="{{trigger.order.edit_url}}">#{{trigger.order.number}}</a></p>' ),
			),
			'woo-low-stock'      => array(
				'name'        => __( 'WooCommerce: email me when a product runs low', 'perforks-workflow-automations' ),
				'description' => __( 'Product, SKU and the stock left, so you can reorder in time.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'woo/low_stock', array(), '{{site.name}}: ' . __( 'low stock', 'perforks-workflow-automations' ) . ' — {{trigger.product.name}}', '<p>{{trigger.product.name}} ({{trigger.product.sku}}): {{trigger.product.stock}}</p><p><a href="{{trigger.product.edit_url}}">{{trigger.product.name}}</a></p>' ),
			),
			'updraftplus-nightly' => array(
				'name'        => __( 'UpdraftPlus: back up every night at 02:00', 'perforks-workflow-automations' ),
				'description' => __( 'A full UpdraftPlus backup (files and database) every night, sent to the remote storage set in UpdraftPlus.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/schedule',
						'args' => array(
							'mode'  => 'interval',
							'every' => 1,
							'unit'  => 'days',
							'start' => $today . ' 02:00',
						),
					),
					'steps'   => array(
						array(
							'action' => 'updraftplus/backup',
							'args'   => array( 'what' => 'all' ),
						),
					),
				),
			),
			'duplicator-weekly'  => array(
				'name'        => __( 'Duplicator: back up every Saturday at 03:00', 'perforks-workflow-automations' ),
				'description' => __( 'Queues a Duplicator backup with its default template every week.', 'perforks-workflow-automations' ),
				'recipe'      => array(
					'trigger' => array(
						'id'   => 'core/schedule',
						'args' => array(
							'mode' => 'weekly',
							'days' => array( 6 ),
							'time' => '03:00',
						),
					),
					'steps'   => array(
						array(
							'action' => 'duplicator/backup',
							'args'   => array( 'scope' => 'template' ),
						),
					),
				),
			),
			'duplicator-failed'  => array(
				'name'        => __( 'Duplicator: email me when a backup fails', 'perforks-workflow-automations' ),
				'description' => __( 'You hear at once when a backup could not be built, with the error.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'duplicator/backup_failed', array(), '{{site.name}}: ' . __( 'backup failed', 'perforks-workflow-automations' ), '<p>{{trigger.backup.name}}</p><p>{{trigger.error}}</p>' ),
			),
			'edd-purchase'       => array(
				'name'        => __( 'Easy Digital Downloads: email me every purchase', 'perforks-workflow-automations' ),
				'description' => __( 'Customer, items and total of each completed purchase.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'edd/purchase', array(), '{{site.name}}: ' . __( 'new purchase', 'perforks-workflow-automations' ) . ' #{{trigger.order.number}} ({{trigger.order.total}} {{trigger.order.currency}})', '<p>{{trigger.order.name}} — {{trigger.order.email}}</p><p>{{trigger.order.items}}</p><p><a href="{{trigger.order.edit_url}}">#{{trigger.order.number}}</a></p>' ),
			),
			'pmpro-checkout'     => array(
				'name'        => __( 'Paid Memberships Pro: email me every new membership', 'perforks-workflow-automations' ),
				'description' => __( 'Member, level and amount of each completed checkout.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'pmpro/checkout', array(), '{{site.name}}: ' . __( 'new member', 'perforks-workflow-automations' ) . ' — {{trigger.level.name}}', '<p>{{trigger.user.display_name}} — {{trigger.user.email}}</p><p>{{trigger.level.name}}: {{trigger.order.total}}</p>' ),
			),
			'um-registered'      => array(
				'name'        => __( 'Ultimate Member: email me when someone registers', 'perforks-workflow-automations' ),
				'description' => __( 'Name, email and account status of every new registration, so you can approve it quickly.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'um/registered', array(), '{{site.name}}: ' . __( 'new registration', 'perforks-workflow-automations' ) . ' — {{trigger.user.display_name}}', '<p>{{trigger.user.display_name}} — {{trigger.user.email}}</p><p>{{trigger.status}}</p>' ),
			),
			'tutor-completed'    => array(
				'name'        => __( 'Tutor LMS: congratulate students who complete a course', 'perforks-workflow-automations' ),
				'description' => __( 'Emails the student when they complete a course. Edit the text before activating.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'tutor/course_completed', array(), __( 'Congratulations!', 'perforks-workflow-automations' ) . ' {{trigger.course.title}}', '<p>{{trigger.student.display_name}},</p><p>' . esc_html__( 'You completed the course', 'perforks-workflow-automations' ) . ' <a href="{{trigger.course.url}}">{{trigger.course.title}}</a>.</p><p>{{site.name}}</p>', '{{trigger.student.email}}' ),
			),
			'lifterlms-completed' => array(
				'name'        => __( 'LifterLMS: congratulate students who complete a course', 'perforks-workflow-automations' ),
				'description' => __( 'Emails the student when they complete a course. Edit the text before activating.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'lifterlms/course_completed', array(), __( 'Congratulations!', 'perforks-workflow-automations' ) . ' {{trigger.course.title}}', '<p>{{trigger.student.display_name}},</p><p>' . esc_html__( 'You completed the course', 'perforks-workflow-automations' ) . ' <a href="{{trigger.course.url}}">{{trigger.course.title}}</a>.</p><p>{{site.name}}</p>', '{{trigger.student.email}}' ),
			),
			'ssa-booked'         => array(
				'name'        => __( 'Simply Schedule Appointments: email me every booking', 'perforks-workflow-automations' ),
				'description' => __( 'Customer, time and appointment type of every new booking.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'ssa/booked', array(), '{{site.name}}: ' . __( 'new booking', 'perforks-workflow-automations' ) . ' — {{trigger.appointment.start}}', '<p>{{trigger.appointment.type}}: {{trigger.appointment.start}}</p><p>{{trigger.appointment.name}} — {{trigger.appointment.email}} — {{trigger.appointment.phone}}</p><p><a href="{{trigger.appointment.edit_url}}">{{trigger.appointment.type}}</a></p>' ),
			),
			'bbpress-new-topic'  => array(
				'name'        => __( 'bbPress: email me every new topic', 'perforks-workflow-automations' ),
				'description' => __( 'Forum, title, author and a link to each new topic, so you can moderate or answer it.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( 'bbpress/new_topic', array(), '{{site.name}}: ' . __( 'new topic', 'perforks-workflow-automations' ) . ' — {{trigger.topic.title}}', '<p>{{trigger.forum.title}}: <a href="{{trigger.topic.url}}">{{trigger.topic.title}}</a></p><p>{{trigger.author.name}}</p>' ),
			),
		);
		// The same "forward the submissions" recipe for every form plugin.
		$forms = array(
			'wpforms'     => array( 'wpforms/submitted', 'WPForms' ),
			'fluentform'  => array( 'fluentform/submitted', 'Fluent Forms' ),
			'ninja-forms' => array( 'ninja-forms/submitted', 'Ninja Forms' ),
			'formidable'  => array( 'formidable/submitted', 'Formidable Forms' ),
			'forminator'  => array( 'forminator/submitted', 'Forminator' ),
			'mammoth'     => array( 'mammoth/submitted', 'Mammoth Forms' ),
		);
		foreach ( $forms as $key => $form ) {
			$all[ $key . '-forward' ] = array(
				/* translators: %s: form plugin name. */
				'name'        => sprintf( __( 'Forward %s submissions', 'perforks-workflow-automations' ), $form[1] ),
				'description' => __( 'Emails every submission (all fields) to extra recipients.', 'perforks-workflow-automations' ),
				'recipe'      => self::email( $form[0], array(), '{{trigger.form.title}}', '<pre>{{trigger.all}}</pre>' ),
			);
		}
		return $all;
	}

	/**
	 * A recipe that sends one email when a trigger fires.
	 *
	 * @param string $trigger Trigger id.
	 * @param array  $args    Trigger args.
	 * @param string $subject Subject.
	 * @param string $body    Body (HTML).
	 * @param string $to      Recipient (default: the site's admin email).
	 * @return array
	 */
	private static function email( $trigger, array $args, $subject, $body, $to = '{{site.admin_email}}' ) {
		return array(
			'trigger' => array(
				'id'   => $trigger,
				'args' => $args,
			),
			'steps'   => array(
				array(
					'action' => 'core/email',
					'args'   => array(
						'to'      => $to,
						'subject' => $subject,
						'body'    => $body,
					),
				),
			),
		);
	}

	/**
	 * Whether a template can be used on this site, and why not.
	 *
	 * @param array $template Template.
	 * @return array available (bool), needs (string[]: names of plugins that are not active), plugin (bool: it uses
	 *               another plugin's trigger or action, so it is a suggestion for this site).
	 */
	public static function status( array $template ) {
		$result = self::needs( $template['recipe'] );
		return array(
			'available' => ! $result['needs'],
			'needs'     => $result['needs'],
			'plugin'    => $result['plugin'],
		);
	}

	/**
	 * Which plugins a recipe's trigger and steps need that are not active.
	 *
	 * @param array $recipe Recipe data (trigger, steps).
	 * @return array needs (string[]: plugin names), plugin (bool: it uses another plugin's trigger or action).
	 */
	public static function needs( array $recipe ) {
		$defs   = array();
		$defs[] = isset( $recipe['trigger']['id'] ) ? AutoAny_Registry::get_trigger( $recipe['trigger']['id'] ) : null;
		foreach ( isset( $recipe['steps'] ) ? (array) $recipe['steps'] : array() as $step ) {
			$defs[] = isset( $step['action'] ) ? AutoAny_Registry::get_action( $step['action'] ) : null;
		}
		$needs  = array();
		$plugin = false;
		foreach ( $defs as $def ) {
			if ( ! $def ) {
				$needs[] = __( 'a newer version of this plugin', 'perforks-workflow-automations' );
				continue;
			}
			if ( ! empty( $def['requires'] ) && '' !== (string) $def['requires_label'] && false === strpos( (string) $def['requires_label'], 'WordPress' ) ) {
				$plugin = true;
			}
			if ( ! AutoAny_Registry::available( $def ) ) {
				$needs[] = '' !== (string) $def['requires_label'] ? $def['requires_label'] : __( 'a plugin', 'perforks-workflow-automations' );
			}
		}
		return array(
			'needs'  => array_values( array_unique( $needs ) ),
			'plugin' => $plugin,
		);
	}

	/**
	 * Templates suggested for this site: they use a plugin that is active here.
	 *
	 * @return string[] Keys.
	 */
	public static function suggested() {
		$out = array();
		foreach ( self::all() as $key => $template ) {
			$status = self::status( $template );
			if ( $status['available'] && $status['plugin'] ) {
				$out[] = $key;
			}
		}
		return $out;
	}

	/**
	 * Suggestions the administrators have not seen yet (new plugins since the last look).
	 *
	 * @return string[] Keys.
	 */
	public static function unseen() {
		return array_values( array_diff( self::suggested(), (array) get_option( 'autoany_templates_seen', array() ), self::added() ) );
	}

	/**
	 * Remember the current suggestions as seen.
	 */
	public static function mark_seen() {
		$seen = array_values( array_unique( array_merge( (array) get_option( 'autoany_templates_seen', array() ), self::suggested() ) ) );
		update_option( 'autoany_templates_seen', $seen, false );
	}

	/**
	 * Templates already added on this site (by key).
	 *
	 * @return string[]
	 */
	public static function added() {
		return array_values( array_filter( (array) get_option( 'autoany_templates_added', array() ), 'is_string' ) );
	}

	/**
	 * Create a paused recipe from a template.
	 *
	 * @param string $key Template key.
	 * @return int|WP_Error
	 */
	public static function create( $key ) {
		$all = self::all();
		if ( ! isset( $all[ $key ] ) ) {
			return new WP_Error( 'autoany_template', __( 'Unknown template.', 'perforks-workflow-automations' ) );
		}
		if ( ! self::status( $all[ $key ] )['available'] ) {
			return new WP_Error( 'autoany_template', __( 'This template needs a plugin that is not active.', 'perforks-workflow-automations' ) );
		}
		$data = AutoAny_Recipes::sanitize( $all[ $key ]['recipe'] );
		if ( is_wp_error( $data ) ) {
			return $data;
		}
		$id = AutoAny_Recipes::save( 0, $all[ $key ]['name'], $data, 'draft' );
		if ( ! is_wp_error( $id ) ) {
			$added = self::added();
			if ( ! in_array( $key, $added, true ) ) {
				$added[] = $key;
				update_option( 'autoany_templates_added', $added, false );
			}
		}
		return $id;
	}
}
