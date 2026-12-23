<?php
/**
 * Tutor LMS and LifterLMS: enrolments, completed courses and lessons, finished quizzes; enrol and unenrol students.
 *
 * @package Perforks_Workflow_Automations
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plain data about a post the learning triggers mention: a course, lesson or quiz.
 *
 * @param int $post_id Post id.
 * @return array
 */
function autoany_learning_item( $post_id ) {
	$post = (int) $post_id > 0 ? get_post( (int) $post_id ) : null; // Never get_post( 0 ): that is the "current" post.
	if ( ! $post ) {
		return array(
			'id'    => (int) $post_id,
			'title' => '',
			'url'   => '',
		);
	}
	return array(
		'id'    => (int) $post->ID,
		'title' => get_the_title( $post ),
		'url'   => (string) get_permalink( $post ),
	);
}

/**
 * Shape of every learning trigger's context: the student, the course and extra keys (lesson, quiz, score…).
 *
 * @param int   $user_id   Student.
 * @param int   $course_id Course.
 * @param array $extra     Extra keys.
 * @return array
 */
function autoany_learning_context( $user_id, $course_id, array $extra = array() ) {
	return array_merge(
		array(
			'user_id'   => (int) $user_id,
			'course_id' => (int) $course_id,
			'student'   => autoany_user_context( (int) $user_id ),
			'course'    => autoany_learning_item( $course_id ),
		),
		$extra
	);
}

/**
 * Check the course and student of an enrol or unenrol step.
 *
 * @param int      $course_id  Course (or membership) id.
 * @param int      $user_id    Student id.
 * @param string[] $post_types Allowed post types.
 * @return array|WP_Error array( WP_Post, WP_User ).
 */
function autoany_learning_target( $course_id, $user_id, array $post_types ) {
	$course = (int) $course_id > 0 ? get_post( (int) $course_id ) : null;
	if ( ! $course || ! in_array( $course->post_type, $post_types, true ) ) {
		/* translators: %s: course id. */
		return new WP_Error( 'autoany_course_missing', sprintf( __( 'Course %s does not exist.', 'perforks-workflow-automations' ), (string) $course_id ) );
	}
	$user = (int) $user_id > 0 ? get_userdata( (int) $user_id ) : false;
	if ( ! $user || ( is_multisite() && ! is_user_member_of_blog( $user->ID ) ) ) { // On a network, only members of this site.
		/* translators: %s: user id. */
		return new WP_Error( 'autoany_user_missing', sprintf( __( 'User %s does not exist.', 'perforks-workflow-automations' ), (string) $user_id ) );
	}
	return array( $course, $user );
}

add_action(
	'autoany_register',
	function () {
		$course_filter = array(
			'course_id' => array(
				'type'  => 'int',
				'label' => __( 'Only for this course ID (0 = any course)', 'perforks-workflow-automations' ),
			),
		);
		$result_filter = array(
			'result' => array(
				'type'    => 'select',
				'label'   => __( 'Result', 'perforks-workflow-automations' ),
				'default' => '',
				'options' => array(
					''     => __( 'Any result', 'perforks-workflow-automations' ),
					'pass' => __( 'Passed', 'perforks-workflow-automations' ),
					'fail' => __( 'Failed', 'perforks-workflow-automations' ),
				),
			),
		);
		$other_course  = function ( $args, $course_id ) {
			return ! empty( $args['course_id'] ) && (int) $args['course_id'] !== (int) $course_id;
		};
		$tokens        = array( 'trigger.student.display_name', 'trigger.student.email', 'trigger.user_id', 'trigger.course.title', 'trigger.course.url', 'trigger.course_id' );
		$user_field    = array(
			'type'     => 'int',
			'label'    => __( 'User ID of the student (e.g. {{trigger.user_id}})', 'perforks-workflow-automations' ),
			'required' => true,
		);

		/* ---------- Tutor LMS ---------- */

		$g_tutor  = 'Tutor LMS';
		$r_tutor  = function () {
			return function_exists( 'tutor_utils' ) && function_exists( 'tutor' );
		};
		$tutor_pt = function () {
			return function_exists( 'tutor' ) ? array( tutor()->course_post_type ) : array( 'courses' );
		};

		AutoAny_Registry::trigger(
			'tutor/enrolled',
			array(
				'label'          => __( 'Tutor LMS: student enrolled in a course', 'perforks-workflow-automations' ),
				'group'          => $g_tutor,
				'hook'           => 'tutor_after_enrolled',
				'accepted_args'  => 3,
				'requires'       => $r_tutor,
				'requires_label' => 'Tutor LMS',
				'fields'         => $course_filter,
				'context'        => function ( $hook_args, $args ) use ( $other_course ) {
					list( $course_id, $user_id ) = array_pad( $hook_args, 2, 0 );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context( $user_id, $course_id );
				},
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'tutor/course_completed',
			array(
				'label'          => __( 'Tutor LMS: student completed a course', 'perforks-workflow-automations' ),
				'group'          => $g_tutor,
				'hook'           => 'tutor_course_complete_after',
				'accepted_args'  => 2,
				'requires'       => $r_tutor,
				'requires_label' => 'Tutor LMS',
				'fields'         => $course_filter,
				'context'        => function ( $hook_args, $args ) use ( $other_course ) {
					list( $course_id, $user_id ) = array_pad( $hook_args, 2, 0 );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context( $user_id, $course_id );
				},
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'tutor/lesson_completed',
			array(
				'label'          => __( 'Tutor LMS: student completed a lesson', 'perforks-workflow-automations' ),
				'group'          => $g_tutor,
				'hook'           => 'tutor_mark_lesson_complete_after',
				'accepted_args'  => 2,
				'requires'       => $r_tutor,
				'requires_label' => 'Tutor LMS',
				'fields'         => $course_filter,
				'context'        => function ( $hook_args, $args ) use ( $other_course ) {
					list( $lesson_id, $user_id ) = array_pad( $hook_args, 2, 0 );
					if ( (int) $lesson_id <= 0 || (int) $user_id <= 0 ) {
						return false;
					}
					$course_id = (int) tutor_utils()->get_course_id_by( 'lesson', (int) $lesson_id );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context( $user_id, $course_id, array( 'lesson' => autoany_learning_item( $lesson_id ) ) );
				},
				'tokens'         => array_merge( array( 'trigger.lesson.title', 'trigger.lesson.url' ), $tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'tutor/quiz_finished',
			array(
				'label'          => __( 'Tutor LMS: student finished a quiz', 'perforks-workflow-automations' ),
				'group'          => $g_tutor,
				'hook'           => 'tutor_quiz/attempt_ended',
				'accepted_args'  => 3,
				'requires'       => $r_tutor,
				'requires_label' => 'Tutor LMS',
				'fields'         => array_merge( $result_filter, $course_filter ),
				'context'        => function ( $hook_args, $args ) use ( $other_course ) {
					list( $attempt_id, $course_id, $user_id ) = array_pad( $hook_args, 3, 0 );
					$attempt = (int) $attempt_id > 0 && method_exists( tutor_utils(), 'get_attempt' ) ? tutor_utils()->get_attempt( (int) $attempt_id ) : null;
					if ( ! $attempt || $other_course( $args, $course_id ) ) {
						return false;
					}
					// "pending" = an answer waits for the instructor's review.
					$result = isset( $attempt->result ) ? (string) $attempt->result : '';
					if ( ! empty( $args['result'] ) && $args['result'] !== $result ) {
						return false;
					}
					$total  = isset( $attempt->total_marks ) ? (float) $attempt->total_marks : 0;
					$earned = isset( $attempt->earned_marks ) ? (float) $attempt->earned_marks : 0;
					return autoany_learning_context(
						$user_id,
						$course_id,
						array(
							'quiz'         => autoany_learning_item( isset( $attempt->quiz_id ) ? $attempt->quiz_id : 0 ),
							'attempt_id'   => (int) $attempt_id,
							'result'       => $result,
							'score'        => $total > 0 ? round( $earned * 100 / $total, 2 ) : 0,
							'earned_marks' => $earned,
							'total_marks'  => $total,
						)
					);
				},
				'tokens'         => array_merge( array( 'trigger.quiz.title', 'trigger.result', 'trigger.score', 'trigger.earned_marks', 'trigger.total_marks' ), $tokens ),
			)
		);

		$tutor_target = function ( $args ) use ( $tutor_pt ) {
			if ( ! current_user_can( 'manage_tutor' ) ) {
				return new WP_Error( 'autoany_tutor_cap', __( 'The recipe owner may not manage Tutor LMS enrolments.', 'perforks-workflow-automations' ) );
			}
			$target = autoany_learning_target( $args['course_id'], $args['user_id'], $tutor_pt() );
			if ( ! is_wp_error( $target ) && class_exists( '\Tutor\Cache\TutorCache' ) && method_exists( '\Tutor\Cache\TutorCache', 'set' ) ) {
				// Tutor remembers "not enrolled" for the rest of the request; a step earlier in the same run (or
				// another recipe in the same queue run) may have changed that since.
				foreach ( array( '1', '' ) as $complete ) {
					\Tutor\Cache\TutorCache::set( 'tutor_is_enrolled_' . $target[0]->ID . '_' . $target[1]->ID . '_' . $complete, false );
				}
			}
			return $target;
		};

		AutoAny_Registry::action(
			'tutor/enroll',
			array(
				'label'          => __( 'Tutor LMS: enrol a user in a course', 'perforks-workflow-automations' ),
				'group'          => $g_tutor,
				'requires'       => $r_tutor,
				'requires_label' => 'Tutor LMS',
				'dangerous'      => true,
				'fields'         => array(
					'course_id' => array(
						'tokens'   => false,
						'type'     => 'int',
						'label'    => __( 'Course ID (Tutor LMS → Courses)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'user_id'   => $user_field,
				),
				'run'            => function ( $args ) use ( $tutor_target ) {
					$target = $tutor_target( $args );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					list( $course, $user ) = $target;
					if ( ! class_exists( '\Tutor\Models\EnrollmentModel' ) || ! method_exists( '\Tutor\Models\EnrollmentModel', 'do_enroll' ) ) {
						return new WP_Error( 'autoany_tutor_api', __( 'This version of Tutor LMS cannot enrol students from a recipe.', 'perforks-workflow-automations' ) );
					}
					$model = '\Tutor\Models\EnrollmentModel';
					$found = $model::is_enrolled( $course->ID, $user->ID, false ); // Completed or pending (an unpaid order).
					if ( $found && 'pending' === get_post_status( $found->ID ) && method_exists( $model, 'update_enrollments' ) ) {
						$model::update_enrollments( 'completed', array( (int) $found->ID ) );
						do_action( 'tutor_after_enrolled', $course->ID, $user->ID, (int) $found->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Tutor's own hook, fired as do_enroll() does for a completed enrolment.
						return array(
							/* translators: 1: user name, 2: course title. */
							'message' => sprintf( __( 'Pending enrolment of %1$s in %2$s completed', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
							'id'      => (int) $found->ID,
						);
					}
					if ( $found ) {
						return array(
							/* translators: 1: user name, 2: course title. */
							'message' => sprintf( __( '%1$s was already enrolled in %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
							'id'      => (int) $found->ID,
						);
					}
					// A paid course would get a "pending" enrolment that waits for a payment; the owner enrols for free.
					$complete = function ( $data ) {
						$data['post_status'] = 'completed';
						return $data;
					};
					add_filter( 'tutor_enroll_data', $complete, 999 );
					try {
						$id = (int) $model::do_enroll( $course->ID, 0, $user->ID );
					} finally {
						remove_filter( 'tutor_enroll_data', $complete, 999 );
					}
					if ( ! $id ) {
						/* translators: %s: course title. */
						return new WP_Error( 'autoany_tutor_enroll', sprintf( __( 'Tutor LMS did not enrol the user in %s (is the course published?).', 'perforks-workflow-automations' ), get_the_title( $course ) ) );
					}
					return array(
						/* translators: 1: user name, 2: course title. */
						'message' => sprintf( __( '%1$s enrolled in %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
						'id'      => $id,
					);
				},
			)
		);

		AutoAny_Registry::action(
			'tutor/unenroll',
			array(
				'label'          => __( 'Tutor LMS: cancel a course enrolment', 'perforks-workflow-automations' ),
				'group'          => $g_tutor,
				'requires'       => $r_tutor,
				'requires_label' => 'Tutor LMS',
				'dangerous'      => true,
				'fields'         => array(
					'course_id' => array(
						'tokens'   => false,
						'type'     => 'int',
						'label'    => __( 'Course ID (Tutor LMS → Courses)', 'perforks-workflow-automations' ),
						'required' => true,
					),
					'user_id'   => $user_field,
				),
				'run'            => function ( $args ) use ( $tutor_target ) {
					$target = $tutor_target( $args );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					list( $course, $user ) = $target;
					if ( ! method_exists( tutor_utils(), 'cancel_course_enrol' ) || ! class_exists( '\Tutor\Models\EnrollmentModel' ) ) {
						return new WP_Error( 'autoany_tutor_api', __( 'This version of Tutor LMS cannot cancel enrolments from a recipe.', 'perforks-workflow-automations' ) );
					}
					$model = '\Tutor\Models\EnrollmentModel';
					if ( ! $model::is_enrolled( $course->ID, $user->ID ) ) {
						return array(
							/* translators: 1: user name, 2: course title. */
							'message' => sprintf( __( '%1$s was not enrolled in %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
						);
					}
					tutor_utils()->cancel_course_enrol( $course->ID, $user->ID, 'canceled' ); // Never "cancel": Tutor stops the request after that one.
					return array(
						/* translators: 1: user name, 2: course title. */
						'message' => sprintf( __( 'Enrolment of %1$s in %2$s cancelled', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
					);
				},
			)
		);

		/* ---------- LifterLMS ---------- */

		$g_llms  = 'LifterLMS';
		$r_llms  = function () {
			return function_exists( 'llms_enroll_student' ) && class_exists( 'LLMS_Student' );
		};
		$llms_pt = function () {
			return function_exists( 'llms_get_enrollable_post_types' ) ? (array) llms_get_enrollable_post_types() : array( 'course', 'llms_membership' );
		};
		// The course a lesson (or a quiz's lesson) belongs to.
		$llms_course_of = function ( $lesson_id ) {
			$lesson = (int) $lesson_id > 0 && function_exists( 'llms_get_post' ) ? llms_get_post( (int) $lesson_id ) : null;
			return $lesson && method_exists( $lesson, 'get' ) ? (int) $lesson->get( 'parent_course' ) : 0;
		};

		AutoAny_Registry::trigger(
			'lifterlms/enrolled',
			array(
				'label'          => __( 'LifterLMS: student enrolled in a course', 'perforks-workflow-automations' ),
				'group'          => $g_llms,
				'hook'           => 'llms_user_enrolled_in_course',
				'accepted_args'  => 2,
				'requires'       => $r_llms,
				'requires_label' => 'LifterLMS',
				'fields'         => $course_filter,
				'context'        => function ( $hook_args, $args ) use ( $other_course ) {
					list( $user_id, $course_id ) = array_pad( $hook_args, 2, 0 );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context( $user_id, $course_id );
				},
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'lifterlms/course_completed',
			array(
				'label'          => __( 'LifterLMS: student completed a course', 'perforks-workflow-automations' ),
				'group'          => $g_llms,
				'hook'           => 'lifterlms_course_completed',
				'accepted_args'  => 2,
				'requires'       => $r_llms,
				'requires_label' => 'LifterLMS',
				'fields'         => $course_filter,
				'context'        => function ( $hook_args, $args ) use ( $other_course ) {
					list( $user_id, $course_id ) = array_pad( $hook_args, 2, 0 );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context( $user_id, $course_id );
				},
				'tokens'         => $tokens,
			)
		);

		AutoAny_Registry::trigger(
			'lifterlms/lesson_completed',
			array(
				'label'          => __( 'LifterLMS: student completed a lesson', 'perforks-workflow-automations' ),
				'group'          => $g_llms,
				'hook'           => 'lifterlms_lesson_completed',
				'accepted_args'  => 2,
				'requires'       => $r_llms,
				'requires_label' => 'LifterLMS',
				'fields'         => $course_filter,
				'context'        => function ( $hook_args, $args ) use ( $other_course, $llms_course_of ) {
					list( $user_id, $lesson_id ) = array_pad( $hook_args, 2, 0 );
					$course_id                   = $llms_course_of( $lesson_id );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context( $user_id, $course_id, array( 'lesson' => autoany_learning_item( $lesson_id ) ) );
				},
				'tokens'         => array_merge( array( 'trigger.lesson.title', 'trigger.lesson.url' ), $tokens ),
			)
		);

		AutoAny_Registry::trigger(
			'lifterlms/quiz_finished',
			array(
				'label'          => __( 'LifterLMS: student finished a quiz', 'perforks-workflow-automations' ),
				'group'          => $g_llms,
				'hook'           => 'lifterlms_quiz_completed',
				'accepted_args'  => 3,
				'requires'       => $r_llms,
				'requires_label' => 'LifterLMS',
				'fields'         => array_merge( $result_filter, $course_filter ),
				'context'        => function ( $hook_args, $args ) use ( $other_course, $llms_course_of ) {
					list( $user_id, $quiz_id, $attempt ) = array_pad( $hook_args, 3, null );
					if ( ! is_object( $attempt ) || ! method_exists( $attempt, 'get' ) ) {
						return false;
					}
					// "pending" = an answer waits for the instructor's review.
					$result = (string) $attempt->get( 'status' );
					if ( ! empty( $args['result'] ) && $args['result'] !== $result ) {
						return false;
					}
					$course_id = $llms_course_of( $attempt->get( 'lesson_id' ) );
					if ( $other_course( $args, $course_id ) ) {
						return false;
					}
					return autoany_learning_context(
						$user_id,
						$course_id,
						array(
							'quiz'       => autoany_learning_item( $quiz_id ),
							'lesson'     => autoany_learning_item( $attempt->get( 'lesson_id' ) ),
							'attempt_id' => method_exists( $attempt, 'get_id' ) ? (int) $attempt->get_id() : 0,
							'result'     => $result,
							'score'      => round( (float) $attempt->get( 'grade' ), 2 ),
						)
					);
				},
				'tokens'         => array_merge( array( 'trigger.quiz.title', 'trigger.result', 'trigger.score', 'trigger.lesson.title' ), $tokens ),
			)
		);

		$llms_fields = array(
			'course_id' => array(
				'tokens'   => false,
				'type'     => 'int',
				'label'    => __( 'Course or membership ID (LifterLMS → Courses / Memberships)', 'perforks-workflow-automations' ),
				'required' => true,
			),
			'user_id'   => $user_field,
		);

		AutoAny_Registry::action(
			'lifterlms/enroll',
			array(
				'label'          => __( 'LifterLMS: enrol a user in a course or membership', 'perforks-workflow-automations' ),
				'group'          => $g_llms,
				'requires'       => $r_llms,
				'requires_label' => 'LifterLMS',
				'dangerous'      => true,
				'fields'         => $llms_fields,
				'run'            => function ( $args ) use ( $llms_pt ) {
					$target = autoany_learning_target( $args['course_id'], $args['user_id'], $llms_pt() );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					list( $course, $user ) = $target;
					if ( ! current_user_can( 'enroll', $course->ID ) ) {
						return new WP_Error( 'autoany_llms_cap', __( 'The recipe owner may not enrol students in LifterLMS.', 'perforks-workflow-automations' ) );
					}
					if ( function_exists( 'llms_is_user_enrolled' ) && llms_is_user_enrolled( $user->ID, $course->ID, 'all', false ) ) {
						return array(
							/* translators: 1: user name, 2: course title. */
							'message' => sprintf( __( '%1$s was already enrolled in %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
						);
					}
					if ( ! llms_enroll_student( $user->ID, $course->ID, 'perforks-workflow-automations' ) ) {
						/* translators: %s: course title. */
						return new WP_Error( 'autoany_llms_enroll', sprintf( __( 'LifterLMS did not enrol the user in %s.', 'perforks-workflow-automations' ), get_the_title( $course ) ) );
					}
					return array(
						/* translators: 1: user name, 2: course title. */
						'message' => sprintf( __( '%1$s enrolled in %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
					);
				},
			)
		);

		AutoAny_Registry::action(
			'lifterlms/unenroll',
			array(
				'label'          => __( 'LifterLMS: remove a user from a course or membership', 'perforks-workflow-automations' ),
				'group'          => $g_llms,
				'requires'       => $r_llms,
				'requires_label' => 'LifterLMS',
				'dangerous'      => true,
				'fields'         => $llms_fields,
				'run'            => function ( $args ) use ( $llms_pt ) {
					$target = autoany_learning_target( $args['course_id'], $args['user_id'], $llms_pt() );
					if ( is_wp_error( $target ) ) {
						return $target;
					}
					list( $course, $user ) = $target;
					if ( ! current_user_can( 'unenroll', $course->ID ) ) {
						return new WP_Error( 'autoany_llms_cap', __( 'The recipe owner may not remove students in LifterLMS.', 'perforks-workflow-automations' ) );
					}
					if ( ! function_exists( 'llms_unenroll_student' ) || ! llms_unenroll_student( $user->ID, $course->ID, 'expired', 'any' ) ) {
						return array(
							/* translators: 1: user name, 2: course title. */
							'message' => sprintf( __( '%1$s was not enrolled in %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
						);
					}
					return array(
						/* translators: 1: user name, 2: course title. */
						'message' => sprintf( __( '%1$s removed from %2$s', 'perforks-workflow-automations' ), $user->display_name, get_the_title( $course ) ),
					);
				},
			)
		);
	}
);
