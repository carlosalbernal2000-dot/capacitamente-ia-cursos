<?php
/** Minimum completeness checks before a reviewed activity can be published. */
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cap_IA_Activity_Validator {
	public static function prompt() {
		return "\nACTIVIDADES AUTOCONTENIDAS: En cada campo actividad escribe el enunciado completo y después el encabezado literal 'Solución orientativa:' seguido de respuestas concretas explicadas. Incluye el caso, todos los datos, el párrafo con huecos, banco de palabras, opciones o elementos a relacionar que pidas usar. No anuncies ejercicios sin desarrollarlos ni remitas a soluciones ausentes. Usa casos simulados que se puedan resolver leyendo la lección, sin materiales externos, entregas ni intervención docente.\n";
	}

	/** Return a review instruction, or an empty string for a complete format. */
	public static function error( $activity ) {
		if ( ! is_string( $activity ) ) {
			return 'Completa la actividad con un enunciado y una solución orientativa.';
		}
		// Preserve block boundaries so an HTML solution heading is also accepted.
		$text = preg_replace( '/<\/?(?:p|div|h[1-6]|li|br)\b[^>]*>/i', "\n", $activity );
		$text = trim( html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$pattern = '/\b(?:soluci[oó]n(?:\s+orientativa)?|respuesta(?:\s+(?:orientativa|esperada))?)\s*(?::|\r?\n)\s*/iu';
		if ( ! preg_match( $pattern, $text, $match, PREG_OFFSET_CAPTURE ) ) {
			return 'Añade «Solución orientativa:» y las respuestas concretas después del enunciado. Revisa también que estén incluidos todos los datos, párrafos y opciones del ejercicio.';
		}
		$offset = $match[0][1];
		$instructions = trim( substr( $text, 0, $offset ) );
		$solution = trim( substr( $text, $offset + strlen( $match[0][0] ) ) );
		if ( '' === $instructions || '' === $solution ) {
			return 'La actividad necesita tanto un enunciado como una solución orientativa con respuestas; no basta con el encabezado.';
		}
		return '';
	}
}
