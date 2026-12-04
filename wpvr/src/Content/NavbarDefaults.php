<?php

namespace RexTheme\WPVR\Content;

/**
 * Navigation bar defaults, read from navbar-defaults.json.
 *
 * The same JSON file is bundled into the editor (app/constants/navbar-defaults.js),
 * so the editor, the REST sanitizer and the frontend renderer share one set of
 * defaults (NB-11). The file lives under src/ because release builds ship src/
 * but not app/.
 */
final class NavbarDefaults {

    /**
     * Decoded defaults, cached for the request.
     *
     * @var array|null
     */
    private static $defaults = null;

    /**
     * All defaults. An unreadable or invalid file gives an empty array and one
     * error_log entry; every caller still applies its own sanitizer.
     *
     * @return array
     */
    public static function all() {
        if ( null !== self::$defaults ) {
            return self::$defaults;
        }

        $file = __DIR__ . '/navbar-defaults.json';
        $json = is_readable( $file ) ? file_get_contents( $file ) : false;
        $data = false !== $json ? json_decode( $json, true ) : null;

        if ( ! is_array( $data ) ) {
            error_log( 'WPVR: navbar defaults could not be read from ' . $file );
            $data = [];
        }

        self::$defaults = $data;
        return self::$defaults;
    }

    /**
     * @return array Navbar (bar) defaults.
     */
    public static function navbar() {
        return self::section( 'navbar' );
    }

    /**
     * @return array Branding defaults.
     */
    public static function branding() {
        return self::section( 'branding' );
    }

    /**
     * @return array Item defaults (without `modal`).
     */
    public static function item() {
        return self::section( 'item' );
    }

    /**
     * @return array Modal defaults.
     */
    public static function modal() {
        return self::section( 'modal' );
    }

    /**
     * A value by dot path, e.g. get( 'item.padding' ) or get( 'modal.footer.closeButtonText' ).
     *
     * @param string $path     Dot-separated path.
     * @param mixed  $fallback Returned when the path does not exist.
     *
     * @return mixed
     */
    public static function get( $path, $fallback = null ) {
        $value = self::all();
        foreach ( explode( '.', (string) $path ) as $key ) {
            if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
                return $fallback;
            }
            $value = $value[ $key ];
        }
        return $value;
    }

    /**
     * @param string $name Section name.
     *
     * @return array
     */
    /**
     * Whether a scene layer is a navigation bar (NB-15). Decided by `type`, never by
     * the layer name: released text overlays have no `type` and can be named anything.
     * Safety net: an untyped layer with an `items` array is a navbar (only navbars have items).
     *
     * @param mixed $overlay Layer array.
     *
     * @return bool
     */
    public static function is_navbar_layer( $overlay ) {
        if ( ! is_array( $overlay ) ) {
            return false;
        }
        if ( isset( $overlay['type'] ) && $overlay['type'] !== '' ) {
            return $overlay['type'] === 'navigation-bar';
        }
        return isset( $overlay['items'] ) && is_array( $overlay['items'] );
    }

    /**
     * Whether a navbar layer is the global/default navbar (NB-28). `isDefault` is
     * the only key written; `isGlobal` is read as a legacy alias for tours saved
     * by earlier builds of the navbar branch.
     *
     * @param mixed $overlay Navbar layer.
     *
     * @return bool
     */
    public static function is_default_navbar( $overlay ) {
        if ( ! is_array( $overlay ) ) {
            return false;
        }
        foreach ( [ 'isDefault', 'isGlobal' ] as $key ) {
            if ( ! empty( $overlay[ $key ] ) && $overlay[ $key ] !== 'false' ) {
                return true;
            }
        }
        return false;
    }

    /**
     * Item keys that are style, not content (UX-01b): every item default except
     * label, type, targetSceneId, url and target. Mirrors ITEM_STYLE_KEYS in
     * app/constants/navbar-defaults.js.
     *
     * @return string[]
     */
    public static function item_style_keys() {
        $item = self::section( 'item' );
        $keys = is_array( $item ) ? array_keys( $item ) : [];
        return array_values( array_diff( $keys, [ 'label', 'type', 'targetSceneId', 'url', 'target', 'groupId' ] ) ); // groupId is placement, not style (NB-31)
    }

    private static function section( $name ) {
        $all = self::all();
        return isset( $all[ $name ] ) && is_array( $all[ $name ] ) ? $all[ $name ] : [];
    }
}
