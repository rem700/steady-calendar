<?php
/**
 * Appearance options: one schema shared by the admin screen (site-wide defaults),
 * the block inspector (per-calendar overrides) and the shortcode.
 *
 * Every option is "empty = automatic": colours come from the theme, fonts are
 * inherited. Options become CSS custom properties and modifier classes on the
 * calendar wrapper; assets/calendar.css does the rest.
 *
 * @package SteadyCalendar
 */

namespace SteadyCalendar;

defined( 'ABSPATH' ) || exit;

final class Appearance {

	/**
	 * Option schema: type, allowed values / range, CSS variable or class prefix.
	 * Empty string always means "automatic / inherit".
	 */
	public static function schema(): array {
		return array(
			// Colours (hex or a theme palette reference like "var(--wp--preset--color--primary)").
			'accent'         => array( 'type' => 'color', 'var' => '--steady-accent' ),
			'event_bg'       => array( 'type' => 'color', 'var' => '--steady-event-bg' ),
			'event_text'     => array( 'type' => 'color', 'var' => '--steady-event-text' ),
			'button_bg'      => array( 'type' => 'color', 'var' => '--steady-button-bg' ),
			'button_text'    => array( 'type' => 'color', 'var' => '--steady-button-text' ),
			'today_bg'       => array( 'type' => 'color', 'var' => '--steady-today-bg' ),
			'grid_color'     => array( 'type' => 'color', 'var' => '--steady-grid' ),
			'surface'        => array( 'type' => 'color', 'var' => '--steady-surface' ),
			'heading_color'  => array( 'type' => 'color', 'var' => '--steady-heading-color' ),

			// Typography.
			'heading_font'   => array( 'type' => 'choice', 'values' => array( 'body', 'heading' ), 'class' => 'sc-heading-font-' ),
			'title_size'     => array( 'type' => 'choice', 'values' => array( 's', 'm', 'l', 'xl' ), 'class' => 'sc-title-' ),
			'event_size'     => array( 'type' => 'choice', 'values' => array( 's', 'm', 'l' ), 'class' => 'sc-event-size-' ),
			'uppercase'      => array( 'type' => 'choice', 'values' => array( 'yes', 'no' ), 'class' => 'sc-uppercase-' ),

			// Shape & layout.
			'radius'         => array( 'type' => 'number', 'min' => 0, 'max' => 32, 'var' => '--steady-radius', 'unit' => 'px' ),
			'event_style'    => array( 'type' => 'choice', 'values' => array( 'filled', 'soft', 'outline', 'dot' ), 'class' => 'sc-event-' ),
			'button_style'   => array( 'type' => 'choice', 'values' => array( 'filled', 'outline', 'text' ), 'class' => 'sc-button-' ),
			'grid'           => array( 'type' => 'choice', 'values' => array( 'full', 'horizontal', 'none' ), 'class' => 'sc-grid-' ),
			'density'        => array( 'type' => 'choice', 'values' => array( 'compact', 'normal', 'roomy' ), 'class' => 'sc-density-' ),
			'toolbar'        => array( 'type' => 'choice', 'values' => array( 'centered', 'title-left' ), 'class' => 'sc-toolbar-' ),
			'shadow'         => array( 'type' => 'choice', 'values' => array( 'none', 'soft' ), 'class' => 'sc-shadow-' ),

			// Content.
			'today_button'   => array( 'type' => 'choice', 'values' => array( 'yes', 'no' ) ),
			'view_switcher'  => array( 'type' => 'choice', 'values' => array( 'yes', 'no' ) ),
			'weekends'       => array( 'type' => 'choice', 'values' => array( 'yes', 'no' ) ),
			'week_numbers'   => array( 'type' => 'choice', 'values' => array( 'yes', 'no' ) ),
			'month_times'    => array( 'type' => 'choice', 'values' => array( 'yes', 'no' ) ),
		);
	}

	/**
	 * Defaults used when neither the block nor the site settings say anything.
	 */
	public static function defaults(): array {
		return array(
			'heading_font'  => 'heading',
			'title_size'    => 'm',
			'event_size'    => 'm',
			'uppercase'     => 'no',
			'radius'        => 6,
			'event_style'   => 'filled',
			'button_style'  => 'filled',
			'grid'          => 'full',
			'density'       => 'normal',
			'toolbar'       => 'centered',
			'shadow'        => 'none',
			'today_button'  => 'yes',
			'view_switcher' => 'yes',
			'weekends'      => 'yes',
			'week_numbers'  => 'no',
			'month_times'   => 'yes',
		);
	}

	/**
	 * Keep only known keys with valid values; drop empties ("automatic").
	 *
	 * @param mixed $input
	 */
	public static function sanitize( $input ): array {
		$out = array();
		if ( ! is_array( $input ) ) {
			return $out;
		}
		foreach ( self::schema() as $key => $def ) {
			if ( ! isset( $input[ $key ] ) || '' === $input[ $key ] || null === $input[ $key ] ) {
				continue;
			}
			$value = $input[ $key ];
			switch ( $def['type'] ) {
				case 'color':
					$color = self::sanitize_color( (string) $value );
					if ( '' !== $color ) {
						$out[ $key ] = $color;
					}
					break;
				case 'number':
					if ( is_numeric( $value ) ) {
						$out[ $key ] = (int) max( $def['min'], min( $def['max'], (int) $value ) );
					}
					break;
				case 'choice':
					if ( in_array( (string) $value, $def['values'], true ) ) {
						$out[ $key ] = (string) $value;
					}
					break;
			}
		}
		return $out;
	}

	/**
	 * Hex colours, or references to the theme palette (so a block keeps following
	 * the theme if the palette changes later).
	 */
	public static function sanitize_color( string $value ): string {
		$value = trim( $value );
		if ( preg_match( '/^var\(--wp--preset--color--[a-z0-9-]+\)$/', $value ) ) {
			return $value;
		}
		if ( 0 === strpos( $value, 'var:preset|color|' ) ) {
			return 'var(--wp--preset--color--' . sanitize_key( substr( $value, 17 ) ) . ')';
		}
		return (string) ( sanitize_hex_color( $value ) ?? '' );
	}

	/**
	 * Merge site defaults with a block/shortcode override.
	 */
	public static function resolve( array $site, array $override ): array {
		return array_merge( self::defaults(), self::sanitize( $site ), self::sanitize( $override ) );
	}

	/**
	 * CSS custom properties for the wrapper's style attribute.
	 */
	public static function css_vars( array $resolved ): string {
		$css = array();
		foreach ( self::schema() as $key => $def ) {
			if ( empty( $def['var'] ) || ! isset( $resolved[ $key ] ) ) {
				continue;
			}
			$value = $resolved[ $key ];
			if ( 'number' === $def['type'] ) {
				$value = (int) $value . $def['unit'];
			}
			$css[] = $def['var'] . ':' . $value;
		}
		return implode( ';', $css );
	}

	/**
	 * Modifier classes, e.g. "sc-event-soft sc-density-compact".
	 */
	public static function classes( array $resolved ): string {
		$classes = array();
		foreach ( self::schema() as $key => $def ) {
			if ( ! empty( $def['class'] ) && isset( $resolved[ $key ] ) ) {
				$classes[] = $def['class'] . $resolved[ $key ];
			}
		}
		return implode( ' ', $classes );
	}

	/**
	 * Options the script needs (things FullCalendar decides, not CSS).
	 */
	public static function script_options( array $resolved ): array {
		return array(
			'todayButton'  => 'no' !== $resolved['today_button'],
			'viewSwitcher' => 'no' !== $resolved['view_switcher'],
			'weekends'     => 'no' !== $resolved['weekends'],
			'weekNumbers'  => 'yes' === $resolved['week_numbers'],
			'monthTimes'   => 'no' !== $resolved['month_times'],
			'eventStyle'   => $resolved['event_style'],
			'toolbar'      => $resolved['toolbar'],
		);
	}

	/**
	 * Site-wide custom CSS, stripped of anything that could break out of a <style> tag.
	 */
	public static function sanitize_css( string $css ): string {
		$css = wp_strip_all_tags( $css );
		$css = str_ireplace( array( '</style', '<script', 'expression(', 'javascript:', '@import' ), '', $css );
		return trim( substr( $css, 0, 20000 ) );
	}
}
