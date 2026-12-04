<?php

namespace RexTheme\WPVR\Content;

/**
 * Sanitize overlay rich text without stripping the editor's video embeds.
 */
class TextOverlayContent {

    public static function sanitize( string $html ): string {
        $allowed_html = wp_kses_allowed_html( 'post' );

        // YouTube, Vimeo and other iframe players inserted through Media or HTML.
        // Keep srcdoc and inline event handlers excluded.
        $allowed_html['iframe'] = [
            'src'                   => true,
            'width'                 => true,
            'height'                => true,
            'title'                 => true,
            'class'                 => true,
            'id'                    => true,
            'style'                 => true,
            'frameborder'           => true,
            'allow'                 => true,
            'allowfullscreen'       => true,
            'webkitallowfullscreen' => true,
            'mozallowfullscreen'    => true,
            'referrerpolicy'        => true,
            'loading'               => true,
            'sandbox'               => true,
            'name'                  => true,
        ];

        // Native video playback attributes, cross-platform inline support and styling.
        $allowed_html['video'] = [
            'src'                => true,
            'width'              => true,
            'height'             => true,
            'controls'           => true,
            'autoplay'           => true,
            'loop'               => true,
            'muted'              => true,
            'poster'             => true,
            'preload'            => true,
            'playsinline'        => true,
            'webkit-playsinline' => true,
            'class'              => true,
            'id'                 => true,
            'style'              => true,
        ];

        // Native audio playback attributes.
        $allowed_html['audio'] = [
            'src'      => true,
            'controls' => true,
            'autoplay' => true,
            'loop'     => true,
            'muted'    => true,
            'preload'  => true,
            'class'    => true,
            'id'       => true,
            'style'    => true,
        ];

        // TinyMCE uses child sources for direct video URLs and alternative formats.
        $allowed_html['source'] = [
            'src'   => true,
            'type'  => true,
            'media' => true,
        ];

        // Subtitles and caption tracks for videos.
        $allowed_html['track'] = [
            'src'     => true,
            'kind'    => true,
            'srclang' => true,
            'label'   => true,
            'default' => true,
        ];
        // Native video/audio tags, playback attributes and caption tracks use
        // the standard post allowlist above.
        return self::absolutize_editor_urls( wp_kses( $html, $allowed_html ) );
    }

    /**
     * Repair URLs that the tour editor's TinyMCE stored relative to /wp-admin/.
     *
     * Older versions of the editor let TinyMCE rewrite same-site URLs into
     * "../wp-content/..." form. Those resolve correctly inside wp-admin but
     * break on frontend pages more than one level deep. Each leading "../" in a
     * src, href or poster attribute is resolved against admin_url(), the base
     * TinyMCE used, which reproduces what the editor displayed.
     *
     * Only values that start with "../" are touched; absolute, root-relative,
     * protocol-relative, fragment, query and data/mailto values are unchanged.
     * The output is idempotent.
     */
    public static function absolutize_editor_urls( string $html ): string {
        if ( $html === '' || strpos( $html, '../' ) === false ) {
            return $html;
        }

        $parts = wp_parse_url( admin_url( '/' ) );
        if ( empty( $parts['host'] ) ) {
            return $html;
        }

        $origin = ( isset( $parts['scheme'] ) ? $parts['scheme'] : 'https' ) . '://' . $parts['host']
            . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' );
        $base_segments = array_values( array_filter(
            explode( '/', isset( $parts['path'] ) ? $parts['path'] : '/' ),
            'strlen'
        ) );

        $result = preg_replace_callback(
            '/(\s(?:src|href|poster)\s*=\s*)(["\'])((?:\.\.\/)+)([^"\']*)\2/i',
            static function ( $m ) use ( $origin, $base_segments ) {
                $segments = $base_segments;
                $levels   = (int) ( strlen( $m[3] ) / 3 );
                for ( $i = 0; $i < $levels && $segments; $i++ ) {
                    array_pop( $segments );
                }
                $path = '/' . ( $segments ? implode( '/', $segments ) . '/' : '' ) . $m[4];

                return $m[1] . $m[2] . $origin . $path . $m[2];
            },
            $html
        );

        return is_string( $result ) ? $result : $html;
    }
}
