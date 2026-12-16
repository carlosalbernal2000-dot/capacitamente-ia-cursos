<?php
/**
 * Course Active Date Range / Schedule Enforcement (Desde fecha -> Hasta fecha).
 * Stores `_cap_course_start_date` and `_cap_course_end_date` on `lp_course`,
 * displays an institutional availability banner on the course frontend,
 * and enforces enrollment windows via LearnPress hooks.
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Course_Schedule {

	const META_START = '_cap_course_start_date';
	const META_END   = '_cap_course_end_date';

	/**
	 * Register frontend schedule banner and LearnPress enrollment enforcement hooks.
	 */
	public static function init() {
		add_filter( 'learn-press/can-enroll-course', array( __CLASS__, 'filter_can_enroll' ), 20, 2 );
		add_filter( 'the_content', array( __CLASS__, 'prepend_schedule_banner' ), 15 );
	}

	/**
	 * Save sanitized YYYY-MM-DD schedule dates on a course.
	 *
	 * @param int    $course_id  Course post ID.
	 * @param string $start_date Start date (YYYY-MM-DD or empty).
	 * @param string $end_date   End date (YYYY-MM-DD or empty).
	 */
	public static function save_dates( $course_id, $start_date, $end_date ) {
		$start = self::sanitize_date( $start_date );
		$end   = self::sanitize_date( $end_date );

		if ( '' !== $start && '' !== $end && $end < $start ) {
			$tmp   = $start;
			$start = $end;
			$end   = $tmp;
		}

		if ( '' !== $start ) {
			update_post_meta( $course_id, self::META_START, $start );
		} else {
			delete_post_meta( $course_id, self::META_START );
		}

		if ( '' !== $end ) {
			update_post_meta( $course_id, self::META_END, $end );
		} else {
			delete_post_meta( $course_id, self::META_END );
		}
	}

	/**
	 * Sanitize a YYYY-MM-DD date string.
	 *
	 * @param string $raw Raw date.
	 * @return string
	 */
	public static function sanitize_date( $raw ) {
		$raw = trim( (string) $raw );
		return preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ? $raw : '';
	}

	/**
	 * Inspect a course's active schedule state relative to site local date.
	 *
	 * @param int $course_id Course post ID.
	 * @return array<string, string>
	 */
	public static function get_schedule_info( $course_id ) {
		$start = self::sanitize_date( (string) get_post_meta( $course_id, self::META_START, true ) );
		$end   = self::sanitize_date( (string) get_post_meta( $course_id, self::META_END, true ) );

		if ( '' === $start && '' === $end ) {
			return array(
				'start_date'  => '',
				'end_date'    => '',
				'start_human' => '',
				'end_human'   => '',
				'state'       => 'always',
				'label'       => '',
			);
		}

		$today       = current_time( 'Y-m-d' );
		$start_human = '' !== $start ? date_i18n( 'd/m/Y', strtotime( $start ) ) : '';
		$end_human   = '' !== $end ? date_i18n( 'd/m/Y', strtotime( $end ) ) : '';

		if ( '' !== $start && $today < $start ) {
			$state = 'upcoming';
			$label = '' !== $end_human
				? sprintf( 'Próximo: %s al %s', $start_human, $end_human )
				: sprintf( 'Inicia el %s', $start_human );
		} elseif ( '' !== $end && $today > $end ) {
			$state = 'expired';
			$label = sprintf( 'Vigencia cerrada (%s)', $end_human );
		} else {
			$state = 'active';
			if ( '' !== $start_human && '' !== $end_human ) {
				$label = sprintf( 'Activo: %s al %s', $start_human, $end_human );
			} elseif ( '' !== $end_human ) {
				$label = sprintf( 'Activo hasta %s', $end_human );
			} else {
				$label = sprintf( 'Activo desde %s', $start_human );
			}
		}

		return array(
			'start_date'  => $start,
			'end_date'    => $end,
			'start_human' => $start_human,
			'end_human'   => $end_human,
			'state'       => $state,
			'label'       => $label,
		);
	}

	/**
	 * Block new enrollments outside the course's active date window (non-admins).
	 *
	 * @param mixed $can_enroll LearnPress enrollment status/bool.
	 * @param mixed $course     Course object or ID.
	 * @return mixed
	 */
	public static function filter_can_enroll( $can_enroll, $course ) {
		if ( current_user_can( 'manage_options' ) ) {
			return $can_enroll;
		}

		$course_id = is_object( $course ) && method_exists( $course, 'get_id' )
			? absint( $course->get_id() )
			: absint( $course );

		if ( $course_id <= 0 ) {
			return $can_enroll;
		}

		$info = self::get_schedule_info( $course_id );
		if ( in_array( $info['state'], array( 'upcoming', 'expired' ), true ) ) {
			return false;
		}

		return $can_enroll;
	}

	/**
	 * Display clean institutional course availability banner on single LearnPress course page.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function prepend_schedule_banner( $content ) {
		if ( is_admin() || ! is_singular( 'lp_course' ) || ! in_the_loop() || ! is_main_query() ) {
			return $content;
		}

		$info = self::get_schedule_info( get_the_ID() );
		if ( 'always' === $info['state'] ) {
			return $content;
		}

		if ( 'upcoming' === $info['state'] ) {
			$bg     = '#eff6ff';
			$border = '#93c5fd';
			$color  = '#1d4ed8';
			$title  = 'Curso programado';
			$text   = '' !== $info['end_human']
				? sprintf( 'Este curso estará activo del %s al %s.', $info['start_human'], $info['end_human'] )
				: sprintf( 'Este curso estará disponible a partir del %s.', $info['start_human'] );
		} elseif ( 'expired' === $info['state'] ) {
			$bg     = '#fef2f2';
			$border = '#fca5a5';
			$color  = '#b91c1c';
			$title  = 'Período de vigencia finalizado';
			$text   = sprintf( 'El plazo de inscripciones para este curso finalizó el %s.', $info['end_human'] );
		} else {
			$bg     = '#ecfdf5';
			$border = '#6ee7b7';
			$color  = '#047857';
			$title  = 'Período de vigencia activo';
			$text   = '' !== $info['start_human'] && '' !== $info['end_human']
				? sprintf( 'Curso disponible del %s al %s.', $info['start_human'], $info['end_human'] )
				: ( '' !== $info['end_human']
					? sprintf( 'Curso disponible hasta el %s.', $info['end_human'] )
					: sprintf( 'Curso disponible desde el %s.', $info['start_human'] ) );
		}

		$banner = sprintf(
			'<div style="margin:0 0 18px;padding:12px 16px;border-radius:10px;background:%s;border:1px solid %s;color:%s;font-size:14px;"><strong>%s:</strong> %s</div>',
			esc_attr( $bg ),
			esc_attr( $border ),
			esc_attr( $color ),
			esc_html( $title ),
			esc_html( $text )
		);

		return $banner . $content;
	}
}
