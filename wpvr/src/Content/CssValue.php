<?php

namespace RexTheme\WPVR\Content;

/**
 * Validate free-text navigation bar values that end up in inline styles (NB-23).
 *
 * sanitize_text_field() and esc_attr() keep ";", ":" and "(", so a stored value
 * like "100px;background:url(...)" would add declarations to the frontend's
 * style attribute. These allowlists keep the formats the editor produces and
 * return the default for anything else. Used on save (TourTransformer) and on
 * render (NavigationBarRenderer, which reads meta directly).
 */
class CssValue {

    const LENGTH_PATTERN      = '/^(?:auto|\d+(?:\.\d+)?(?:px|%|em|rem|vw|vh)?)$/i';
    const PERCENT_PATTERN     = '/^\d+(?:\.\d+)?%$/';
    const FONT_FAMILY_PATTERN = '/^[A-Za-z0-9 ,\'"-]{1,100}$/';

    /**
     * A width or height: "auto", or a number with an optional unit.
     *
     * @param mixed  $value   Raw value.
     * @param string $default Returned when $value isn't allowed.
     *
     * @return string Trimmed value or $default.
     */
    public static function length( $value, $default = 'auto' ) {
        if ( ! is_scalar( $value ) ) {
            return $default;
        }
        $value = trim( (string) $value );
        return preg_match( self::LENGTH_PATTERN, $value ) ? $value : $default;
    }

    /**
     * A percentage. A bare number gets "%"; empty values and px values (the old
     * 560px modal width) give the default.
     *
     * @param mixed  $value   Raw value.
     * @param string $default Returned when $value isn't allowed.
     *
     * @return string
     */
    public static function percent( $value, $default ) {
        if ( ! is_scalar( $value ) ) {
            return $default;
        }
        $value = trim( (string) $value );
        // empty() like the renderer always did: '' and '0' give the default (NB-10 parity).
        if ( empty( $value ) || strpos( $value, 'px' ) !== false ) {
            return $default;
        }
        if ( preg_match( self::PERCENT_PATTERN, $value ) ) {
            return $value;
        }
        if ( is_numeric( $value ) && (float) $value >= 0 ) {
            return $value . '%';
        }
        return $default;
    }

    /**
     * A font-family stack: letters, digits, spaces, commas, quotes and hyphens.
     *
     * @param mixed  $value   Raw value.
     * @param string $default Returned when $value isn't allowed.
     *
     * @return string Trimmed value or $default.
     */
    public static function font_family( $value, $default = 'inherit' ) {
        if ( ! is_scalar( $value ) ) {
            return $default;
        }
        $value = trim( (string) $value );
        return preg_match( self::FONT_FAMILY_PATTERN, $value ) ? $value : $default;
    }
}
