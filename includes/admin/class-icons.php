<?php
/**
 * The handful of inline icons the screens use.
 *
 * @package Sitecarry
 */

namespace Dotance\Sitecarry\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stroke icons drawn inline, so there is no icon font and no request for one. The
 * markup is fixed in this file and is still passed through wp_kses() on the way out,
 * which keeps every echo of it provably safe instead of relying on a comment.
 */
final class Icons {

	/**
	 * Shapes of the brand mark inside a 256 x 256 viewBox.
	 */
	const BRAND = '<rect width="256" height="256" rx="56" fill="#16233a"></rect><path d="M128 40C150 56 176 62 202 64V122C202 168 172 200 128 218C84 200 54 168 54 122V64C80 62 106 56 128 40Z" fill="#f0b45a"></path><path d="M128 40C150 56 176 62 202 64V122C202 168 172 200 128 218Z" fill="#e0983a"></path><path d="M128 54.4C146.5 67.8 168.3 72.9 190.2 74.6V123.3C190.2 161.9 165 188.8 128 203.9C91 188.8 65.8 161.9 65.8 123.3V74.6C87.7 72.9 109.5 67.8 128 54.4Z" fill="none" stroke="#f5d29c" stroke-width="4" stroke-linejoin="round"></path><path d="M128 88V148M104 128L128 152L152 128M98 176H158" fill="none" stroke="#16233a" stroke-width="14" stroke-linecap="round" stroke-linejoin="round"></path>';

	/**
	 * Icon name => the shapes inside a 24 x 24 viewBox.
	 */
	const SHAPES = array(
		'check'   => '<path d="M20 6 9 17l-5-5"></path>',
		'shield'  => '<path d="M12 3l8 3v6c0 4.5-3.2 8-8 9-4.8-1-8-4.5-8-9V6l8-3z"></path><path d="m9 12 2 2 4-4"></path>',
		'download' => '<path d="M12 3v12"></path><path d="m7 10 5 5 5-5"></path><path d="M5 21h14"></path>',
		'clock'   => '<circle cx="12" cy="12" r="9"></circle><path d="M12 7v5l3 2"></path>',
		'server'  => '<rect x="3" y="4" width="18" height="6" rx="2"></rect><rect x="3" y="14" width="18" height="6" rx="2"></rect><path d="M7 7h.01"></path><path d="M7 17h.01"></path>',
		'db'      => '<ellipse cx="12" cy="5" rx="8" ry="3"></ellipse><path d="M4 5v6c0 1.7 3.6 3 8 3s8-1.3 8-3V5"></path><path d="M4 11v6c0 1.7 3.6 3 8 3s8-1.3 8-3v-6"></path>',
		'cloud'   => '<path d="M7 18a4 4 0 1 1 .8-7.9A6 6 0 0 1 19.5 12 3.3 3.3 0 0 1 18 18H7z"></path>',
		'folder'  => '<path d="M3 7a2 2 0 0 1 2-2h4l2 2h8a2 2 0 0 1 2 2v8a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7z"></path>',
		'more'    => '<circle cx="5" cy="12" r="1.4" fill="currentColor"></circle><circle cx="12" cy="12" r="1.4" fill="currentColor"></circle><circle cx="19" cy="12" r="1.4" fill="currentColor"></circle>',
		'alert'   => '<path d="M12 3 2 20h20L12 3z"></path><path d="M12 10v4"></path><path d="M12 17h.01"></path>',
		'rotate'  => '<path d="M3 12a9 9 0 1 0 3-6.7L3 8"></path><path d="M3 3v5h5"></path>',
		'key'     => '<circle cx="8" cy="15" r="4"></circle><path d="m11 12 9-9"></path><path d="m17 6 3 3"></path>',
		'info'    => '<circle cx="12" cy="12" r="9"></circle><path d="M12 11v5"></path><path d="M12 8h.01"></path>',
		'lock'    => '<rect x="5" y="11" width="14" height="10" rx="2"></rect><path d="M8 11V8a4 4 0 0 1 8 0v3"></path>',
		'globe'   => '<circle cx="12" cy="12" r="9"></circle><path d="M3 12h18"></path><path d="M12 3a14 14 0 0 1 0 18"></path><path d="M12 3a14 14 0 0 0 0 18"></path>',
		'zap'     => '<path d="M13 2 4 14h7l-1 8 9-12h-7l1-8z"></path>',
		'send'    => '<path d="M22 2 11 13"></path><path d="M22 2l-7 20-4-9-9-4 20-7z"></path>',
		'archive' => '<rect x="3" y="4" width="18" height="4" rx="1"></rect><path d="M5 8v11a1 1 0 0 0 1 1h12a1 1 0 0 0 1-1V8"></path><path d="M10 12h4"></path>',
		'plus'    => '<path d="M12 5v14"></path><path d="M5 12h14"></path>',
		'link'    => '<path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"></path><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"></path>',
		'upload'  => '<path d="M12 15V3"></path><path d="m7 8 5-5 5 5"></path><path d="M5 21h14"></path>',
		'file'    => '<path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5z"></path><path d="M14 3v5h5"></path>',
		'user'    => '<circle cx="12" cy="8" r="4"></circle><path d="M4 21a8 8 0 0 1 16 0"></path>',
		'logout'  => '<path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"></path><path d="m16 17 5-5-5-5"></path><path d="M21 12H9"></path>',
		'arrow'   => '<path d="M5 12h14"></path><path d="m13 6 6 6-6 6"></path>',
		'star'    => '<path d="m12 3 2.7 5.6 6.1.9-4.4 4.3 1 6.1L12 17l-5.4 2.9 1-6.1L3.2 9.5l6.1-.9L12 3z"></path>',
	);

	/**
	 * @param string $name   Icon name.
	 * @param int    $size   Width and height in pixels.
	 * @param float  $stroke Line weight.
	 * @return string The svg element.
	 */
	public static function get( $name, $size = 16, $stroke = 2 ) {
		$shapes = isset( self::SHAPES[ $name ] ) ? self::SHAPES[ $name ] : '';

		return sprintf(
			'<svg width="%1$d" height="%1$d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="%2$s" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%3$s</svg>',
			(int) $size,
			(string) (float) $stroke,
			$shapes
		);
	}

	/**
	 * The Sitecarry mark: navy tile, amber shield, download arrow. Fixed colours, so it
	 * looks the same on every screen.
	 *
	 * @param int $size Width and height in pixels.
	 * @return void
	 */
	public static function brand( $size = 30 ) {
		echo wp_kses(
			sprintf(
				'<svg width="%1$d" height="%1$d" viewBox="0 0 256 256" aria-hidden="true" focusable="false">%2$s</svg>',
				(int) $size,
				self::BRAND
			),
			self::allowed()
		);
	}

	/**
	 * Prints an icon.
	 *
	 * @param string $name   Icon name.
	 * @param int    $size   Width and height in pixels.
	 * @param float  $stroke Line weight.
	 * @return void
	 */
	public static function render( $name, $size = 16, $stroke = 2 ) {
		echo wp_kses( self::get( $name, $size, $stroke ), self::allowed() );
	}

	/**
	 * What wp_kses() may keep: the svg shapes above and nothing else.
	 *
	 * @return array
	 */
	private static function allowed() {
		$common = array(
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
		);

		return array(
			'svg'     => array_merge(
				$common,
				array(
					'width'       => true,
					'height'      => true,
					'viewbox'     => true,
					'aria-hidden' => true,
					'focusable'   => true,
				)
			),
			'path'    => array_merge( $common, array( 'd' => true ) ),
			'circle'  => array_merge(
				$common,
				array(
					'cx' => true,
					'cy' => true,
					'r'  => true,
				)
			),
			'ellipse' => array_merge(
				$common,
				array(
					'cx' => true,
					'cy' => true,
					'rx' => true,
					'ry' => true,
				)
			),
			'rect'    => array_merge(
				$common,
				array(
					'x'      => true,
					'y'      => true,
					'width'  => true,
					'height' => true,
					'rx'     => true,
				)
			),
		);
	}
}
