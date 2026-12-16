<?php
/**
 * Executive Public Certificate Template with Institutional Capacitamente Watermark.
 * Renders a standalone A4-landscape vector-sharp diploma with:
 * - Multi-layer SVG background watermark (CM guilloché seal + subtle diagonal micro-pattern)
 * - Deep navy & metallic gold double frame with corner ornaments
 * - Embossed gold medallion SVG, dual signatures, live verification badge
 * - Print-exact A4 landscape PDF export (@media print)
 */

defined( 'ABSPATH' ) || exit;

class Cap_IA_Certificate_Template {

	/**
	 * Output full standalone HTML document for a certificate (or clean 404 verification state).
	 *
	 * @param array<string, mixed>|null $cert Formatted certificate row or null.
	 * @param string                    $code Requested verification code.
	 */
	public static function render_page( $cert, $code ) {
		$site_name = 'Fundación Capacitamente';
		$back_url  = ( is_user_logged_in() && function_exists( 'cap_ia_user_can_access' ) && cap_ia_user_can_access() )
			? admin_url( 'admin.php?page=' . CAP_IA_MENU_SLUG . '&tab=certificados' )
			: home_url( '/mi-cuenta/' );
		$back_lbl  = ( is_user_logged_in() && function_exists( 'cap_ia_user_can_access' ) && cap_ia_user_can_access() )
			? 'Volver al Panel'
			: 'Ir a Mi Cuenta';

		if ( ! is_array( $cert ) ) {
			self::render_not_found( $code, $back_url );
			return;
		}

		$is_valid = ( 'valid' === $cert['status'] );
		$grade    = (float) $cert['grade'];

		if ( $grade >= 95 ) {
			$distinction = 'EXCELENCIA ACADÉMICA';
		} elseif ( $grade >= 85 ) {
			$distinction = 'DISTINCIÓN SOBRESALIENTE';
		} else {
			$distinction = 'APROBADO';
		}

		$doc_title = sprintf(
			'Certificado %s — %s | %s',
			$cert['code'],
			$cert['student_name'],
			$site_name
		);
		$logo_url  = CAP_IA_PLUGIN_URL . 'assets/img/logo-capacitamente.png';
		$qr_js_url = CAP_IA_PLUGIN_URL . 'assets/js/qrcode.min.js?ver=' . rawurlencode( CAP_IA_VERSION );
		?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title><?php echo esc_html( $doc_title ); ?></title>
	<link rel="preconnect" href="https://fonts.googleapis.com">
	<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
	<link href="https://fonts.googleapis.com/css2?family=Cinzel:wght@600;700;800&family=Inter:wght@400;500;600;700;800&family=Playfair+Display:ital,wght@0,600;0,700;1,500;1,700&display=swap" rel="stylesheet">
	<style>
		:root {
			--navy: #0b2249;
			--navy-mid: #163a74;
			--azure: #1d75e8;
			--cyan: #0ea5e9;
			--gold: #c89f46;
			--gold-light: #e7cb83;
			--gold-dark: #8f6b1e;
			--ink: #1e293b;
			--muted: #5a6a82;
		}

		* {
			box-sizing: border-box;
		}

		html, body {
			margin: 0;
			padding: 0;
			font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
			-webkit-print-color-adjust: exact !important;
			print-color-adjust: exact !important;
		}

		body {
			min-height: 100vh;
			background: radial-gradient(circle at 18% 15%, #1d4ed8 0%, #172554 45%, #0b132b 100%);
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: center;
			padding: 28px 18px 40px;
			gap: 20px;
		}

		/* Top verification pill above diploma */
		.cert-verify-banner {
			width: 100%;
			max-width: 1060px;
			display: flex;
			align-items: center;
			justify-content: space-between;
			gap: 12px;
			flex-wrap: wrap;
			background: rgba(255, 255, 255, 0.1);
			border: 1px solid rgba(255, 255, 255, 0.18);
			backdrop-filter: blur(10px);
			border-radius: 14px;
			padding: 11px 18px;
			color: #f8fafc;
			font-size: 13px;
		}

		.cert-verify-left {
			display: flex;
			align-items: center;
			gap: 10px;
		}

		.cert-status-chip {
			display: inline-flex;
			align-items: center;
			gap: 6px;
			padding: 4px 11px;
			border-radius: 999px;
			font-size: 11.5px;
			font-weight: 700;
			letter-spacing: 0.04em;
			text-transform: uppercase;
		}

		.cert-status-chip.is-valid {
			background: #10b981;
			color: #ffffff;
		}

		.cert-status-chip.is-revoked {
			background: #ef4444;
			color: #ffffff;
		}

		/* Landscape A4 Diploma Sheet (1060 x 749 exact A4 ratio 1.4142:1) */
		.cert-stage {
			width: 100%;
			max-width: 1060px;
		}

		.cert-sheet {
			position: relative;
			width: 100%;
			aspect-ratio: 297 / 210;
			min-height: 680px;
			background: linear-gradient(155deg, #ffffff 0%, #fcfdff 58%, #f3f7fe 100%);
			border-radius: 6px;
			box-shadow: 0 32px 70px rgba(3, 7, 18, 0.48), 0 0 0 1px rgba(255, 255, 255, 0.15);
			overflow: hidden;
			padding: 24px;
			display: flex;
		}

		/* Watermark Layer */
		.cert-watermark-layer {
			position: absolute;
			inset: 0;
			pointer-events: none;
			z-index: 0;
			overflow: hidden;
		}

		.cert-watermark-layer svg {
			width: 100%;
			height: 100%;
			display: block;
		}

		.cert-watermark-logo {
			position: absolute;
			top: 50%;
			left: 50%;
			transform: translate(-50%, -50%);
			width: 310px;
			height: auto;
			opacity: 0.085;
			filter: saturate(0.75);
			pointer-events: none;
			user-select: none;
		}

		.cert-header-logo {
			width: 48px;
			height: 48px;
			object-fit: contain;
			display: block;
			filter: drop-shadow(0 2px 5px rgba(11, 34, 73, 0.14));
		}

		.cert-seal-wrap {
			position: relative;
			width: 78px;
			height: 84px;
			display: inline-flex;
			align-items: center;
			justify-content: center;
		}

		.cert-seal-logo {
			position: absolute;
			top: 17px;
			left: 50%;
			transform: translateX(-50%);
			width: 32px;
			height: 32px;
			object-fit: contain;
			pointer-events: none;
		}

		/* Decorative Architectural Wave Accents */
		.cert-accent-tr {
			position: absolute;
			top: 0;
			right: 0;
			width: 260px;
			height: 200px;
			pointer-events: none;
			z-index: 1;
		}

		.cert-accent-bl {
			position: absolute;
			bottom: 0;
			left: 0;
			width: 260px;
			height: 200px;
			pointer-events: none;
			z-index: 1;
		}

		/* Double Prestige Frame */
		.cert-frame-outer {
			position: relative;
			z-index: 2;
			flex: 1;
			border: 3.5px solid var(--navy);
			padding: 8px;
			display: flex;
		}

		.cert-frame-inner {
			position: relative;
			flex: 1;
			border: 1.5px solid var(--gold);
			padding: 26px 46px 24px;
			display: flex;
			flex-direction: column;
			justify-content: space-between;
			text-align: center;
		}

		/* Corner Ornaments */
		.cert-corner {
			position: absolute;
			width: 34px;
			height: 34px;
			pointer-events: none;
		}

		.cert-corner.tl { top: 6px; left: 6px; }
		.cert-corner.tr { top: 6px; right: 6px; transform: scaleX(-1); }
		.cert-corner.bl { bottom: 6px; left: 6px; transform: scaleY(-1); }
		.cert-corner.br { bottom: 6px; right: 6px; transform: scale(-1, -1); }

		/* Institutional Header */
		.cert-header {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 6px;
		}

		.cert-brand-row {
			display: inline-flex;
			align-items: center;
			gap: 11px;
		}

		.cert-brand-text {
			text-align: left;
			line-height: 1.15;
		}

		.cert-brand-org {
			font-family: 'Cinzel', Georgia, serif;
			font-size: 13.5px;
			font-weight: 800;
			letter-spacing: 0.16em;
			color: var(--navy);
			text-transform: uppercase;
		}

		.cert-brand-sub {
			font-size: 9.5px;
			font-weight: 600;
			letter-spacing: 0.2em;
			color: var(--gold-dark);
			text-transform: uppercase;
			margin-top: 2px;
		}

		.cert-title-block {
			margin-top: 6px;
		}

		.cert-main-title {
			font-family: 'Cinzel', Georgia, serif;
			font-size: 38px;
			font-weight: 800;
			letter-spacing: 0.2em;
			color: var(--navy);
			margin: 0;
			line-height: 1.08;
		}

		.cert-subtitle {
			font-family: 'Playfair Display', Georgia, serif;
			font-style: italic;
			font-size: 16.5px;
			font-weight: 500;
			color: var(--gold-dark);
			margin: 4px 0 0;
		}

		.cert-gold-rule {
			width: 170px;
			height: 2px;
			margin: 10px auto 0;
			background: linear-gradient(90deg, transparent 0%, var(--gold) 25%, var(--navy) 50%, var(--gold) 75%, transparent 100%);
		}

		/* Recipient Section */
		.cert-recipient-section {
			margin: 8px 0;
		}

		.cert-kicker {
			font-size: 10.5px;
			font-weight: 700;
			letter-spacing: 0.24em;
			text-transform: uppercase;
			color: var(--muted);
			margin: 0 0 6px;
		}

		.cert-recipient-band {
			position: relative;
			padding: 8px 24px 10px;
			margin: 0 auto;
			max-width: 780px;
			background: linear-gradient(90deg, transparent 0%, rgba(29, 117, 232, 0.055) 20%, rgba(200, 159, 70, 0.08) 50%, rgba(29, 117, 232, 0.055) 80%, transparent 100%);
		}

		.cert-recipient-name {
			font-family: 'Playfair Display', Georgia, serif;
			font-style: italic;
			font-weight: 700;
			font-size: 40px;
			color: var(--navy);
			margin: 0;
			line-height: 1.15;
		}

		.cert-recipient-line {
			width: 340px;
			max-width: 80%;
			height: 1.5px;
			margin: 8px auto 0;
			background: linear-gradient(90deg, transparent 0%, var(--gold) 20%, var(--gold-dark) 50%, var(--gold) 80%, transparent 100%);
		}

		.cert-recognition {
			font-size: 13.5px;
			color: #334155;
			margin: 10px auto 10px;
			max-width: 680px;
			line-height: 1.45;
		}

		.cert-course-box {
			display: inline-block;
			max-width: 840px;
			padding: 11px 28px;
			background: linear-gradient(180deg, #ffffff 0%, #f5f9ff 100%);
			border: 1px solid #cddcf5;
			border-left: 4px solid var(--azure);
			border-right: 4px solid var(--gold);
			border-radius: 10px;
			box-shadow: 0 6px 20px rgba(11, 34, 73, 0.06);
		}

		.cert-course-title {
			font-family: 'Playfair Display', Georgia, serif;
			font-size: 21px;
			font-weight: 700;
			color: var(--navy-mid);
			margin: 0;
			line-height: 1.25;
		}

		/* Credentials Strip */
		.cert-meta-strip {
			display: grid;
			grid-template-columns: 1fr 1fr 1.2fr;
			align-items: center;
			gap: 14px;
			margin: 12px auto 8px;
			padding: 11px 18px;
			width: 100%;
			max-width: 840px;
			border-top: 1px solid rgba(200, 159, 70, 0.35);
			border-bottom: 1px solid rgba(200, 159, 70, 0.35);
			background: rgba(255, 255, 255, 0.72);
		}

		.cert-meta-col {
			padding: 0 10px;
		}

		.cert-meta-col + .cert-meta-col {
			border-left: 1px solid #dbe4f2;
		}

		.cert-meta-label {
			font-size: 9.5px;
			font-weight: 700;
			letter-spacing: 0.14em;
			text-transform: uppercase;
			color: var(--muted);
			margin-bottom: 3px;
		}

		.cert-meta-val {
			font-size: 13.5px;
			font-weight: 700;
			color: var(--navy);
		}

		.cert-grade-row {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			gap: 8px;
			flex-wrap: wrap;
		}

		.cert-grade-pill {
			font-size: 14px;
			font-weight: 800;
			color: var(--navy);
			border: 1.5px solid var(--navy);
			padding: 2px 10px;
			border-radius: 999px;
			background: #ffffff;
		}

		.cert-distinction-pill {
			font-size: 9.5px;
			font-weight: 800;
			letter-spacing: 0.08em;
			color: #ffffff;
			background: linear-gradient(135deg, var(--navy) 0%, var(--azure) 100%);
			padding: 4px 10px;
			border-radius: 999px;
		}

		/* Signatures, Seal & QR Footer (5-track grid keeps center seal 100% geometrically centered) */
		.cert-footer {
			display: grid;
			grid-template-columns: 92px 1fr auto 1fr 92px;
			align-items: end;
			gap: 14px;
			margin-top: 6px;
		}

		.cert-footer-spacer {
			width: 92px;
		}

		.cert-sig-block {
			display: flex;
			flex-direction: column;
			align-items: center;
		}

		.cert-sig-svg {
			height: 36px;
			width: 144px;
			margin-bottom: -4px;
		}

		.cert-sig-line {
			width: 185px;
			max-width: 100%;
			height: 1.2px;
			background: var(--navy);
			margin-bottom: 6px;
		}

		.cert-sig-name {
			font-size: 12.5px;
			font-weight: 700;
			color: var(--navy);
		}

		.cert-sig-role {
			font-size: 10.5px;
			font-style: italic;
			color: var(--muted);
			margin-top: 1px;
		}

		.cert-seal-center {
			display: flex;
			flex-direction: column;
			align-items: center;
			gap: 4px;
		}

		.cert-seal-date {
			font-size: 10.5px;
			font-weight: 600;
			color: var(--muted);
		}

		.cert-code-box {
			font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
			font-size: 10px;
			font-weight: 700;
			letter-spacing: 0.06em;
			color: var(--navy);
			background: #f1f5fb;
			border: 1px dashed #9fb3d4;
			padding: 3px 10px;
			border-radius: 5px;
		}

		/* Verification QR Card */
		.cert-qr-card {
			display: flex;
			flex-direction: column;
			align-items: center;
			justify-content: center;
			padding: 6px 6px 5px;
			background: #ffffff;
			border: 1px solid rgba(200, 159, 70, 0.55);
			border-radius: 8px;
			box-shadow: 0 4px 12px rgba(11, 34, 73, 0.08);
		}

		.cert-qr-box {
			width: 68px;
			height: 68px;
			display: flex;
			align-items: center;
			justify-content: center;
			background: #ffffff;
		}

		.cert-qr-box svg {
			width: 68px;
			height: 68px;
			display: block;
		}

		.cert-qr-label {
			font-size: 7.5px;
			font-weight: 800;
			letter-spacing: 0.1em;
			text-transform: uppercase;
			color: var(--navy);
			margin-top: 4px;
			white-space: nowrap;
		}

		/* Revoked Watermark Stamp */
		.cert-revoked-stamp {
			position: absolute;
			inset: 0;
			z-index: 9;
			display: flex;
			align-items: center;
			justify-content: center;
			pointer-events: none;
		}

		.cert-revoked-stamp span {
			font-family: 'Cinzel', sans-serif;
			font-size: 46px;
			font-weight: 800;
			letter-spacing: 0.14em;
			color: rgba(220, 38, 38, 0.24);
			border: 6px solid rgba(220, 38, 38, 0.28);
			padding: 12px 34px;
			border-radius: 12px;
			transform: rotate(-18deg);
			text-transform: uppercase;
		}

		/* Floating Action Bar */
		.cert-actions-bar {
			display: flex;
			align-items: center;
			justify-content: center;
			gap: 12px;
			flex-wrap: wrap;
			background: rgba(255, 255, 255, 0.96);
			border: 1px solid rgba(255, 255, 255, 0.4);
			border-radius: 14px;
			padding: 12px 20px;
			box-shadow: 0 18px 40px rgba(3, 7, 18, 0.28);
		}

		.cert-btn {
			display: inline-flex;
			align-items: center;
			gap: 8px;
			height: 40px;
			padding: 0 18px;
			border-radius: 9px;
			font-size: 13.5px;
			font-weight: 700;
			text-decoration: none;
			cursor: pointer;
			border: 1px solid transparent;
			transition: transform 0.14s ease, box-shadow 0.14s ease, filter 0.14s ease;
		}

		.cert-btn:hover {
			transform: translateY(-1px);
			filter: brightness(1.04);
		}

		.cert-btn-pdf {
			background: linear-gradient(135deg, #059669 0%, #10b981 100%);
			color: #ffffff;
			box-shadow: 0 6px 16px rgba(16, 185, 129, 0.32);
		}

		.cert-btn-print {
			background: linear-gradient(135deg, #4f46e5 0%, #6366f1 100%);
			color: #ffffff;
			box-shadow: 0 6px 16px rgba(99, 102, 241, 0.32);
		}

		.cert-btn-copy {
			background: #f8fafc;
			color: #1e293b;
			border-color: #cbd5e1;
		}

		.cert-btn-back {
			background: #ffffff;
			color: #4f46e5;
			border-color: #c7d2fe;
		}

		@media (max-width: 900px) {
			.cert-sheet {
				aspect-ratio: auto;
				min-height: auto;
				padding: 12px;
			}
			.cert-frame-inner {
				padding: 22px 18px;
			}
			.cert-main-title { font-size: 26px; }
			.cert-recipient-name { font-size: 28px; }
			.cert-course-title { font-size: 17px; }
			.cert-meta-strip { grid-template-columns: 1fr; }
			.cert-meta-col + .cert-meta-col { border-left: none; border-top: 1px solid #dbe4f2; padding-top: 8px; }
			.cert-footer { grid-template-columns: 1fr; gap: 18px; justify-items: center; }
			.cert-footer-spacer { display: none; }
		}

		@page {
			size: A4 landscape;
			margin: 0;
		}

		@media print {
			html, body {
				width: 297mm;
				height: 210mm;
				background: #ffffff !important;
				padding: 0 !important;
				margin: 0 !important;
				display: block !important;
				overflow: hidden !important;
			}
			.cert-verify-banner,
			.cert-actions-bar {
				display: none !important;
			}
			.cert-stage {
				max-width: none !important;
				width: 297mm !important;
				height: 210mm !important;
			}
			.cert-sheet {
				width: 297mm !important;
				height: 210mm !important;
				min-height: 0 !important;
				border-radius: 0 !important;
				box-shadow: none !important;
				padding: 8mm !important;
			}
		}
	</style>
</head>
<body>

	<div class="cert-verify-banner">
		<div class="cert-verify-left">
			<span class="cert-status-chip <?php echo $is_valid ? 'is-valid' : 'is-revoked'; ?>">
				<?php echo $is_valid ? '✓ Certificado Válido' : '✕ Certificado Anulado'; ?>
			</span>
			<span>
				Verificación oficial de <strong><?php echo esc_html( $site_name ); ?></strong> · Código: <strong><?php echo esc_html( $cert['code'] ); ?></strong>
			</span>
		</div>
		<span>Emitido el <?php echo esc_html( $cert['issued_long'] ); ?></span>
	</div>

	<div class="cert-stage">
		<div class="cert-sheet" id="cap-certificate-sheet">

			<!-- Multi-Layer Institutional Watermark Background (Diagonal micro-text + Guilloché Rings + Official Logo) -->
			<div class="cert-watermark-layer" aria-hidden="true">
				<svg viewBox="0 0 1120 790" preserveAspectRatio="xMidYMid slice" xmlns="http://www.w3.org/2000/svg">
					<defs>
						<pattern id="capWmPattern" width="320" height="150" patternUnits="userSpaceOnUse" patternTransform="rotate(-24)">
							<text x="12" y="42" font-family="Cinzel, Georgia, serif" font-size="13" font-weight="700" letter-spacing="4" fill="#0b2249" fill-opacity="0.036">FUNDACIÓN CAPACITAMENTE</text>
							<text x="58" y="108" font-family="Inter, sans-serif" font-size="10" font-weight="700" letter-spacing="5" fill="#1d75e8" fill-opacity="0.032">CERTIFICADO OFICIAL · ECUADOR</text>
						</pattern>
						<radialGradient id="capCenterGlow" cx="50%" cy="50%" r="50%">
							<stop offset="0%" stop-color="#0ea5e9" stop-opacity="0.08"/>
							<stop offset="55%" stop-color="#c89f46" stop-opacity="0.035"/>
							<stop offset="100%" stop-color="#ffffff" stop-opacity="0"/>
						</radialGradient>
					</defs>

					<!-- Diagonal micro-watermark pattern -->
					<rect width="1120" height="790" fill="url(#capWmPattern)"/>

					<!-- Soft radial glow -->
					<circle cx="560" cy="395" r="295" fill="url(#capCenterGlow)"/>

					<!-- Central Guilloché Security Rings -->
					<g transform="translate(560, 395)" opacity="0.065">
						<circle r="222" fill="none" stroke="#0b2249" stroke-width="2" stroke-dasharray="6 5"/>
						<circle r="204" fill="none" stroke="#c89f46" stroke-width="3.5"/>
						<circle r="190" fill="none" stroke="#0b2249" stroke-width="1.2"/>
						<circle r="154" fill="none" stroke="#1d75e8" stroke-width="1.5" stroke-dasharray="3 4"/>
						<g stroke="#0b2249" stroke-width="0.9" fill="none">
							<ellipse rx="188" ry="64" transform="rotate(0)"/>
							<ellipse rx="188" ry="64" transform="rotate(30)"/>
							<ellipse rx="188" ry="64" transform="rotate(60)"/>
							<ellipse rx="188" ry="64" transform="rotate(90)"/>
							<ellipse rx="188" ry="64" transform="rotate(120)"/>
							<ellipse rx="188" ry="64" transform="rotate(150)"/>
						</g>
					</g>
				</svg>
				<img src="<?php echo esc_url( $logo_url ); ?>" alt="" class="cert-watermark-logo">
			</div>

			<!-- Subtle Corner Architectural Waves -->
			<svg class="cert-accent-tr" viewBox="0 0 260 200" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
				<path d="M90 0 H260 V170 C215 118 168 65 90 0 Z" fill="#0b2249" fill-opacity="0.06"/>
				<path d="M145 0 H260 V115 C225 78 190 42 145 0 Z" fill="#1d75e8" fill-opacity="0.09"/>
				<path d="M122 0 L260 138" stroke="#c89f46" stroke-width="1.5" stroke-opacity="0.45"/>
			</svg>
			<svg class="cert-accent-bl" viewBox="0 0 260 200" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
				<path d="M0 30 V200 H170 C105 150 55 95 0 30 Z" fill="#0b2249" fill-opacity="0.06"/>
				<path d="M0 85 V200 H115 C75 162 40 128 0 85 Z" fill="#c89f46" fill-opacity="0.11"/>
				<path d="M0 62 L138 200" stroke="#c89f46" stroke-width="1.5" stroke-opacity="0.45"/>
			</svg>

			<?php if ( ! $is_valid ) : ?>
				<div class="cert-revoked-stamp" aria-hidden="true">
					<span>CERTIFICADO ANULADO</span>
				</div>
			<?php endif; ?>

			<!-- Outer & Inner Prestige Frames -->
			<div class="cert-frame-outer">
				<div class="cert-frame-inner">

					<!-- 4 Ornamental Gold & Navy Corners -->
					<?php foreach ( array( 'tl', 'tr', 'bl', 'br' ) as $pos ) : ?>
						<svg class="cert-corner <?php echo esc_attr( $pos ); ?>" viewBox="0 0 36 36" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
							<path d="M2 34 V2 H34" stroke="#0b2249" stroke-width="2.5"/>
							<path d="M7 28 V7 H28" stroke="#c89f46" stroke-width="1.5"/>
							<rect x="2" y="2" width="6" height="6" fill="#c89f46"/>
						</svg>
					<?php endforeach; ?>

					<!-- Top Institutional Brand & Title -->
					<header class="cert-header">
						<div class="cert-brand-row">
							<img src="<?php echo esc_url( $logo_url ); ?>" alt="Fundación Capacitamente" class="cert-header-logo">
							<div class="cert-brand-text">
								<div class="cert-brand-org">Fundación Capacitamente</div>
								<div class="cert-brand-sub">Formación Continua · Ecuador</div>
							</div>
						</div>

						<div class="cert-title-block">
							<h1 class="cert-main-title">CERTIFICADO</h1>
							<p class="cert-subtitle">de Aprobación y Logro Académico</p>
							<div class="cert-gold-rule"></div>
						</div>
					</header>

					<!-- Recipient & Course Section -->
					<section class="cert-recipient-section">
						<p class="cert-kicker">Se otorga el presente reconocimiento a</p>
						<div class="cert-recipient-band">
							<h2 class="cert-recipient-name"><?php echo esc_html( $cert['student_name'] ); ?></h2>
							<div class="cert-recipient-line"></div>
						</div>

						<p class="cert-recognition">
							Por haber cumplido con todos los requisitos académicos y aprobado satisfactoriamente el curso:
						</p>

						<div class="cert-course-box">
							<h3 class="cert-course-title"><?php echo esc_html( $cert['course_title'] ); ?></h3>
						</div>

						<div class="cert-meta-strip">
							<div class="cert-meta-col">
								<div class="cert-meta-label">Área / Categoría</div>
								<div class="cert-meta-val"><?php echo esc_html( $cert['category_name'] ? $cert['category_name'] : 'Formación Continua' ); ?></div>
							</div>
							<div class="cert-meta-col">
								<div class="cert-meta-label">Duración Certificada</div>
								<div class="cert-meta-val"><?php echo esc_html( $cert['hours_label'] ? $cert['hours_label'] : 'Formación continua' ); ?></div>
							</div>
							<div class="cert-meta-col">
								<div class="cert-meta-label">Calificación Final</div>
								<div class="cert-grade-row">
									<span class="cert-grade-pill"><?php echo esc_html( $cert['grade_label'] ); ?></span>
									<span class="cert-distinction-pill">★ <?php echo esc_html( $distinction ); ?></span>
								</div>
							</div>
						</div>
					</section>

					<!-- Executive Signatures, Official Gold Seal & Verification QR -->
					<footer class="cert-footer">
						<div class="cert-footer-spacer" aria-hidden="true"></div>

						<div class="cert-sig-block">
							<svg class="cert-sig-svg" viewBox="0 0 180 48" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
								<path d="M16 34 C32 10, 44 8, 48 28 C52 38, 66 14, 78 26 C88 35, 102 18, 118 27 C132 34, 148 22, 166 25" stroke="#163a74" stroke-width="1.8" stroke-linecap="round" fill="none"/>
							</svg>
							<div class="cert-sig-line"></div>
							<div class="cert-sig-name"><?php echo esc_html( $cert['signer_name'] ? $cert['signer_name'] : 'Dirección Académica' ); ?></div>
							<div class="cert-sig-role"><?php echo esc_html( $cert['signer_role'] ? $cert['signer_role'] : 'Fundación Capacitamente' ); ?></div>
						</div>

						<div class="cert-seal-center">
							<!-- Embossed Metallic Gold Seal with Official Logo -->
							<div class="cert-seal-wrap" aria-hidden="true">
								<svg width="78" height="84" viewBox="0 0 96 104" fill="none" xmlns="http://www.w3.org/2000/svg">
									<defs>
										<linearGradient id="sealGold" x1="12" y1="8" x2="84" y2="82" gradientUnits="userSpaceOnUse">
											<stop offset="0%" stop-color="#f5df9c"/>
											<stop offset="48%" stop-color="#c89f46"/>
											<stop offset="100%" stop-color="#8b651a"/>
										</linearGradient>
										<linearGradient id="ribbonNavy" x1="0" y1="60" x2="0" y2="104" gradientUnits="userSpaceOnUse">
											<stop offset="0%" stop-color="#163a74"/>
											<stop offset="100%" stop-color="#0b2249"/>
										</linearGradient>
									</defs>
									<!-- Ribbon Tails -->
									<polygon points="30,66 44,66 36,102 27,92 18,98" fill="url(#ribbonNavy)"/>
									<polygon points="52,66 66,66 78,98 69,92 60,102" fill="url(#ribbonNavy)"/>
									<!-- Scalloped Gold Burst -->
									<circle cx="48" cy="42" r="35" fill="url(#sealGold)"/>
									<circle cx="48" cy="42" r="31" fill="none" stroke="#fff7df" stroke-width="1.2" stroke-dasharray="3 2.5"/>
									<circle cx="48" cy="42" r="26" fill="#ffffff" stroke="#c89f46" stroke-width="1.8"/>
								</svg>
								<img src="<?php echo esc_url( $logo_url ); ?>" alt="" class="cert-seal-logo">
							</div>
							<div class="cert-seal-date">Emitido el <?php echo esc_html( $cert['issued_long'] ); ?></div>
							<div class="cert-code-box">Código: <?php echo esc_html( $cert['code'] ); ?></div>
						</div>

						<div class="cert-sig-block">
							<svg class="cert-sig-svg" viewBox="0 0 180 48" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
								<path d="M22 30 C38 14, 52 38, 68 20 C82 8, 92 34, 110 24 C126 16, 140 30, 160 22" stroke="#163a74" stroke-width="1.8" stroke-linecap="round" fill="none"/>
							</svg>
							<div class="cert-sig-line"></div>
							<div class="cert-sig-name"><?php echo esc_html( $cert['instructor_name'] ? $cert['instructor_name'] : 'Fundación Capacitamente' ); ?></div>
							<div class="cert-sig-role">Instructor / Plataforma Educativa</div>
						</div>

						<div class="cert-qr-card" title="Escanea para verificar autenticidad en fundacioncapacitamente.com">
							<div class="cert-qr-box" id="cap-cert-qr" data-verify-url="<?php echo esc_attr( $cert['public_url'] ); ?>"></div>
							<span class="cert-qr-label">Verificar QR</span>
						</div>
					</footer>

				</div>
			</div>
		</div>
	</div>

	<div class="cert-actions-bar">
		<button type="button" class="cert-btn cert-btn-pdf" id="cap-cert-download-pdf">
			<span>⬇</span> Descargar PDF
		</button>
		<button type="button" class="cert-btn cert-btn-print" id="cap-cert-print">
			<span>🖨</span> Imprimir Certificado
		</button>
		<button type="button" class="cert-btn cert-btn-copy" id="cap-cert-copy-url" data-url="<?php echo esc_attr( $cert['public_url'] ); ?>">
			<span>🔗</span> Copiar enlace de verificación
		</button>
		<a href="<?php echo esc_url( $back_url ); ?>" class="cert-btn cert-btn-back">
			<span>←</span> <?php echo esc_html( $back_lbl ); ?>
		</a>
	</div>

	<script src="<?php echo esc_url( $qr_js_url ); ?>"></script>
	<script>
		(function () {
			var qrHost = document.getElementById('cap-cert-qr');
			if (qrHost && typeof window.qrcode === 'function') {
				try {
					var verifyUrl = qrHost.getAttribute('data-verify-url') || window.location.href;
					var qr = window.qrcode(0, 'M');
					qr.addData(verifyUrl);
					qr.make();
					var svgMarkup = qr.createSvgTag({ cellSize: 3, margin: 0, scalable: true });
					svgMarkup = svgMarkup.replace(/fill="black"/gi, 'fill="#0b2249"').replace(/fill="#000000"/gi, 'fill="#0b2249"');
					qrHost.innerHTML = svgMarkup;
				} catch (e) { /* fallback silent */ }
			}

			var btnPdf = document.getElementById('cap-cert-download-pdf');
			var btnPrint = document.getElementById('cap-cert-print');
			var btnCopy = document.getElementById('cap-cert-copy-url');

			function triggerPrint() {
				window.print();
			}

			if (btnPdf) btnPdf.addEventListener('click', triggerPrint);
			if (btnPrint) btnPrint.addEventListener('click', triggerPrint);

			if (btnCopy) {
				btnCopy.addEventListener('click', function () {
					var url = btnCopy.getAttribute('data-url') || window.location.href;
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(url).then(function () {
							var orig = btnCopy.innerHTML;
							btnCopy.innerHTML = '<span>✓</span> ¡Enlace copiado!';
							setTimeout(function () { btnCopy.innerHTML = orig; }, 2200);
						});
					} else {
						window.prompt('Copia el enlace de verificación:', url);
					}
				});
			}
		})();
	</script>
</body>
</html>
		<?php
	}

	/**
	 * Render clean institutional 404 page if verification code does not exist.
	 *
	 * @param string $code     Requested code.
	 * @param string $back_url Back URL.
	 */
	private static function render_not_found( $code, $back_url ) {
		?>
<!DOCTYPE html>
<html lang="es">
<head>
	<meta charset="UTF-8">
	<meta name="viewport" content="width=device-width, initial-scale=1.0">
	<title>Verificación de Certificado | Fundación Capacitamente</title>
	<style>
		body {
			margin: 0;
			min-height: 100vh;
			font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
			background: linear-gradient(145deg, #0b2249 0%, #1e3a8a 100%);
			display: flex;
			align-items: center;
			justify-content: center;
			padding: 24px;
			color: #1e293b;
		}
		.box {
			background: #ffffff;
			border-radius: 16px;
			padding: 36px 32px;
			max-width: 480px;
			width: 100%;
			text-align: center;
			box-shadow: 0 24px 60px rgba(0, 0, 0, 0.3);
		}
		h1 { margin: 0 0 10px; font-size: 22px; color: #0b2249; }
		p { margin: 0 0 20px; font-size: 14px; color: #64748b; line-height: 1.5; }
		code { background: #f1f5f9; padding: 3px 8px; border-radius: 6px; color: #dc2626; font-weight: 700; }
		a {
			display: inline-block;
			padding: 10px 20px;
			border-radius: 9px;
			background: #4f46e5;
			color: #ffffff;
			text-decoration: none;
			font-weight: 700;
			font-size: 14px;
		}
	</style>
</head>
<body>
	<div class="box">
		<h1>Certificado no encontrado</h1>
		<p>No existe ningún certificado registrado en <strong>Fundación Capacitamente</strong> con el código <code><?php echo esc_html( $code ); ?></code>.</p>
		<a href="<?php echo esc_url( $back_url ); ?>">Volver a Fundación Capacitamente</a>
	</div>
</body>
</html>
		<?php
	}
}
