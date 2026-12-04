<?php

namespace RexTheme\WPVR\Content;

/**
 * Sanitize CSS color values for the navigation bar.
 *
 * The editor's color fields accept hex, rgb()/rgba()/hsl()/hsla() and color
 * keywords. This allowlist keeps those formats intact through save, load and
 * render, while rejecting anything that could break out of an inline style
 * (semicolons, colons, quotes, nested parentheses, url(), ...).
 */
class CssColor {

    const HEX_PATTERN      = '/^#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/i';
    const FUNCTION_PATTERN = '/^(?:rgba?|hsla?)\(\s*[0-9a-z.,%\/+\-\s]*\)$/i';
    const KEYWORD_PATTERN  = '/^[a-z]{3,20}$/i';

    /**
     * Return the value if it is an allowed CSS color, otherwise the default.
     *
     * @param mixed  $value   Raw color value.
     * @param string $default Value returned when $value is not an allowed color.
     *
     * @return string
     */
    public static function sanitize( $value, $default = '' ) {
        if ( ! is_string( $value ) ) {
            return $default;
        }

        $value = trim( $value );
        if ( $value === '' ) {
            return $default;
        }

        if ( preg_match( self::HEX_PATTERN, $value )
            || preg_match( self::FUNCTION_PATTERN, $value )
            || preg_match( self::KEYWORD_PATTERN, $value )
        ) {
            return $value;
        }

        return $default;
    }

    /**
     * True for 3- or 6-digit hex, the formats that can be combined with a
     * separate opacity value.
     *
     * @param mixed $value Color value.
     *
     * @return bool
     */
    public static function is_plain_hex( $value ) {
        return is_string( $value ) && (bool) preg_match( '/^#?(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', trim( $value ) );
    }
}
