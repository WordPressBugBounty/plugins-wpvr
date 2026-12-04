<?php

namespace RexTheme\WPVR\Frontend;

use RexTheme\WPVR\Content\CssColor;
use RexTheme\WPVR\Content\CssValue;
use RexTheme\WPVR\Content\NavbarDefaults;
use RexTheme\WPVR\Content\NavbarGroups;
use RexTheme\WPVR\Content\TextOverlayContent;

/**
 * NavigationBarRenderer
 *
 * Handles frontend rendering of navigation bar layers on virtual tours,
 * supporting top and left sticky orientations, text/image branding,
 * individual menu item styling (scenes & external links), glassmorphic
 * backdrop filters, and seamless Pannellum scene synchronization.
 *
 * @package RexTheme\WPVR\Frontend
 * @since   9.3.2
 */
class NavigationBarRenderer {

    /**
     * Scene ids of the tour being rendered, as keys (NB-27). Null outside a render
     * pass, in which case scene items are not checked.
     *
     * @var array<string, bool>|null
     */
    protected static $scene_ids = null;

    /**
     * Register filter hook for tour layout HTML.
     *
     * @return void
     */
    public static function init() {
        if ( ! has_filter( 'wpvr_generate_tour_layout_html', [ __CLASS__, 'render' ] ) ) {
            add_filter( 'wpvr_generate_tour_layout_html', [ __CLASS__, 'render' ], 26, 3 );
        }
    }

    /**
     * Convert HEX color and opacity percentage to RGBA CSS string.
     *
     * @param string    $hex             Hex color code (e.g. #281E19 or 281E19).
     * @param float|int $opacity_percent Opacity percentage (0 to 100).
     *
     * @return string CSS rgba(...) color string.
     */
    public static function hex_to_rgba( $hex, $opacity_percent = 75 ) {
        // Only plain 3/6-digit hex takes the separate opacity. Any other valid
        // CSS color (rgba, hsl, 8-digit hex, transparent, ...) is used as-is.
        if ( ! CssColor::is_plain_hex( $hex ) ) {
            $css_color = CssColor::sanitize( $hex, '' );
            if ( $css_color !== '' ) {
                return $css_color;
            }
        }

        $hex = ltrim( (string) $hex, '#' );
        if ( strlen( $hex ) === 3 ) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        if ( strlen( $hex ) !== 6 ) {
            $hex = '281E19';
        }

        $r = hexdec( substr( $hex, 0, 2 ) );
        $g = hexdec( substr( $hex, 2, 2 ) );
        $b = hexdec( substr( $hex, 4, 2 ) );
        $a = round( max( 0, min( 1, (float) $opacity_percent / 100 ) ), 2 );

        return "rgba({$r}, {$g}, {$b}, {$a})";
    }

    /**
     * Safely parse a specific side (top, right, bottom, left, etc.) from an array or numeric value.
     *
     * @param mixed  $val      Array of sides or numeric value.
     * @param string $side     Key name (e.g. 'top', 'topLeft').
     * @param int    $fallback Fallback value if missing.
     *
     * @return int Parsed non-negative integer.
     */
    public static function parse_side( $val, string $side, int $fallback = 0 ): int {
        if ( is_array( $val ) ) {
            if ( isset( $val[ $side ] ) && is_numeric( $val[ $side ] ) ) {
                return max( 0, (int) $val[ $side ] );
            }
            return $fallback;
        }
        if ( is_numeric( $val ) ) {
            return max( 0, (int) $val );
        }
        return $fallback;
    }

    /**
     * Filter callback to inject navigation bars into tour HTML.
     *
     * @param string $html     Generated tour HTML.
     * @param array  $postdata Saved tour settings.
     * @param int    $id       Tour post ID.
     *
     * @return string Modified HTML.
     */
    public static function render( $html, $postdata, $id ) {
        if ( preg_match( '/id=[\'"](pano' . absint( $id ) . '(?:_\d+)?)[\'"]/', $html, $m ) ) {
            $pano_id = $m[1];
        } else {
            $pano_id = 'pano' . absint( $id );
        }

        $scenes = TextOverlayRenderer::extract_scenes( $postdata, $id );
        if ( empty( $scenes ) ) {
            return $html;
        }

        $navbars_by_scene = self::get_valid_navbars_by_scene( $scenes );
        if ( empty( $navbars_by_scene ) ) {
            return $html;
        }

        $default_scene_id = TextOverlayRenderer::get_default_scene_id( $scenes, $postdata );

        // Scene items whose target is empty or not a scene of this tour are not rendered (NB-27).
        self::$scene_ids = [];
        foreach ( $scenes as $scene ) {
            $sid = is_array( $scene ) ? (string) ( $scene['scene-id'] ?? $scene['id'] ?? '' ) : '';
            if ( $sid !== '' ) {
                self::$scene_ids[ $sid ] = true;
            }
        }

        $markup_html = self::render_markup( $navbars_by_scene, $pano_id, $default_scene_id );
        $style_html  = self::render_styles( $pano_id );
        $script_html = self::render_script( $pano_id, $default_scene_id, array_keys( self::$scene_ids ) );
        self::$scene_ids = null;

        $wrapper_html = '<div id="wpvr-navbars-' . esc_attr( $pano_id ) . '" class="wpvr-frontend-navbars" data-pano-id="' . esc_attr( $pano_id ) . '">'
            . $markup_html
            . '</div>';

        $pattern = '/(<div\s+id=[\'"]' . preg_quote( $pano_id, '/' ) . '[\'"][^>]*>)/i';
        if ( preg_match( $pattern, $html ) ) {
            $html = preg_replace( $pattern, '$1' . $wrapper_html, $html, 1 );
        } else {
            $html .= $wrapper_html;
        }

        $html .= $style_html . "\n" . $script_html;

        return $html;
    }

    /**
     * Extract valid enabled navigation bar layers grouped by scene ID.
     *
     * @param array $scenes List of scenes.
     *
     * @return array<string, array> Grouped navbars by scene ID.
     */
    public static function get_valid_navbars_by_scene( array $scenes ): array {
        $navbars_by_scene    = [];
        $explicitly_disabled = [];
        $default_navbar      = null;

        foreach ( $scenes as $scene ) {
            $scene_id = (string) ( $scene['scene-id'] ?? $scene['id'] ?? '' );
            if ( $scene_id === '' ) {
                continue;
            }

            $raw_overlays = $scene['text-overlays'] ?? $scene['textOverlays'] ?? [];
            if ( is_string( $raw_overlays ) ) {
                $raw_overlays = json_decode( $raw_overlays, true ) ?: [];
            }
            if ( ! is_array( $raw_overlays ) ) {
                continue;
            }

            foreach ( $raw_overlays as $overlay ) {
                if ( ! is_array( $overlay ) ) {
                    continue;
                }

                $is_nav = NavbarDefaults::is_navbar_layer( $overlay ); // by type, not name (NB-15)

                if ( ! $is_nav ) {
                    continue;
                }

                $is_enabled = ! isset( $overlay['enabled'] ) || ! empty( $overlay['enabled'] );
                if ( ! $is_enabled || $overlay['enabled'] === 'false' || $overlay['enabled'] === false ) {
                    $explicitly_disabled[ $scene_id ] = true;
                    continue;
                }

                $is_default = NavbarDefaults::is_default_navbar( $overlay ); // NB-28

                // The global/default navbar is applied per-scene below, not as a scene-owned navbar,
                // so it should not register the owning scene as "having its own navigation".
                if ( $is_default ) {
                    if ( ! $default_navbar ) {
                        $default_navbar = $overlay;
                    }
                    continue;
                }

                $navbars_by_scene[ $scene_id ][] = $overlay;
            }
        }

        // If a default navigation bar is active, apply it across all scenes on the front-end,
        // except scenes explicitly disabled or scenes that already have their own navigation bar.
        if ( $default_navbar ) {
            $resolved_navbars = [];
            foreach ( $scenes as $scene ) {
                $scene_id = (string) ( $scene['scene-id'] ?? $scene['id'] ?? '' );
                if ( $scene_id === '' || ! empty( $explicitly_disabled[ $scene_id ] ) ) {
                    continue;
                }

                // Scene has its own navigation bar: keep it instead of the global one.
                if ( ! empty( $navbars_by_scene[ $scene_id ] ) ) {
                    $resolved_navbars[ $scene_id ] = $navbars_by_scene[ $scene_id ];
                    continue;
                }

                $cloned_default       = $default_navbar;
                $cloned_default['id'] = 'navbar_' . $scene_id . '_default';
                // In-memory only: render_markup prints the global navbar's popups once,
                // shared by every clone (NB-14).
                $cloned_default['_wpvrGlobalClone'] = true;
                $resolved_navbars[ $scene_id ][] = $cloned_default;
            }
            return $resolved_navbars;
        }

        return $navbars_by_scene;
    }

    /**
     * Render HTML markup for navbars across all scenes.
     *
     * @param array  $navbars_by_scene Navbars grouped by scene ID.
     * @param string $pano_id          Panorama container DOM ID.
     * @param string $default_scene_id Default scene ID.
     *
     * @return string Generated HTML.
     */
    protected static function render_markup( array $navbars_by_scene, string $pano_id, string $default_scene_id ): string {
        $html = '';

        // Items of the global navbar: its popups are printed once, after all navbars (NB-14).
        $global_items = null;

        foreach ( $navbars_by_scene as $scene_id => $navbars ) {
            $is_active_scene = ( $scene_id === $default_scene_id );

            foreach ( $navbars as $index => $nav ) {
                // Groups, with the logo as a Branding item; older shapes are converted (NB-31).
                $nav       = NavbarGroups::to_groups( is_array( $nav ) ? $nav : [] );
                $navbar_id = esc_attr( $nav['id'] ?? ( 'navbar_' . $scene_id . '_' . $index ) );
                $is_clone  = ! empty( $nav['_wpvrGlobalClone'] );
                // Owner part of the popup ids: shared by every clone of the global navbar.
                $modal_prefix = self::modal_dom_prefix( $pano_id, $is_clone ? 'global' : $navbar_id );
                if ( $is_clone && null === $global_items ) {
                    $global_items = $nav['items'] ?? [];
                }
                $position  = ( $nav['position'] ?? '' ) === 'left' ? 'left' : 'top';
                $is_left   = ( $position === 'left' );

                $bg_color   = CssColor::sanitize( $nav['bgColor'] ?? '', (string) NavbarDefaults::get( 'navbar.bgColor' ) );
                $bg_opacity = isset( $nav['bgOpacity'] ) ? (float) $nav['bgOpacity'] : (float) NavbarDefaults::get( 'navbar.bgOpacity' );
                $blur       = isset( $nav['blur'] ) ? (float) $nav['blur'] : (float) NavbarDefaults::get( 'navbar.blur' );
                $brightness = ( isset( $nav['brightness'] ) ? (float) $nav['brightness'] : (float) NavbarDefaults::get( 'navbar.brightness' ) ) / 100;

                $rgba_bg = self::hex_to_rgba( $bg_color, $bg_opacity );

                $top_m    = self::parse_side( $nav['margin'] ?? null, 'top', (int) NavbarDefaults::get( 'navbar.margin.top' ) );
                $right_m  = self::parse_side( $nav['margin'] ?? null, 'right', (int) NavbarDefaults::get( 'navbar.margin.right' ) );
                $bottom_m = self::parse_side( $nav['margin'] ?? null, 'bottom', (int) NavbarDefaults::get( 'navbar.margin.bottom' ) );
                $left_m   = self::parse_side( $nav['margin'] ?? null, 'left', (int) NavbarDefaults::get( 'navbar.margin.left' ) );

                $p_top    = self::parse_side( $nav['padding'] ?? null, 'top', (int) NavbarDefaults::get( 'navbar.padding.top' ) );
                $p_right  = self::parse_side( $nav['padding'] ?? null, 'right', (int) NavbarDefaults::get( 'navbar.padding.right' ) );
                $p_bottom = self::parse_side( $nav['padding'] ?? null, 'bottom', (int) NavbarDefaults::get( 'navbar.padding.bottom' ) );
                $p_left   = self::parse_side( $nav['padding'] ?? null, 'left', (int) NavbarDefaults::get( 'navbar.padding.left' ) );

                $r_top_left     = self::parse_side( $nav['borderRadius'] ?? null, 'topLeft', (int) NavbarDefaults::get( 'navbar.borderRadius.topLeft' ) );
                $r_top_right    = self::parse_side( $nav['borderRadius'] ?? null, 'topRight', (int) NavbarDefaults::get( 'navbar.borderRadius.topRight' ) );
                $r_bottom_right = self::parse_side( $nav['borderRadius'] ?? null, 'bottomRight', (int) NavbarDefaults::get( 'navbar.borderRadius.bottomRight' ) );
                $r_bottom_left  = self::parse_side( $nav['borderRadius'] ?? null, 'bottomLeft', (int) NavbarDefaults::get( 'navbar.borderRadius.bottomLeft' ) );

                $pad_str = sprintf( '%dpx %dpx %dpx %dpx', $p_top, $p_right, $p_bottom, $p_left );
                $rad_str = sprintf( '%dpx %dpx %dpx %dpx', $r_top_left, $r_top_right, $r_bottom_right, $r_bottom_left );

                $h_margins = $left_m + $right_m;
                $v_margins = $top_m + $bottom_m;

                $nav_width  = isset( $nav['navWidth'] ) ? max( 10, min( 100, (int) $nav['navWidth'] ) ) : (int) NavbarDefaults::get( 'navbar.navWidth' );
                $nav_height = isset( $nav['navHeight'] ) ? max( 10, min( 100, (int) $nav['navHeight'] ) ) : (int) NavbarDefaults::get( 'navbar.navHeight' );
                $nav_pos_x  = isset( $nav['navPosX'] ) ? max( 0, min( 100, (float) $nav['navPosX'] ) ) : (float) NavbarDefaults::get( 'navbar.navPosX' );
                $nav_pos_y  = isset( $nav['navPosY'] ) ? max( 0, min( 100, (float) $nav['navPosY'] ) ) : (float) NavbarDefaults::get( 'navbar.navPosY' );
                $left_nav_width      = isset( $nav['leftNavWidth'] ) ? max( 10, (int) $nav['leftNavWidth'] ) : (int) NavbarDefaults::get( 'navbar.leftNavWidth' );
                $left_nav_width_unit = in_array( $nav['leftNavWidthUnit'] ?? '', [ 'px', '%' ], true ) ? $nav['leftNavWidthUnit'] : NavbarDefaults::get( 'navbar.leftNavWidthUnit' );
                $item_text_align     = in_array( $nav['itemTextAlign'] ?? '', [ 'left', 'center', 'right' ], true ) ? $nav['itemTextAlign'] : NavbarDefaults::get( 'navbar.itemTextAlign' );

                if ( ! $is_left ) {
                    if ( $nav_width >= 100 ) {
                        $width_str     = sprintf( 'width:calc(100%% - %dpx);max-width:calc(100%% - %dpx);', $h_margins, $h_margins );
                        $horiz_pos_str = 'left:50%;transform:translateX(-50%);';
                    } else {
                        $width_str     = sprintf(
                            'width:min(%d%%, calc(100%% - %dpx));max-width:min(%d%%, calc(100%% - %dpx));',
                            $nav_width,
                            $h_margins,
                            $nav_width,
                            $h_margins
                        );
                        $horiz_pos_str = sprintf(
                            'left:calc(%dpx + (100%% - %dpx) * %.4f);transform:translateX(-%.1f%%);',
                            $left_m,
                            $h_margins,
                            $nav_pos_x / 100,
                            $nav_pos_x
                        );
                    }

                    // The items group is flex:1, so the container has nothing to distribute (NB-06).
                    $justify_content = 'flex-start';

                    $pos_styles = sprintf(
                        '--h-margins:%dpx;top:%dpx;%sflex-direction:row;align-items:center;justify-content:%s;gap:8px;%sheight:fit-content;max-height:calc(100%% - %dpx);',
                        $h_margins,
                        $top_m,
                        $horiz_pos_str,
                        esc_attr( $justify_content ),
                        $width_str,
                        $v_margins
                    );
                } else {
                    $height_str = ( $nav_height >= 100 )
                        ? sprintf( 'height:calc(100%% - %dpx);', $v_margins )
                        : sprintf( 'height:min(%d%%, calc(100%% - %dpx));', $nav_height, $v_margins );

                    $left_width_str = sprintf( 'width:min(%d%s, calc(100%% - %dpx));', $left_nav_width, $left_nav_width_unit, $h_margins );

                    if ( $nav_height >= 100 ) {
                        $vert_pos_str = sprintf( 'top:%dpx;', $top_m );
                    } else {
                        $vert_pos_str = sprintf(
                            'top:calc(%dpx + (100%% - %dpx) * %.4f);transform:translateY(-%.1f%%);',
                            $top_m,
                            $v_margins,
                            $nav_pos_y / 100,
                            $nav_pos_y
                        );
                    }

                    $pos_styles = sprintf(
                        '%sleft:%dpx;flex-direction:column;align-items:center;justify-content:flex-start;gap:8px;%smax-width:calc(100%% - %dpx);%smax-height:calc(100%% - %dpx);overflow-y:auto;overflow-x:hidden;',
                        $vert_pos_str,
                        $left_m,
                        $left_width_str,
                        $h_margins,
                        $height_str,
                        $v_margins
                    );
                }

                $backdrop_filter = sprintf( 'blur(%dpx) brightness(%.2f)', (int) $blur, $brightness );

                $container_style = sprintf(
                    'background-color:%s;-webkit-backdrop-filter:%s;backdrop-filter:%s;border-radius:%s;padding:%s;%s;display:%s;',
                    esc_attr( $rgba_bg ),
                    esc_attr( $backdrop_filter ),
                    esc_attr( $backdrop_filter ),
                    esc_attr( $rad_str ),
                    esc_attr( $pad_str ),
                    $pos_styles,
                    $is_active_scene ? 'flex' : 'none'
                );

                $item_gap = isset( $nav['itemGap'] ) ? max( 0, min( 100, (int) $nav['itemGap'] ) ) : (int) NavbarDefaults::get( 'navbar.itemGap' );

                $overflow_mode = in_array( $nav['overflowMode'] ?? '', [ 'more', 'scroll' ], true ) ? $nav['overflowMode'] : NavbarDefaults::get( 'navbar.overflowMode' );
                $more_label    = sanitize_text_field( (string) ( $nav['moreLabel'] ?? NavbarDefaults::get( 'navbar.moreLabel' ) ) ) ?: (string) NavbarDefaults::get( 'navbar.moreLabel' );

                // The "More" button and the scroll arrows copy the first menu item (not a logo).
                $first_item = [];
                foreach ( $nav['items'] as $candidate ) {
                    if ( ! NavbarGroups::is_branding_item( $candidate ) ) {
                        $first_item = $candidate;
                        break;
                    }
                }
                // Scroll-mode arrows (NB-24): the first item's text colour on the bar's own background.
                $scroll_btn_style = sprintf(
                    'color:%s;background-color:%s;',
                    CssColor::sanitize( $first_item['textColor'] ?? '', (string) NavbarDefaults::get( 'item.textColor' ) ),
                    $rgba_bg
                );
                $content_html = self::render_groups_html( $nav, $is_left, $navbar_id, $item_gap, $item_text_align, (float) $nav_pos_x, $overflow_mode, $more_label, $modal_prefix, $scroll_btn_style, $first_item );

                // Clones of the global navbar share one set of popups, printed after the loop.
                $modals_html = $is_clone ? '' : self::render_modals_html( $nav['items'] ?? [], $scene_id, $modal_prefix );

                $html .= sprintf(
                    '<nav id="wpvr-nav-%s" class="wpvr-frontend-navbar wpvr-frontend-navbar--%s" data-scene-id="%s" data-navbar-id="%s" style="%s" aria-label="%s">'
                    . '%s'
                    . '</nav>%s',
                    $navbar_id,
                    esc_attr( $position ),
                    esc_attr( $scene_id ),
                    $navbar_id,
                    $container_style,
                    esc_attr( $nav['name'] ?? 'Tour Navigation' ),
                    $content_html,
                    $modals_html
                );
            }
        }

        if ( null !== $global_items ) {
            $html .= self::render_modals_html( $global_items, 'global', self::modal_dom_prefix( $pano_id, 'global' ) );
        }

        return $html;
    }

    /**
     * Prefix for popup DOM ids: unique per tour embed and per navbar, so the global
     * navbar's popups (owner "global") are shared by every scene's clone (NB-14).
     *
     * @param string $pano_id Panorama container DOM ID.
     * @param string $owner   'global' or the scene-owned navbar's id.
     *
     * @return string
     */
    protected static function modal_dom_prefix( string $pano_id, string $owner ): string {
        return 'wpvr-modal-' . sanitize_html_class( $pano_id ) . '-' . sanitize_html_class( $owner ) . '-';
    }

    /**
     * Popup DOM id for one item. Used by both the trigger button and the modal.
     *
     * @param string $prefix  From modal_dom_prefix().
     * @param array  $item    Navbar item.
     * @param int    $index   Item index in the navbar's full item list (fallback id).
     *
     * @return string
     */
    protected static function modal_dom_id( string $prefix, array $item, int $index ): string {
        return $prefix . sanitize_html_class( $item['id'] ?? ( 'it_' . $index ) );
    }

    /**
     * Groups layout (NB-31). The groups sit in one row (one column on a left bar),
     * in list order, placed by the navbar's groupAlignment: start, center, end
     * or space-between. Inside a group each Branding item renders as a logo and each
     * run of other items gets its own items track, so each run has its own "More"
     * or scroll track and a logo never collapses into one.
     * Mirrors the groups branch of NavigationBarContainer.jsx and app/utils/navbarGroups.js.
     *
     * @param array  $nav              Navbar in the groups shape (NavbarGroups::to_groups()).
     * @param bool   $is_left          Left (vertical) bar.
     * @param string $navbar_id        Navbar DOM id part.
     * @param int    $item_gap         Gap between items and between groups, in px.
     * @param string $item_text_align  Item text alignment.
     * @param float  $nav_pos_x        Passed through to render_items_html().
     * @param string $overflow_mode    'more' or 'scroll'.
     * @param string $more_label       "More" button label.
     * @param string $modal_prefix     Popup id prefix.
     * @param string $scroll_btn_style Scroll arrow colours.
     * @param array  $style_source     Item whose look the "More" buttons copy.
     *
     * @return string HTML.
     */
    protected static function render_groups_html( array $nav, bool $is_left, string $navbar_id, int $item_gap, string $item_text_align, float $nav_pos_x, string $overflow_mode, string $more_label, string $modal_prefix, string $scroll_btn_style, array $style_source ): string {
        $groups_html = [];

        // Keep each item's index in the full list: popup ids fall back to it (modal_dom_id()).
        $by_group = [];
        foreach ( $nav['items'] as $index => $it ) {
            $by_group[ $it['groupId'] ][ $index ] = $it;
        }

        foreach ( $nav['groups'] as $g_index => $group ) {
            $segs  = [];
            $run   = [];
            $flush = function () use ( &$run, &$segs, $is_left, $navbar_id, $g_index, $item_gap, $item_text_align, $nav_pos_x, $overflow_mode, $more_label, $modal_prefix, $style_source, $scroll_btn_style ) {
                if ( empty( $run ) ) {
                    return;
                }
                $segs[] = self::render_items_html( $run, $is_left, $navbar_id . '_g' . $g_index . '_' . count( $segs ), $item_gap, 'start', $item_text_align, $nav_pos_x, $overflow_mode, $more_label, $modal_prefix, $style_source, $scroll_btn_style );
                $run    = [];
            };
            foreach ( $by_group[ $group['id'] ] ?? [] as $index => $it ) {
                if ( NavbarGroups::is_branding_item( $it ) ) {
                    $flush();
                    $segs[] = self::render_branding_html( is_array( $it['branding'] ?? null ) ? $it['branding'] : [], $is_left, $item_text_align );
                } else {
                    $run[ $index ] = $it;
                }
            }
            $flush();
            $inner = implode( '', $segs );
            if ( '' === $inner ) {
                continue;
            }
            // A fixed-width group takes its share of the bar and places its content
            // with itemAlign; an auto group is as wide as its content.
            $width = $group['width'] ?? 'auto';
            $fixed = is_int( $width );
            $group_justify = [ 'start' => 'flex-start', 'center' => 'center', 'end' => 'flex-end' ];
            $groups_html[] = sprintf(
                '<div class="wpvr-navbar-group" data-group="%s"%s style="display:flex;flex-direction:%s;align-items:%s;gap:%dpx;min-width:0;min-height:0;%s">%s</div>',
                esc_attr( $group['id'] ),
                $fixed ? ' data-fixed="1"' : '',
                $is_left ? 'column' : 'row',
                $is_left ? 'stretch' : 'center',
                $item_gap,
                $fixed ? sprintf( 'flex:0 1 %d%%;justify-content:%s;', $width, $group_justify[ $group['itemAlign'] ?? 'start' ] ?? 'flex-start' ) : '',
                $inner
            );
        }

        $alignment = $nav['groupAlignment'] ?? 'start';
        $justify   = 'flex-start';
        if ( 'end' === $alignment ) {
            $justify = 'flex-end';
        } elseif ( 'center' === $alignment ) {
            $justify = 'center';
        } elseif ( 'space-between' === $alignment ) {
            $justify = 'space-between';
        }

        return sprintf(
            '<div class="wpvr-navbar-groups" data-axis="%s" style="display:flex;flex-direction:%s;justify-content:%s;align-items:%s;gap:%dpx;flex:1;min-width:0;min-height:0;align-self:stretch;%s">%s</div>',
            $is_left ? 'left' : 'top',
            $is_left ? 'column' : 'row',
            $justify,
            $is_left ? 'stretch' : 'center',
            $item_gap,
            $is_left ? 'width:100%;' : '',
            implode( '', $groups_html )
        );
    }

    /**
     * Render Branding (Logo or Text).
     *
     * @param array $branding A Branding item's settings (NB-31).
     *
     * @return string HTML.
     */
    protected static function render_branding_html( array $branding, bool $is_left = false, string $item_text_align = 'center' ): string {
        $type = $branding['type'] ?? NavbarDefaults::get( 'branding.type' );
        $bp_top    = self::parse_side( $branding['padding'] ?? null, 'top', (int) NavbarDefaults::get( 'branding.padding.top' ) );
        $bp_right  = self::parse_side( $branding['padding'] ?? null, 'right', (int) NavbarDefaults::get( 'branding.padding.right' ) );
        $bp_bottom = self::parse_side( $branding['padding'] ?? null, 'bottom', (int) NavbarDefaults::get( 'branding.padding.bottom' ) );
        $bp_left   = self::parse_side( $branding['padding'] ?? null, 'left', (int) NavbarDefaults::get( 'branding.padding.left' ) );

        $bm_top    = self::parse_side( $branding['margin'] ?? null, 'top', (int) NavbarDefaults::get( 'branding.margin.top' ) );
        $bm_right  = self::parse_side( $branding['margin'] ?? null, 'right', (int) NavbarDefaults::get( 'branding.margin.right' ) );
        $bm_bottom = self::parse_side( $branding['margin'] ?? null, 'bottom', (int) NavbarDefaults::get( 'branding.margin.bottom' ) );
        $bm_left   = self::parse_side( $branding['margin'] ?? null, 'left', (int) NavbarDefaults::get( 'branding.margin.left' ) );

        $pad_str = sprintf( '%dpx %dpx %dpx %dpx', $bp_top, $bp_right, $bp_bottom, $bp_left );
        $mar_str = sprintf( '%dpx %dpx %dpx %dpx', $bm_top, $bm_right, $bm_bottom, $bm_left );

        $align = $branding['alignment'] ?? ( $branding['imageAlign'] ?? ( $is_left ? $item_text_align : 'center' ) );
        $brand_justify = 'center';
        if ( $align === 'left' ) {
            $brand_justify = 'flex-start';
        } elseif ( $align === 'right' ) {
            $brand_justify = 'flex-end';
        }

        $wrap_style = sprintf(
            'padding:%s;margin:%s;display:inline-flex;align-items:center;flex-shrink:0;%s',
            esc_attr( $pad_str ),
            esc_attr( $mar_str ),
            $is_left ? sprintf( 'width:100%%;justify-content:%s;box-sizing:border-box;', esc_attr( $brand_justify ) ) : sprintf( 'justify-content:%s;', esc_attr( $brand_justify ) )
        );

        if ( $type === 'image' && ! empty( $branding['imageUrl'] ) ) {
            $image_w = $branding['imageWidth'] ?? NavbarDefaults::get( 'branding.imageWidth' );
            $image_h = $branding['imageHeight'] ?? NavbarDefaults::get( 'branding.imageHeight' );
            $w = ! empty( $image_w ) ? ( (int) $image_w . 'px' ) : 'auto';
            $h = ! empty( $image_h ) ? ( (int) $image_h . 'px' ) : ( (int) NavbarDefaults::get( 'branding.imageHeight' ) . 'px' );
            return sprintf(
                '<div class="wpvr-navbar-branding wpvr-navbar-branding--image" style="%s">'
                . '<img src="%s" alt="%s" style="width:%s;height:%s;object-fit:contain;display:block;" />'
                . '</div>',
                esc_attr( $wrap_style ),
                esc_url( $branding['imageUrl'] ),
                esc_attr( $branding['text'] ?? 'Logo' ),
                esc_attr( $w ),
                esc_attr( $h )
            );
        }

        $text_color  = CssColor::sanitize( $branding['textColor'] ?? '', (string) NavbarDefaults::get( 'branding.textColor' ) );
        $font_family = CssValue::font_family( sanitize_text_field( (string) ( $branding['fontFamily'] ?? NavbarDefaults::get( 'branding.fontFamily' ) ) ), (string) NavbarDefaults::get( 'branding.fontFamily' ) ); // NB-23
        $font_size   = isset( $branding['fontSize'] ) ? (float) $branding['fontSize'] : (float) NavbarDefaults::get( 'branding.fontSize' );
        $font_weight = in_array( $branding['fontWeight'] ?? '', [ 'normal', 'bold' ], true ) ? $branding['fontWeight'] : NavbarDefaults::get( 'branding.fontWeight' );
        $font_style  = in_array( $branding['fontStyle'] ?? '', [ 'normal', 'italic' ], true ) ? $branding['fontStyle'] : NavbarDefaults::get( 'branding.fontStyle' );

        $text_style = sprintf(
            'color:%s;font-family:%s;font-size:%.1fpx;font-weight:%s;font-style:%s;white-space:nowrap;line-height:1.2;',
            esc_attr( $text_color ),
            esc_attr( $font_family ),
            $font_size,
            esc_attr( $font_weight ),
            esc_attr( $font_style )
        );

        return sprintf(
            '<div class="wpvr-navbar-branding wpvr-navbar-branding--text" style="%s">'
            . '<span style="%s">%s</span>'
            . '</div>',
            esc_attr( $wrap_style ),
            esc_attr( $text_style ),
            esc_html( (string) ( $branding['text'] ?? NavbarDefaults::get( 'branding.text' ) ) )
        );
    }

    /**
     * Render Navigation Items.
     *
     * @param array  $items           List of items.
     * @param bool   $is_left         Whether navbar is vertical left.
     * @param string $navbar_id       Navbar ID for scoped styling.
     * @param int    $item_gap        Gap between items in px.
     * @param string $item_pos        Item position/alignment ('start', 'center', 'end', 'space-between').
     * @param string $item_text_align Item text alignment ('left', 'center', 'right').
     * @param float  $nav_pos_x       Unused since NB-06 (Item Position alone decides alignment).
     * @param string $overflow_mode   'more' or 'scroll'.
     * @param string $more_label      Label of the "More" button.
     * @param string $modal_prefix    Popup id prefix from modal_dom_prefix() (NB-14).
     *                                $items keeps each item's index in the navbar's full item list (popup id fallback).
     * @param array  $style_source    Item whose look the "More" button copies: the navbar's first item (NB-17).
     *                                Defaults to the first item of $items.
     * @param string $scroll_btn_style Inline colours for the scroll-mode arrow buttons (NB-24).
     *
     * @return string HTML.
     */
    /**
     * Whether a scene item's target can be opened (NB-27). Empty never can; outside
     * a render pass (no scene list) any non-empty id is accepted.
     *
     * @param string $scene_id Target scene id.
     *
     * @return bool
     */
    protected static function is_known_scene( string $scene_id ): bool {
        if ( $scene_id === '' ) {
            return false;
        }
        return null === self::$scene_ids || isset( self::$scene_ids[ $scene_id ] );
    }

    protected static function render_items_html( array $items, bool $is_left, string $navbar_id, int $item_gap = 8, string $item_pos = 'center', string $item_text_align = 'center', float $nav_pos_x = 50.0, string $overflow_mode = 'more', string $more_label = 'More', string $modal_prefix = 'wpvr-modal-', array $style_source = [], string $scroll_btn_style = '' ): string {
        if ( empty( $items ) ) {
            return '';
        }

        $use_more = ( $overflow_mode === 'more' );

        $justify = 'center';
        if ( $item_pos === 'start' ) {
            $justify = 'flex-start';
        } elseif ( $item_pos === 'end' ) {
            $justify = 'flex-end';
        } elseif ( $item_pos === 'space-between' ) {
            $justify = 'space-between';
        }

        // In scroll mode, start-align so overflowing items at either end stay
        // reachable (center/end justify + overflow clips both ends out of scroll).
        $track_justify = $use_more ? $justify : 'flex-start';

        if ( $is_left ) {
            $flex_style = sprintf( 'flex:1;width:100%%;align-items:stretch;justify-content:%s;box-sizing:border-box;%s', esc_attr( $track_justify ), $use_more ? 'overflow:visible;min-height:0;' : 'overflow-y:auto;min-height:0;scrollbar-width:none;' );
        } else {
            $flex_style = sprintf( 'flex:1;justify-content:%s;%sscrollbar-width:none;', esc_attr( $track_justify ), $use_more ? 'overflow:visible;min-width:0;' : 'overflow-x:auto;min-width:0;' );
        }

        // Scroll tracks carry the wanted Item Position: the script applies it only while the
        // items fit, so an overflowing row always starts at its first item (NB-24).
        $overflow_attrs = $use_more
            ? sprintf( ' data-overflow="more" data-axis="%s"', $is_left ? 'left' : 'top' )
            : sprintf( ' data-overflow="scroll" data-axis="%s" data-justify="%s"', $is_left ? 'left' : 'top', esc_attr( $justify ) );

        $html = sprintf(
            '<div class="wpvr-navbar-items-group" style="display:flex;flex-direction:%s;%sgap:%dpx;flex-wrap:nowrap;"%s>',
            $is_left ? 'column' : 'row',
            $flex_style,
            $item_gap,
            $overflow_attrs
        );

        foreach ( $items as $it_index => $it ) {
            $item_id = esc_attr( $it['id'] ?? ( $navbar_id . '_it_' . $it_index ) );
            $label   = esc_html( (string) ( $it['label'] ?? NavbarDefaults::get( 'item.label' ) ) );

            $inline_style = self::item_inline_style( $it, $is_left, $item_text_align );

            $item_type = $it['type'] ?? 'scene';
            if ( $item_type === 'scene' && ! self::is_known_scene( (string) ( $it['targetSceneId'] ?? '' ) ) ) {
                // A scene button with no target, or a deleted one, would do nothing or break navigation (NB-27).
                continue;
            }
            if ( $item_type === 'scene' ) {
                $target_scene = esc_attr( $it['targetSceneId'] ?? '' );
                $html .= sprintf(
                    '<button type="button" class="wpvr-navbar-btn wpvr-navbar-btn--scene" data-target-scene="%s" style="%s">%s</button>',
                    $target_scene,
                    $inline_style,
                    $label
                );
            } elseif ( $item_type === 'modal' ) {
                $modal_id = self::modal_dom_id( $modal_prefix, $it, (int) $it_index );
                $html .= sprintf(
                    '<button type="button" class="wpvr-navbar-btn wpvr-navbar-btn--modal" data-modal-target="%s" style="%s">%s</button>',
                    esc_attr( $modal_id ),
                    $inline_style,
                    $label
                );
            } else {
                $url    = esc_url( $it['url'] ?? '#' );
                $target = ( $it['target'] ?? '_self' ) === '_blank' ? '_blank' : '_self';
                $rel    = ( $target === '_blank' ) ? ' rel="noopener noreferrer"' : '';
                $html .= sprintf(
                    '<a href="%s" target="%s"%s class="wpvr-navbar-btn wpvr-navbar-btn--link" style="%s">%s</a>',
                    $url,
                    esc_attr( $target ),
                    $rel,
                    $inline_style,
                    $label
                );
            }
        }

        if ( $use_more ) {
            $more_source = ! empty( $style_source ) ? $style_source : ( reset( $items ) ?: [] );
            $html .= sprintf(
                '<div class="wpvr-navbar-more" style="display:none;">'
                . '<button type="button" class="wpvr-navbar-btn wpvr-navbar-more-btn" style="%s" aria-expanded="false">'
                . '<span class="wpvr-navbar-more-label">%s</span><span class="wpvr-navbar-more-caret" aria-hidden="true">&#9662;</span>'
                . '</button>'
                . '<div class="wpvr-navbar-more-panel"></div>'
                . '</div>',
                self::item_inline_style( is_array( $more_source ) ? $more_source : [], $is_left, $item_text_align, true ),
                esc_html( $more_label )
            );
        }

        $html .= '</div>';

        if ( ! $use_more ) {
            // Scroll mode (NB-24): a wrapper holds the track plus two arrow buttons that the
            // script shows only on a side that can scroll; CSS fades that edge.
            $axis   = $is_left ? 'left' : 'top';
            $labels = $is_left ? [ 'Scroll menu up', 'Scroll menu down', '&#708;', '&#709;' ] : [ 'Scroll menu left', 'Scroll menu right', '&#8249;', '&#8250;' ];
            $html   = sprintf(
                '<div class="wpvr-navbar-scroll" data-axis="%s" style="position:relative;display:flex;flex:1;min-width:0;min-height:0;%s">',
                $axis,
                $is_left ? 'width:100%;flex-direction:column;' : ''
            )
                . $html
                . sprintf( '<button type="button" class="wpvr-navbar-scroll-btn wpvr-navbar-scroll-btn--start" aria-label="%s" style="%s">%s</button>', esc_attr( $labels[0] ), esc_attr( $scroll_btn_style ), $labels[2] )
                . sprintf( '<button type="button" class="wpvr-navbar-scroll-btn wpvr-navbar-scroll-btn--end" aria-label="%s" style="%s">%s</button>', esc_attr( $labels[1] ), esc_attr( $scroll_btn_style ), $labels[3] )
                . '</div>';
        }

        return $html;
    }

    /**
     * Inline style of a navbar item button. Also used for the "More" button,
     * which copies the navbar's first item (NB-17).
     *
     * @param array  $it              Navbar item.
     * @param bool   $is_left         Whether the navbar is a left bar.
     * @param string $item_text_align Navbar-level item text alignment.
     * @param bool   $for_more        True for the "More" button: width auto (100% on a left bar), height auto, centred.
     *
     * @return string Inline CSS.
     */
    protected static function item_inline_style( array $it, bool $is_left, string $item_text_align, bool $for_more = false ): string {
        $p_top    = self::parse_side( $it['padding'] ?? null, 'top', (int) NavbarDefaults::get( 'item.padding.top' ) );
        $p_right  = self::parse_side( $it['padding'] ?? null, 'right', (int) NavbarDefaults::get( 'item.padding.right' ) );
        $p_bottom = self::parse_side( $it['padding'] ?? null, 'bottom', (int) NavbarDefaults::get( 'item.padding.bottom' ) );
        $p_left   = self::parse_side( $it['padding'] ?? null, 'left', (int) NavbarDefaults::get( 'item.padding.left' ) );

        $m_top    = self::parse_side( $it['margin'] ?? null, 'top', (int) NavbarDefaults::get( 'item.margin.top' ) );
        $m_right  = self::parse_side( $it['margin'] ?? null, 'right', (int) NavbarDefaults::get( 'item.margin.right' ) );
        $m_bottom = self::parse_side( $it['margin'] ?? null, 'bottom', (int) NavbarDefaults::get( 'item.margin.bottom' ) );
        $m_left   = self::parse_side( $it['margin'] ?? null, 'left', (int) NavbarDefaults::get( 'item.margin.left' ) );

        $r_top_left     = self::parse_side( $it['borderRadius'] ?? null, 'topLeft', (int) NavbarDefaults::get( 'item.borderRadius.topLeft' ) );
        $r_top_right    = self::parse_side( $it['borderRadius'] ?? null, 'topRight', (int) NavbarDefaults::get( 'item.borderRadius.topRight' ) );
        $r_bottom_right = self::parse_side( $it['borderRadius'] ?? null, 'bottomRight', (int) NavbarDefaults::get( 'item.borderRadius.bottomRight' ) );
        $r_bottom_left  = self::parse_side( $it['borderRadius'] ?? null, 'bottomLeft', (int) NavbarDefaults::get( 'item.borderRadius.bottomLeft' ) );

        $pad_str = sprintf( '%dpx %dpx %dpx %dpx', $p_top, $p_right, $p_bottom, $p_left );
        $mar_str = sprintf( '%dpx %dpx %dpx %dpx', $m_top, $m_right, $m_bottom, $m_left );
        $rad_str = sprintf( '%dpx %dpx %dpx %dpx', $r_top_left, $r_top_right, $r_bottom_right, $r_bottom_left );

        $border_w     = isset( $it['borderWidth'] ) ? (float) $it['borderWidth'] : (float) NavbarDefaults::get( 'item.borderWidth' );
        $border_s     = $it['borderStyle'] ?? NavbarDefaults::get( 'item.borderStyle' );
        $border_c     = CssColor::sanitize( $it['borderColor'] ?? '', (string) NavbarDefaults::get( 'item.borderColor' ) );
        $border_style = sprintf( '%dpx %s %s', (int) $border_w, esc_attr( $border_s ), esc_attr( $border_c ) );

        $text_color = CssColor::sanitize( $it['textColor'] ?? '', (string) NavbarDefaults::get( 'item.textColor' ) );
        $hov_color  = CssColor::sanitize( $it['hoverTextColor'] ?? '', (string) NavbarDefaults::get( 'item.hoverTextColor' ) );
        $bg_color   = esc_attr( CssColor::sanitize( $it['bgColor'] ?? NavbarDefaults::get( 'item.bgColor' ), (string) NavbarDefaults::get( 'item.bgColor' ) ) );
        $hov_bg     = esc_attr( CssColor::sanitize( $it['hoverBgColor'] ?? NavbarDefaults::get( 'item.hoverBgColor' ), (string) NavbarDefaults::get( 'item.hoverBgColor' ) ) );

        $font_family = CssValue::font_family( sanitize_text_field( (string) ( $it['fontFamily'] ?? NavbarDefaults::get( 'item.fontFamily' ) ) ), (string) NavbarDefaults::get( 'item.fontFamily' ) ); // NB-23
        $font_size   = isset( $it['fontSize'] ) ? (float) $it['fontSize'] : (float) NavbarDefaults::get( 'item.fontSize' );
        $font_weight = in_array( $it['fontWeight'] ?? '', [ 'normal', 'bold' ], true ) ? $it['fontWeight'] : NavbarDefaults::get( 'item.fontWeight' );
        $font_style  = in_array( $it['fontStyle'] ?? '', [ 'normal', 'italic' ], true ) ? $it['fontStyle'] : NavbarDefaults::get( 'item.fontStyle' );

        $align = ! empty( $it['textAlign'] ) && in_array( $it['textAlign'], [ 'left', 'center', 'right' ], true )
            ? $it['textAlign']
            : $item_text_align;

        $item_justify = 'center';
        if ( $align === 'left' ) {
            $item_justify = 'flex-start';
        } elseif ( $align === 'right' ) {
            $item_justify = 'flex-end';
        }

        if ( $for_more ) {
            // The "More" button takes the look, not the size or alignment (NB-17).
            $w     = $is_left ? '100%' : 'auto';
            $h     = 'auto';
            $align = 'center';
            $item_justify = 'center';
        } else {
            // Only "auto" or a number with a unit reaches the style (NB-23); anything else is "auto".
            $raw_w = CssValue::length( $it['width'] ?? '', 'auto' );
            $raw_h = CssValue::length( $it['height'] ?? '', 'auto' );
            $w = ( $raw_w !== 'auto' ) ? esc_attr( $raw_w ) : ( $is_left ? '100%' : 'auto' );
            $h = ( $raw_h !== 'auto' ) ? esc_attr( $raw_h ) : 'auto';
        }
        if ( is_numeric( $w ) ) { $w .= 'px'; }
        if ( is_numeric( $h ) ) { $h .= 'px'; }

        $style_vars = sprintf(
            '--item-c:%s;--item-hov-c:%s;--item-bg:%s;--item-hov-bg:%s;',
            esc_attr( $text_color ),
            esc_attr( $hov_color ),
            $bg_color,
            $hov_bg
        );

        return sprintf(
            '%sfont-family:%s;font-size:%.1fpx;font-weight:%s;font-style:%s;border:%s;border-radius:%s;padding:%s;margin:%s;width:%s;height:%s;justify-content:%s;text-align:%s;box-sizing:border-box;',
            $style_vars,
            esc_attr( $font_family ),
            $font_size,
            esc_attr( $font_weight ),
            esc_attr( $font_style ),
            $border_style,
            esc_attr( $rad_str ),
            esc_attr( $pad_str ),
            esc_attr( $mar_str ),
            $w,
            $h,
            // Alignment applies on both bars (NB-18); $for_more already set both to centre.
            esc_attr( $item_justify ),
            esc_attr( $align )
        );
    }

    /**
     * Render Modal Dialogs for items with type 'modal'.
     *
     * @param array  $items        Navbar items array.
     * @param string $scene_id     Scene ID, or 'global' for the shared popups of the global navbar.
     * @param string $modal_prefix Popup id prefix from modal_dom_prefix() (NB-14).
     *
     * @return string Modals HTML.
     */
    protected static function render_modals_html( array $items, string $scene_id, string $modal_prefix = 'wpvr-modal-' ): string {
        $html = '';

        foreach ( $items as $index => $it ) {
            if ( ( $it['type'] ?? '' ) !== 'modal' ) {
                continue;
            }

            $modal_id = self::modal_dom_id( $modal_prefix, $it, (int) $index );

            $modal      = is_array( $it['modal'] ?? null ) ? $it['modal'] : [];
            $animation  = is_array( $modal['animation'] ?? null ) ? $modal['animation'] : [];
            $appearance = is_array( $modal['appearance'] ?? null ) ? $modal['appearance'] : [];
            $header     = is_array( $modal['header'] ?? null ) ? $modal['header'] : [];
            $body       = is_array( $modal['body'] ?? null ) ? $modal['body'] : [];
            $footer     = is_array( $modal['footer'] ?? null ) ? $modal['footer'] : [];

            $anim_type   = in_array( $animation['type'] ?? '', [ 'slide-top', 'popup' ], true ) ? $animation['type'] : NavbarDefaults::get( 'modal.animation.type' );
            $anim_speed  = max( 100, min( 2000, (int) ( $animation['speed'] ?? NavbarDefaults::get( 'modal.animation.speed' ) ) ) );
            $fade_in_out = ! isset( $animation['fadeInOut'] ) || ! empty( $animation['fadeInOut'] );

            $def_max_w = (string) NavbarDefaults::get( 'modal.appearance.maxWidth' );
            $def_max_h = (string) NavbarDefaults::get( 'modal.appearance.maxHeight' );

            // Only a real percentage reaches the dialog style (NB-23); same rule as the save path.
            $max_w = CssValue::percent( $appearance['maxWidth'] ?? $def_max_w, $def_max_w );
            $max_h = CssValue::percent( $appearance['maxHeight'] ?? $def_max_h, $def_max_h );

            $bg_color   = CssColor::sanitize( $appearance['bgColor'] ?? '', (string) NavbarDefaults::get( 'modal.appearance.bgColor' ) );
            $bg_opacity = isset( $appearance['bgOpacity'] ) ? (float) $appearance['bgOpacity'] : (float) NavbarDefaults::get( 'modal.appearance.bgOpacity' );
            $blur       = isset( $appearance['blur'] ) ? (float) $appearance['blur'] : (float) NavbarDefaults::get( 'modal.appearance.blur' );
            $brightness = ( isset( $appearance['brightness'] ) ? (float) $appearance['brightness'] : (float) NavbarDefaults::get( 'modal.appearance.brightness' ) ) / 100;

            $rgba_bg = self::hex_to_rgba( $bg_color, $bg_opacity );

            $r_top_left     = self::parse_side( $appearance['borderRadius'] ?? null, 'topLeft', (int) NavbarDefaults::get( 'modal.appearance.borderRadius.topLeft' ) );
            $r_top_right    = self::parse_side( $appearance['borderRadius'] ?? null, 'topRight', (int) NavbarDefaults::get( 'modal.appearance.borderRadius.topRight' ) );
            $r_bottom_right = self::parse_side( $appearance['borderRadius'] ?? null, 'bottomRight', (int) NavbarDefaults::get( 'modal.appearance.borderRadius.bottomRight' ) );
            $r_bottom_left  = self::parse_side( $appearance['borderRadius'] ?? null, 'bottomLeft', (int) NavbarDefaults::get( 'modal.appearance.borderRadius.bottomLeft' ) );
            $rad_str        = sprintf( '%dpx %dpx %dpx %dpx', $r_top_left, $r_top_right, $r_bottom_right, $r_bottom_left );

            $p_top    = self::parse_side( $appearance['padding'] ?? null, 'top', (int) NavbarDefaults::get( 'modal.appearance.padding.top' ) );
            $p_right  = self::parse_side( $appearance['padding'] ?? null, 'right', (int) NavbarDefaults::get( 'modal.appearance.padding.right' ) );
            $p_bottom = self::parse_side( $appearance['padding'] ?? null, 'bottom', (int) NavbarDefaults::get( 'modal.appearance.padding.bottom' ) );
            $p_left   = self::parse_side( $appearance['padding'] ?? null, 'left', (int) NavbarDefaults::get( 'modal.appearance.padding.left' ) );
            $pad_str  = sprintf( '%dpx %dpx %dpx %dpx', $p_top, $p_right, $p_bottom, $p_left );

            $b_width    = isset( $appearance['borderWidth'] ) ? max( 0, (int) $appearance['borderWidth'] ) : (int) NavbarDefaults::get( 'modal.appearance.borderWidth' );
            $b_style    = in_array( $appearance['borderStyle'] ?? '', [ 'none', 'solid', 'dashed', 'dotted' ], true ) ? $appearance['borderStyle'] : NavbarDefaults::get( 'modal.appearance.borderStyle' );
            $b_color    = esc_attr( CssColor::sanitize( $appearance['borderColor'] ?? NavbarDefaults::get( 'modal.appearance.borderColor' ), (string) NavbarDefaults::get( 'modal.appearance.borderColor' ) ) );
            $border_css = sprintf( '%dpx %s %s', $b_width, $b_style, $b_color );

            $backdrop_filter   = sprintf( 'blur(%dpx) brightness(%.2f)', (int) $blur, $brightness );
            $close_on_backdrop = ! isset( $appearance['closeOnBackdropClick'] ) || ! empty( $appearance['closeOnBackdropClick'] );

            // Header markup. The title gets an id so the dialog can name itself after it (NB-25).
            $header_html = '';
            $title_id    = '';
            if ( ! isset( $header['enabled'] ) || ! empty( $header['enabled'] ) ) {
                $h_title     = esc_html( (string) ( $header['text'] ?? NavbarDefaults::get( 'modal.header.text' ) ) );
                $h_color     = CssColor::sanitize( $header['textColor'] ?? '', (string) NavbarDefaults::get( 'modal.header.textColor' ) );
                $h_font      = esc_attr( CssValue::font_family( $header['fontFamily'] ?? NavbarDefaults::get( 'modal.header.fontFamily' ), (string) NavbarDefaults::get( 'modal.header.fontFamily' ) ) ); // NB-23
                $h_size      = max( 10, min( 48, (float) ( $header['fontSize'] ?? NavbarDefaults::get( 'modal.header.fontSize' ) ) ) );
                $h_weight    = ( $header['fontWeight'] ?? '' ) === 'normal' ? 'normal' : 'bold';
                $h_align     = in_array( $header['textAlign'] ?? '', [ 'left', 'center', 'right' ], true ) ? $header['textAlign'] : NavbarDefaults::get( 'modal.header.textAlign' );
                $show_close  = ! isset( $header['showClose'] ) || ! empty( $header['showClose'] );
                $close_color = CssColor::sanitize( $header['closeColor'] ?? '', (string) NavbarDefaults::get( 'modal.header.closeColor' ) );

                $close_btn = $show_close
                    ? sprintf(
                        '<button type="button" class="wpvr-navbar-modal-close-btn" style="color:%s;" aria-label="Close modal">&times;</button>',
                        esc_attr( $close_color )
                    )
                    : '';

                $header_html = sprintf(
                    '<div class="wpvr-navbar-modal-header">'
                    . '<span id="%s" style="color:%s;font-family:%s;font-size:%.1fpx;font-weight:%s;text-align:%s;flex:1;">%s</span>'
                    . '%s'
                    . '</div>',
                    esc_attr( $modal_id . '-title' ),
                    esc_attr( $h_color ),
                    $h_font,
                    $h_size,
                    esc_attr( $h_weight ),
                    esc_attr( $h_align ),
                    $h_title,
                    $close_btn
                );
                $title_id = $modal_id . '-title';
            }

            // Accessible name (NB-25): the header title, else the label of the item that opens it.
            $name_attr = '' !== $title_id
                ? sprintf( 'aria-labelledby="%s"', esc_attr( $title_id ) )
                : sprintf( 'aria-label="%s"', esc_attr( (string) ( $it['label'] ?? NavbarDefaults::get( 'item.label' ) ) ) );

            // Body markup
            $body_type    = $body['contentType'] ?? NavbarDefaults::get( 'modal.body.contentType' );
            $body_color   = CssColor::sanitize( $body['textColor'] ?? '', (string) NavbarDefaults::get( 'modal.body.textColor' ) );
            $body_size    = max( 10, min( 32, (float) ( $body['fontSize'] ?? NavbarDefaults::get( 'modal.body.fontSize' ) ) ) );
            $body_content = '';

            if ( $body_type === 'fluent_form' ) {
                $form_id = ! empty( $body['fluentFormId'] ) ? absint( $body['fluentFormId'] ) : 0;
                if ( empty( $form_id ) ) {
                    $body_content = '<p>' . esc_html__( 'No Fluent Form selected.', 'wpvr' ) . '</p>';
                } elseif ( function_exists( 'do_shortcode' ) ) {
                    $body_content = do_shortcode( '[fluentform id="' . $form_id . '"]' );
                }
                if ( empty( $body_content ) ) {
                    $body_content = '<p>' . esc_html__( 'Fluent Form not found or inactive.', 'wpvr' ) . '</p>';
                }
            } elseif ( $body_type === 'wc_product' ) {
                $product_id = ! empty( $body['productId'] ) ? absint( $body['productId'] ) : 0;
                if ( empty( $product_id ) ) {
                    $body_content = '<p>' . esc_html__( 'No WooCommerce product selected.', 'wpvr' ) . '</p>';
                } elseif ( class_exists( 'WooCommerce' ) && function_exists( 'wc_get_product' ) ) {
                    $product = wc_get_product( $product_id );
                    if ( is_object( $product ) ) {
                        $post_thumbnail_id = $product->get_image_id();
                        $woo_product_img   = $post_thumbnail_id ? wp_get_attachment_image( $post_thumbnail_id, 'medium' ) : '';
                        $product_permalink = esc_url( (string) $product->get_permalink() );
                        $product_title     = esc_html( (string) $product->get_title() );
                        $add_to_cart_btn   = function_exists( 'do_shortcode' ) ? do_shortcode( '[add_to_cart id="' . $product_id . '" style="border:none;padding:0;"]' ) : '';

                        ob_start();
                        ?>
                        <div class="wpvr-navbar-modal-product">
                            <?php if ( ! empty( $woo_product_img ) ) : ?>
                                <div class="wpvr-navbar-modal-product__image">
                                    <a href="<?php echo $product_permalink; ?>" target="_blank" rel="noopener noreferrer">
                                        <?php echo $woo_product_img; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                    </a>
                                </div>
                            <?php endif; ?>
                            <div class="wpvr-navbar-modal-product__details">
                                <a href="<?php echo $product_permalink; ?>" target="_blank" rel="noopener noreferrer" class="wpvr-navbar-modal-product__title">
                                    <h3><?php echo $product_title; ?></h3>
                                </a>
                                <div class="wpvr-navbar-modal-product__cart">
                                    <?php echo $add_to_cart_btn; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                                </div>
                            </div>
                        </div>
                        <?php
                        $body_content = ob_get_clean();
                    }
                }
                if ( empty( $body_content ) ) {
                    $body_content = '<p>' . esc_html__( 'Product not found or WooCommerce is inactive.', 'wpvr' ) . '</p>';
                }
            } else {
                $raw_body = (string) ( $body['content'] ?? NavbarDefaults::get( 'modal.body.content' ) );

                global $wp_embed;
                if ( isset( $wp_embed ) && is_object( $wp_embed ) ) {
                    $raw_body = $wp_embed->autoembed( $raw_body );
                    $raw_body = $wp_embed->run_shortcode( $raw_body );
                }
                if ( function_exists( 'do_shortcode' ) ) {
                    $raw_body = do_shortcode( $raw_body );
                }

                $body_content = TextOverlayContent::sanitize( $raw_body );
            }

            $body_html = sprintf(
                '<div class="wpvr-navbar-modal-body" style="padding:%s;color:%s;font-size:%.1fpx;">%s</div>',
                esc_attr( $pad_str ),
                esc_attr( $body_color ),
                $body_size,
                $body_content
            );

            // Footer markup
            $footer_html = '';
            if ( ! empty( $footer['enabled'] ) ) {
                $f_text       = esc_html( (string) ( $footer['text'] ?? NavbarDefaults::get( 'modal.footer.text' ) ) );
                $f_color      = esc_attr( CssColor::sanitize( $footer['textColor'] ?? NavbarDefaults::get( 'modal.footer.textColor' ), (string) NavbarDefaults::get( 'modal.footer.textColor' ) ) );
                $f_size       = max( 8, min( 28, (float) ( $footer['fontSize'] ?? NavbarDefaults::get( 'modal.footer.fontSize' ) ) ) );
                $f_align      = in_array( $footer['textAlign'] ?? '', [ 'left', 'center', 'right' ], true ) ? $footer['textAlign'] : NavbarDefaults::get( 'modal.footer.textAlign' );
                $f_show_close = ! isset( $footer['showClose'] ) || ! empty( $footer['showClose'] );
                $f_close_lbl  = esc_html( (string) ( $footer['closeButtonText'] ?? NavbarDefaults::get( 'modal.footer.closeButtonText' ) ) );
                $f_close_bg   = esc_attr( CssColor::sanitize( $footer['closeBgColor'] ?? NavbarDefaults::get( 'modal.footer.closeBgColor' ), (string) NavbarDefaults::get( 'modal.footer.closeBgColor' ) ) );
                $f_close_c    = CssColor::sanitize( $footer['closeTextColor'] ?? '', (string) NavbarDefaults::get( 'modal.footer.closeTextColor' ) );
                $f_close_rad  = max( 0, (int) ( $footer['closeBorderRadius'] ?? NavbarDefaults::get( 'modal.footer.closeBorderRadius' ) ) );

                $f_close_btn = $f_show_close
                    ? sprintf(
                        '<button type="button" class="wpvr-navbar-modal-footer-close-btn" style="background-color:%s;color:%s;border-radius:%dpx;">%s</button>',
                        $f_close_bg,
                        esc_attr( $f_close_c ),
                        $f_close_rad,
                        $f_close_lbl
                    )
                    : '';

                $footer_html = sprintf(
                    '<div class="wpvr-navbar-modal-footer">'
                    . '<span style="color:%s;font-size:%.1fpx;text-align:%s;flex:1;">%s</span>'
                    . '%s'
                    . '</div>',
                    $f_color,
                    $f_size,
                    esc_attr( $f_align ),
                    $f_text,
                    $f_close_btn
                );
            }

            $dialog_style = sprintf(
                'max-width:%s;max-height:%s;background-color:%s;-webkit-backdrop-filter:%s;backdrop-filter:%s;border-radius:%s;border:%s;--modal-speed:%dms;--modal-fade:%s;',
                $max_w,
                $max_h,
                esc_attr( $rgba_bg ),
                esc_attr( $backdrop_filter ),
                esc_attr( $backdrop_filter ),
                esc_attr( $rad_str ),
                esc_attr( $border_css ),
                $anim_speed,
                $fade_in_out ? '1' : '0'
            );

            $html .= sprintf(
                '<div id="%s" class="wpvr-navbar-modal-backdrop wpvr-navbar-modal--%s" data-scene-id="%s" data-modal-id="%s" data-close-backdrop="%s" data-speed="%d" style="display:none;">'
                . '<div class="wpvr-navbar-modal-dialog" role="dialog" aria-modal="true" tabindex="-1" %s data-max-w="%s" data-max-h="%s" style="%s">'
                . '%s%s%s'
                . '</div>'
                . '</div>',
                esc_attr( $modal_id ),
                esc_attr( $anim_type ),
                esc_attr( $scene_id ),
                esc_attr( $modal_id ),
                $close_on_backdrop ? '1' : '0',
                $anim_speed,
                $name_attr,
                esc_attr( $max_w ),
                esc_attr( $max_h ),
                $dialog_style,
                $header_html,
                $body_html,
                $footer_html
            );
        }

        return $html;
    }

    /**
     * Render scoped CSS styles for navigation bars.
     *
     * @param string $pano_id Panorama container ID.
     *
     * @return string CSS markup.
     */
    protected static function render_styles( string $pano_id ): string {
        return '<style type="text/css">
#' . esc_attr( $pano_id ) . ':not(.wpvr-panorama-loaded) .wpvr-frontend-navbars {
    display: none !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-frontend-navbars {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    pointer-events: none;
    z-index: 25 !important;
    overflow: hidden;
}
#' . esc_attr( $pano_id ) . ' .wpvr-frontend-navbar {
    position: absolute;
    z-index: 25;
    box-shadow: 0 8px 32px rgba(0, 0, 0, 0.28);
    user-select: none;
    -webkit-user-select: none;
    transition: opacity 0.2s ease, transform 0.2s ease;
    box-sizing: border-box;
    pointer-events: auto;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-items-group {
    box-sizing: border-box;
    scrollbar-width: none;
    -ms-overflow-style: none;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-items-group::-webkit-scrollbar {
    display: none;
}
/* Groups (NB-31): a group and its items tracks take their own size (shrinking
   when the bar is too small), so a logo stays next to the items and the row
   places the groups. */
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-groups > .wpvr-navbar-group:not([data-fixed]),
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-group > .wpvr-navbar-items-group,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-group > .wpvr-navbar-scroll {
    flex: 0 1 auto !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-groups[data-axis="left"] > .wpvr-navbar-group {
    width: 100%;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll-btn {
    position: absolute;
    z-index: 2;
    display: none;
    align-items: center;
    justify-content: center;
    width: 24px;
    height: 24px;
    padding: 0;
    margin: 0;
    border: 0;
    border-radius: 50%;
    font: 18px/1 sans-serif;
    cursor: pointer;
    box-shadow: 0 1px 4px rgba(0, 0, 0, 0.35);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="top"] .wpvr-navbar-scroll-btn {
    top: 50%;
    transform: translateY(-50%);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="top"] .wpvr-navbar-scroll-btn--start {
    left: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="top"] .wpvr-navbar-scroll-btn--end {
    right: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="left"] .wpvr-navbar-scroll-btn {
    left: 50%;
    transform: translateX(-50%);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="left"] .wpvr-navbar-scroll-btn--start {
    top: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="left"] .wpvr-navbar-scroll-btn--end {
    bottom: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-can-start] .wpvr-navbar-scroll-btn--start,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-can-end] .wpvr-navbar-scroll-btn--end {
    display: inline-flex;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="top"][data-can-start] > .wpvr-navbar-items-group {
    -webkit-mask-image: linear-gradient(to right, transparent 0, #000 24px);
    mask-image: linear-gradient(to right, transparent 0, #000 24px);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="top"][data-can-end] > .wpvr-navbar-items-group {
    -webkit-mask-image: linear-gradient(to left, transparent 0, #000 24px);
    mask-image: linear-gradient(to left, transparent 0, #000 24px);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="top"][data-can-start][data-can-end] > .wpvr-navbar-items-group {
    -webkit-mask-image: linear-gradient(to right, transparent 0, #000 24px, #000 calc(100% - 24px), transparent 100%);
    mask-image: linear-gradient(to right, transparent 0, #000 24px, #000 calc(100% - 24px), transparent 100%);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="left"][data-can-start] > .wpvr-navbar-items-group {
    -webkit-mask-image: linear-gradient(to bottom, transparent 0, #000 24px);
    mask-image: linear-gradient(to bottom, transparent 0, #000 24px);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="left"][data-can-end] > .wpvr-navbar-items-group {
    -webkit-mask-image: linear-gradient(to top, transparent 0, #000 24px);
    mask-image: linear-gradient(to top, transparent 0, #000 24px);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll[data-axis="left"][data-can-start][data-can-end] > .wpvr-navbar-items-group {
    -webkit-mask-image: linear-gradient(to bottom, transparent 0, #000 24px, #000 calc(100% - 24px), transparent 100%);
    mask-image: linear-gradient(to bottom, transparent 0, #000 24px, #000 calc(100% - 24px), transparent 100%);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more {
    position: relative;
    flex-shrink: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-items-group[data-axis="left"] .wpvr-navbar-more {
    width: 100%;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more-btn {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    white-space: nowrap;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-items-group[data-axis="left"] .wpvr-navbar-more-btn {
    width: 100%;
    justify-content: center;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more-caret {
    font-size: 0.75em;
    line-height: 1;
    transition: transform 0.15s ease;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more.is-open .wpvr-navbar-more-caret {
    transform: rotate(180deg);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more-panel {
    position: absolute;
    z-index: 60;
    display: none;
    flex-direction: column;
    min-width: 160px;
    max-width: 260px;
    max-height: 60vh;
    overflow-y: auto;
    padding: 6px;
    gap: 2px;
    border-radius: 10px;
    background-color: rgba(20, 16, 14, 0.96);
    -webkit-backdrop-filter: blur(14px);
    backdrop-filter: blur(14px);
    box-shadow: 0 12px 32px rgba(0, 0, 0, 0.4);
    box-sizing: border-box;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more.is-open .wpvr-navbar-more-panel {
    display: flex;
}
#' . esc_attr( $pano_id ) . ' .wpvr-frontend-navbar--top .wpvr-navbar-more-panel {
    top: calc(100% + 8px);
    right: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-frontend-navbar--left .wpvr-navbar-more-panel {
    left: calc(100% + 8px);
    top: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-more-panel .wpvr-navbar-btn {
    width: 100% !important;
    justify-content: flex-start !important;
    text-align: left !important;
    margin: 0 !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    color: var(--item-c, #ffffff);
    background-color: var(--item-bg, transparent);
    cursor: pointer;
    text-decoration: none;
    outline: none;
    white-space: nowrap;
    box-sizing: border-box;
    transition: background-color 0.15s ease, color 0.15s ease, transform 0.1s ease;
}
/* Keyboard focus ring (NB-25). Inset on items so scroll tracks and the More panel do not clip it. */
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-btn:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: -3px;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-scroll-btn:focus-visible,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-close-btn:focus-visible,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-footer-close-btn:focus-visible {
    outline: 2px solid currentColor;
    outline-offset: 2px;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-dialog:focus {
    outline: none;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-btn:hover {
    color: var(--item-hov-c, #38bdf8);
    background-color: var(--item-hov-bg, rgba(255, 255, 255, 0.15));
}
#' . esc_attr( $pano_id ) . ' .wpvr-frontend-navbar--left .wpvr-navbar-btn {
    width: 100%;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-backdrop {
    position: absolute;
    top: 0;
    left: 0;
    width: 100%;
    height: 100%;
    z-index: 40 !important;
    display: flex;
    align-items: center;
    justify-content: center;
    background-color: rgba(0, 0, 0, 0.55);
    opacity: 0;
    pointer-events: auto;
    box-sizing: border-box;
    transition: opacity var(--modal-speed, 300ms) ease;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-backdrop.is-active {
    opacity: 1;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-dialog {
    position: relative;
    display: flex;
    flex-direction: column;
    width: calc(100% - 32px);
    box-sizing: border-box;
    box-shadow: 0 20px 50px rgba(0, 0, 0, 0.5);
    overflow: hidden;
    cursor: default;
    text-align: left;
    transition: transform var(--modal-speed, 300ms) cubic-bezier(0.16, 1, 0.3, 1), opacity var(--modal-speed, 300ms) ease;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal--slide-top .wpvr-navbar-modal-dialog {
    transform: translateY(-70px);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal--slide-top.is-active .wpvr-navbar-modal-dialog {
    transform: translateY(0);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal--popup .wpvr-navbar-modal-dialog {
    transform: scale(0.85);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal--popup.is-active .wpvr-navbar-modal-dialog {
    transform: scale(1);
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-dialog[style*="--modal-fade:1"] {
    opacity: 0;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-backdrop.is-active .wpvr-navbar-modal-dialog[style*="--modal-fade:1"] {
    opacity: 1;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-dialog[style*="--modal-fade:0"] {
    opacity: 1;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-header {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 20px;
    border-bottom: 1px solid rgba(255, 255, 255, 0.12);
    box-sizing: border-box;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-close-btn {
    background: transparent;
    border: none;
    font-size: 24px;
    line-height: 1;
    cursor: pointer;
    padding: 0 4px;
    opacity: 0.8;
    transition: opacity 0.15s ease;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-close-btn:hover {
    opacity: 1;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body {
    flex: 1;
    overflow-y: auto;
    box-sizing: border-box;
    line-height: 1.6;
    text-align: left;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body iframe,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body video {
    max-width: 100%;
    box-sizing: border-box;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body img {
    max-width: 100%;
    height: auto;
    box-sizing: border-box;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-footer {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 12px 20px;
    border-top: 1px solid rgba(255, 255, 255, 0.12);
    box-sizing: border-box;
    gap: 12px;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-footer-close-btn {
    border: none;
    padding: 6px 14px;
    cursor: pointer;
    font-weight: 600;
    font-size: 13px;
    white-space: nowrap;
    transition: opacity 0.15s ease;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-footer-close-btn:hover {
    opacity: 0.85;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product {
    display: flex;
    flex-direction: row;
    align-items: center;
    gap: 18px;
    padding: 8px 0;
    box-sizing: border-box;
    text-align: left;
}
@media (max-width: 480px) {
    #' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product {
        flex-direction: column;
        align-items: flex-start;
    }
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__image {
    flex-shrink: 0;
    width: 110px;
    height: 110px;
    border-radius: 8px;
    overflow: hidden;
    background: rgba(255, 255, 255, 0.05);
    display: flex;
    align-items: center;
    justify-content: center;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__image img {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: cover;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__details {
    flex: 1;
    display: flex;
    flex-direction: column;
    gap: 8px;
    align-items: flex-start !important;
    text-align: left !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__title {
    color: inherit;
    text-decoration: none;
    text-align: left !important;
    align-self: flex-start !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__title h3 {
    margin: 0;
    font-size: 17px;
    color: #ffffff;
    line-height: 1.3;
    text-align: left !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__title:hover h3 {
    color: #38bdf8;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__cart {
    text-align: left !important;
    width: 100%;
    display: flex;
    justify-content: flex-start;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__cart .add_to_cart_inline,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product .add_to_cart_inline {
    border: none !important;
    padding: 0 !important;
    margin: 0 !important;
    background: transparent !important;
    box-shadow: none !important;
    display: flex !important;
    align-items: center !important;
    justify-content: flex-start !important;
    flex-wrap: wrap !important;
    gap: 14px !important;
    text-align: left !important;
    width: auto !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__cart .woocommerce-Price-amount {
    font-size: 16px !important;
    font-weight: 600 !important;
    color: #ffffff !important;
    display: inline-block !important;
    margin: 0 !important;
    text-align: left !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__cart .add_to_cart_button {
    background-color: #38bdf8 !important;
    color: #0f172a !important;
    font-weight: 600 !important;
    border-radius: 6px !important;
    padding: 8px 16px !important;
    display: inline-block !important;
    text-decoration: none !important;
    font-size: 13px !important;
    line-height: 1.4 !important;
    margin: 0 !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-product__cart .add_to_cart_button:hover {
    opacity: 0.9 !important;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body .fluentform {
    background: transparent !important;
    padding: 0 !important;
    margin: 0 !important;
    box-sizing: border-box !important;
    color: inherit;
    text-align: left;
    width: 100%;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body .fluentform form {
    background: transparent !important;
    padding: 0 !important;
    margin: 0 !important;
    width: 100%;
    box-sizing: border-box;
}
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body .fluentform .ff-el-form-check-label,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body .fluentform .ff-el-input--label label,
#' . esc_attr( $pano_id ) . ' .wpvr-navbar-modal-body .fluentform .ff-el-section-title {
    color: inherit !important;
    text-align: left !important;
}
</style>';
    }

    /**
     * Render companion script for scene switching and event handling.
     *
     * @param string $pano_id          Panorama container ID.
     * @param string $default_scene_id Default scene ID.
     *
     * @return string JS markup.
     */
    protected static function render_script( string $pano_id, string $default_scene_id, array $scene_ids = [] ): string {
        return '<script type="text/javascript">
(function() {
    var panoId = ' . wp_json_encode( $pano_id ) . ';
    var defaultSceneId = ' . wp_json_encode( $default_scene_id ) . ';
    var knownScenes = ' . wp_json_encode( array_values( array_map( 'strval', $scene_ids ) ) ) . ';

    function initNavbars() {
        var pano = document.getElementById(panoId);
        if (!pano) return;

        var wrap = document.getElementById("wpvr-navbars-" + panoId);
        if (wrap && wrap.parentNode !== pano) {
            pano.appendChild(wrap);
        }

        // Modal management
        var activeModals = [];

        function findParentModal(el) {
            while (el && el !== pano) {
                if (el.classList && el.classList.contains("wpvr-navbar-modal-backdrop")) {
                    return el;
                }
                el = el.parentNode;
            }
            return null;
        }

        function updateModalDimensions(modal) {
            if (!modal) return;
            var dialog = modal.querySelector(".wpvr-navbar-modal-dialog");
            if (!dialog) return;

            var maxWStr = dialog.getAttribute("data-max-w") || "80%";
            var maxHStr = dialog.getAttribute("data-max-h") || "85%";

            var pctW = parseFloat(maxWStr) || 80;
            var pctH = parseFloat(maxHStr) || 85;

            var panoRect = pano.getBoundingClientRect();
            if (panoRect && panoRect.width > 0 && panoRect.height > 0) {
                var computedMaxW = Math.round((pctW / 100) * panoRect.width);
                var computedMaxH = Math.round((pctH / 100) * panoRect.height);
                dialog.style.maxWidth = computedMaxW + "px";
                dialog.style.maxHeight = computedMaxH + "px";
            } else {
                dialog.style.maxWidth = maxWStr;
                dialog.style.maxHeight = maxHStr;
            }
        }

        // ── Keyboard focus helpers (NB-25) ──
        var FOCUSABLE = "a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), iframe, [tabindex]:not([tabindex=\"-1\"])";
        function isShown(el) {
            return !!(el && (el.offsetWidth || el.offsetHeight || el.getClientRects().length));
        }
        function focusablesIn(root) {
            var out = [];
            if (!root) return out;
            var all = root.querySelectorAll(FOCUSABLE);
            for (var i = 0; i < all.length; i++) {
                if (isShown(all[i])) out.push(all[i]);
            }
            return out;
        }
        function focusEl(el) {
            if (!el || typeof el.focus !== "function") return;
            try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); }
        }
        function isEscKey(e) {
            return e.key === "Escape" || e.key === "Esc" || e.keyCode === 27;
        }

        // Tab and Shift+Tab stay inside the open dialog.
        function trapTab(modal, e) {
            var dialog = modal.querySelector(".wpvr-navbar-modal-dialog");
            if (!dialog) return;
            var f = focusablesIn(dialog);
            if (!f.length) {
                e.preventDefault();
                focusEl(dialog);
                return;
            }
            var first = f[0];
            var last = f[f.length - 1];
            var ae = document.activeElement;
            if (e.shiftKey) {
                if (ae === first || ae === dialog || !dialog.contains(ae)) {
                    e.preventDefault();
                    focusEl(last);
                }
            } else if (ae === last || !dialog.contains(ae)) {
                e.preventDefault();
                focusEl(first);
            }
        }

        function openModalEl(modal, opener) {
            if (!modal) return;
            if (modal._closeTimer) {
                clearTimeout(modal._closeTimer);
                modal._closeTimer = null;
            }
            // Remember where focus goes back to: the trigger, or the More button
            // when the trigger sits in a More panel that may close meanwhile.
            if (opener) {
                var moreWrap = opener.closest ? opener.closest(".wpvr-navbar-more") : null;
                modal._wpvrOpener = opener;
                modal._wpvrMoreBtn = moreWrap ? moreWrap.querySelector(".wpvr-navbar-more-btn") : null;
            }
            updateModalDimensions(modal);
            modal.style.display = "flex";
            void modal.offsetWidth; // Force reflow for CSS transition
            modal.classList.add("is-active");
            if (activeModals.indexOf(modal) === -1) {
                activeModals.push(modal);
            }
            var dialog = modal.querySelector(".wpvr-navbar-modal-dialog");
            var inDialog = focusablesIn(dialog);
            focusEl(inDialog.length ? inDialog[0] : dialog);
        }

        function restoreModalFocus(modal) {
            var ae = document.activeElement;
            if (ae && ae !== document.body && ae !== pano && !modal.contains(ae)) {
                // Focus already moved somewhere else on purpose; leave it.
            } else {
                var back = modal._wpvrOpener;
                if (!back || !pano.contains(back) || !isShown(back)) back = modal._wpvrMoreBtn;
                if (!back || !pano.contains(back) || !isShown(back)) back = pano;
                focusEl(back);
            }
            modal._wpvrOpener = null;
            modal._wpvrMoreBtn = null;
        }

        function closeModalEl(modal) {
            if (!modal || !modal.classList.contains("is-active")) return;
            modal.classList.remove("is-active");
            restoreModalFocus(modal);
            var speed = parseInt(modal.getAttribute("data-speed"), 10) || 300;
            if (modal._closeTimer) {
                clearTimeout(modal._closeTimer);
            }
            var mediaEls = modal.querySelectorAll("video, audio");
            for (var vi = 0; vi < mediaEls.length; vi++) {
                try { mediaEls[vi].pause(); } catch(e) {}
            }
            var iframes = modal.querySelectorAll("iframe");
            for (var ifr = 0; ifr < iframes.length; ifr++) {
                try {
                    var currentSrc = iframes[ifr].getAttribute("src");
                    if (currentSrc) {
                        iframes[ifr].setAttribute("src", currentSrc);
                    }
                } catch(e) {}
            }
            modal._closeTimer = setTimeout(function() {
                modal.style.display = "none";
                modal._closeTimer = null;
                var idx = activeModals.indexOf(modal);
                if (idx > -1) activeModals.splice(idx, 1);
            }, speed);
        }

        function closeAllModals() {
            var openOnes = pano.querySelectorAll(".wpvr-navbar-modal-backdrop.is-active");
            for (var m = 0; m < openOnes.length; m++) {
                closeModalEl(openOnes[m]);
            }
        }

        // ── Responsive overflow ("More" menu) ──
        // Geometry-based fit test: sum the visible children and compare to the
        // allocated track. Independent of overflow mode / scrollWidth quirks.
        function groupFits(group, isLeft) {
            var avail = isLeft ? group.clientHeight : group.clientWidth;
            if (avail <= 0) return true;
            var gapStr = getComputedStyle(group).gap || "0";
            var gap = parseFloat(gapStr) || 0;
            var used = 0;
            var shown = 0;
            var kids = group.children;
            for (var i = 0; i < kids.length; i++) {
                if (kids[i].style.display === "none") continue;
                var cs = getComputedStyle(kids[i]);
                var box = isLeft
                    ? kids[i].offsetHeight + (parseFloat(cs.marginTop) || 0) + (parseFloat(cs.marginBottom) || 0)
                    : kids[i].offsetWidth + (parseFloat(cs.marginLeft) || 0) + (parseFloat(cs.marginRight) || 0);
                used += box + (shown > 0 ? gap : 0);
                shown++;
            }
            return used <= avail + 0.5;
        }

        // Groups (NB-31): a group showing a More keeps at least room for its More
        // buttons and logos, so a squeezed group cannot shrink under its own button
        // and overlap the next group. 0 when nothing is collapsed.
        function groupOf(track) {
            var p = track.parentElement;
            return p && p.classList.contains("wpvr-navbar-group") ? p : null;
        }
        function outerSize(el, isLeft) {
            var cs = getComputedStyle(el);
            return isLeft
                ? el.offsetHeight + (parseFloat(cs.marginTop) || 0) + (parseFloat(cs.marginBottom) || 0)
                : el.offsetWidth + (parseFloat(cs.marginLeft) || 0) + (parseFloat(cs.marginRight) || 0);
        }
        function reserveGroup(grp, isLeft) {
            var prop = isLeft ? "minHeight" : "minWidth";
            var gap = parseFloat(getComputedStyle(grp).gap) || 0;
            var collapsed = false;
            var size = 0;
            var n = 0;
            for (var k = 0; k < grp.children.length; k++) {
                var el = grp.children[k];
                var s = 0;
                if (el.classList.contains("wpvr-navbar-items-group")) {
                    var m = el.querySelector(":scope > .wpvr-navbar-more");
                    if (m && m.style.display !== "none") {
                        collapsed = true;
                        s = outerSize(m, isLeft);
                    }
                } else {
                    s = outerSize(el, isLeft);
                }
                if (s > 0) {
                    size += (n > 0 ? gap : 0) + s;
                    n++;
                }
            }
            grp.style[prop] = collapsed ? Math.ceil(size) + "px" : "0px";
        }

        function recalcGroupOverflow(group) {
            var more = group.querySelector(":scope > .wpvr-navbar-more");
            if (!more) return;
            var panel = more.querySelector(".wpvr-navbar-more-panel");
            if (!panel) return;
            var isLeft = group.getAttribute("data-axis") === "left";
            var grp = groupOf(group);
            if (grp) {
                // Release the room this track reserved before measuring; reserved again below.
                more.style.display = "none";
                reserveGroup(grp, isLeft);
            }
            fitGroup(group, more, panel, isLeft);
            if (grp) reserveGroup(grp, isLeft);
        }

        function fitGroup(group, more, panel, isLeft) {

            // Cache the original full item list (in source order) once.
            if (!group._wpvrItems) {
                group._wpvrItems = Array.prototype.slice.call( group.querySelectorAll(":scope > .wpvr-navbar-btn") );
            }
            var items = group._wpvrItems;

            // Reset: move every item back into the bar before the More button.
            for (var r = 0; r < items.length; r++) {
                group.insertBefore(items[r], more);
            }
            more.style.display = "none";
            more.classList.remove("is-open");
            more.querySelector(".wpvr-navbar-more-btn").setAttribute("aria-expanded", "false");

            // Nothing to collapse if it already fits or the bar is hidden (0 size).
            if (group.clientWidth <= 0 && group.clientHeight <= 0) return;
            if (groupFits(group, isLeft)) return;

            // Show the More button, then push items off the end until it fits.
            more.style.display = "";
            for (var i = items.length - 1; i >= 0; i--) {
                if (groupFits(group, isLeft)) break;
                panel.insertBefore(items[i], panel.firstChild);
            }

            // Everything fit after all — hide More again.
            if (panel.children.length === 0) {
                more.style.display = "none";
            }
        }

        // Scroll mode (NB-24): fades and arrows on a side that can scroll; the chosen
        // Item Position only while the items fit (an overflowing row starts at item 1).
        function recalcScrollTrack(wrap) {
            var track = wrap.querySelector(":scope > .wpvr-navbar-items-group");
            if (!track) return;
            var isLeft = wrap.getAttribute("data-axis") === "left";
            var size = isLeft ? track.clientHeight : track.clientWidth;
            if (size <= 0) return;
            var fits = groupFits(track, isLeft);
            track.style.justifyContent = fits ? (track.getAttribute("data-justify") || "flex-start") : "flex-start";
            var pos = isLeft ? track.scrollTop : track.scrollLeft;
            var max = (isLeft ? track.scrollHeight : track.scrollWidth) - size;
            var canStart = !fits && pos > 1;
            var canEnd = !fits && pos < max - 1;
            if (canStart) { wrap.setAttribute("data-can-start", ""); } else { wrap.removeAttribute("data-can-start"); }
            if (canEnd) { wrap.setAttribute("data-can-end", ""); } else { wrap.removeAttribute("data-can-end"); }
        }

        function bindScrollTrack(wrap) {
            if (wrap._wpvrScrollBound) return;
            wrap._wpvrScrollBound = true;
            var track = wrap.querySelector(":scope > .wpvr-navbar-items-group");
            if (!track) return;
            var isLeft = wrap.getAttribute("data-axis") === "left";
            track.addEventListener("scroll", function() { recalcScrollTrack(wrap); }, { passive: true });
            var btns = wrap.querySelectorAll(":scope > .wpvr-navbar-scroll-btn");
            for (var bi = 0; bi < btns.length; bi++) {
                btns[bi].addEventListener("click", function(e) {
                    e.stopPropagation();
                    e.preventDefault();
                    var dir = this.classList.contains("wpvr-navbar-scroll-btn--start") ? -1 : 1;
                    var step = Math.round((isLeft ? track.clientHeight : track.clientWidth) * 0.8) * dir;
                    if (typeof track.scrollBy === "function") {
                        track.scrollBy(isLeft ? { top: step, behavior: "smooth" } : { left: step, behavior: "smooth" });
                    } else if (isLeft) {
                        track.scrollTop += step;
                    } else {
                        track.scrollLeft += step;
                    }
                });
            }
            if (!isLeft) {
                // A vertical mouse wheel moves a top bar sideways while it can still move;
                // at either end the page scrolls as usual.
                track.addEventListener("wheel", function(e) {
                    if (Math.abs(e.deltaY) <= Math.abs(e.deltaX)) return;
                    var maxLeft = track.scrollWidth - track.clientWidth;
                    if (maxLeft <= 1) return;
                    var dy = e.deltaY * (e.deltaMode === 1 ? 16 : (e.deltaMode === 2 ? track.clientWidth : 1));
                    if ((dy > 0 && track.scrollLeft < maxLeft - 1) || (dy < 0 && track.scrollLeft > 1)) {
                        e.preventDefault();
                        track.scrollLeft += dy;
                    }
                }, { passive: false });
            }
            if (typeof ResizeObserver !== "undefined") {
                var ro = new ResizeObserver(function() { recalcScrollTrack(wrap); });
                ro.observe(track);
                // Items too: a late font load can change their size while the track keeps its own.
                Array.prototype.forEach.call(track.children, function(el) { ro.observe(el); });
            }
        }

        function recalcNavbarScroll(navbar) {
            var wraps = navbar.querySelectorAll(".wpvr-navbar-scroll");
            for (var w = 0; w < wraps.length; w++) {
                bindScrollTrack(wraps[w]);
                recalcScrollTrack(wraps[w]);
            }
        }

        function recalcNavbarOverflow(navbar) {
            recalcNavbarScroll(navbar);
            // Last track first, then a second pass: the room one group reserves for
            // its More changes the space the other groups get (NB-31).
            var groups = navbar.querySelectorAll(".wpvr-navbar-items-group[data-overflow=more]");
            var passes = 2;
            for (var pass = 0; pass < passes; pass++) {
                for (var g = groups.length - 1; g >= 0; g--) {
                    recalcGroupOverflow(groups[g]);
                }
            }
        }

        function recalcAllVisibleOverflow() {
            var navbars = pano.querySelectorAll(".wpvr-frontend-navbar");
            for (var i = 0; i < navbars.length; i++) {
                if (navbars[i].style.display !== "none") {
                    recalcNavbarOverflow(navbars[i]);
                }
            }
        }

        function closeMorePanel(wrap) {
            wrap.classList.remove("is-open");
            var b = wrap.querySelector(".wpvr-navbar-more-btn");
            if (b) b.setAttribute("aria-expanded", "false");
        }

        function moreItems(wrap) {
            var panel = wrap.querySelector(".wpvr-navbar-more-panel");
            var out = [];
            if (!panel) return out;
            var kids = panel.querySelectorAll(":scope > .wpvr-navbar-btn");
            for (var i = 0; i < kids.length; i++) {
                if (isShown(kids[i])) out.push(kids[i]);
            }
            return out;
        }

        function closeAllMorePanels() {
            var opened = pano.querySelectorAll(".wpvr-navbar-more.is-open");
            for (var o = 0; o < opened.length; o++) {
                opened[o].classList.remove("is-open");
                var b = opened[o].querySelector(".wpvr-navbar-more-btn");
                if (b) b.setAttribute("aria-expanded", "false");
            }
        }

        function syncNavbars(activeSceneId) {
            if (!activeSceneId) return;
            closeAllModals();
            closeAllMorePanels();
            var navbars = pano.querySelectorAll(".wpvr-frontend-navbar");
            for (var i = 0; i < navbars.length; i++) {
                var scId = navbars[i].getAttribute("data-scene-id");
                var show = (scId === activeSceneId);
                navbars[i].style.display = show ? "flex" : "none";
                if (show) {
                    (function(nb) {
                        requestAnimationFrame(function() { recalcNavbarOverflow(nb); });
                    })(navbars[i]);
                }
            }
            // Focus left on an item of a navbar that just hid falls back to the panorama (NB-25).
            var ae = document.activeElement;
            if (ae && ae !== pano && pano.contains(ae) && !isShown(ae)) {
                focusEl(pano);
            }
        }

        // Prevent dragging panorama when interacting with navbar
        var stopEvents = ["mousedown", "pointerdown", "touchstart", "touchmove", "wheel", "dblclick"];
        var stopFn = function(e) { e.stopPropagation(); };
        var navbars = pano.querySelectorAll(".wpvr-frontend-navbar");
        // Keys pressed in the navbar stay out of Pannellum (no arrow-key panning while an item
        // has focus). Esc still reaches it, for leaving fullscreen, unless a More panel used it (NB-25).
        var stopKeyFn = function(e) {
            if (isEscKey(e) && !this.querySelector(".wpvr-navbar-more.is-open")) return;
            e.stopPropagation();
        };
        for (var n = 0; n < navbars.length; n++) {
            for (var s = 0; s < stopEvents.length; s++) {
                navbars[n].addEventListener(stopEvents[s], stopFn, { passive: stopEvents[s].indexOf("touch") === 0 || stopEvents[s] === "wheel" });
            }
            navbars[n].addEventListener("keydown", stopKeyFn);
        }

        // Handle scene switch button clicks
        var sceneButtons = pano.querySelectorAll(".wpvr-navbar-btn--scene");
        for (var b = 0; b < sceneButtons.length; b++) {
            sceneButtons[b].addEventListener("click", function(e) {
                e.stopPropagation();
                e.preventDefault();
                var targetScene = this.getAttribute("data-target-scene");
                // Only open scenes of this tour; an unknown id would hide every navbar (NB-27).
                if (!targetScene || (knownScenes.length && knownScenes.indexOf(targetScene) === -1)) return;

                var viewer = (window.wpvrViewers && window.wpvrViewers[panoId])
                    || window["panoshow" + panoId.replace(/^pano/, "")]
                    || window["panoshow"];

                if (viewer && typeof viewer.loadScene === "function") {
                    viewer.loadScene(targetScene);
                }
                syncNavbars(targetScene);
            });
        }

        // Prevent Pannellum dragging on link clicks
        var linkButtons = pano.querySelectorAll(".wpvr-navbar-btn--link");
        for (var l = 0; l < linkButtons.length; l++) {
            linkButtons[l].addEventListener("click", function(e) {
                e.stopPropagation();
            });
        }

        // Modal triggers and backdrop stop events
        var modals = pano.querySelectorAll(".wpvr-navbar-modal-backdrop");
        for (var mi = 0; mi < modals.length; mi++) {
            var mod = modals[mi];
            for (var ms = 0; ms < stopEvents.length; ms++) {
                mod.addEventListener(stopEvents[ms], stopFn, { passive: stopEvents[ms].indexOf("touch") === 0 || stopEvents[ms] === "wheel" });
            }

            // Keyboard inside a popup (NB-25): Esc closes this popup only, Tab stays inside,
            // and no key reaches Pannellum (form fields in the body can be typed in).
            mod.addEventListener("keydown", function(e) {
                e.stopPropagation();
                if (isEscKey(e)) {
                    e.preventDefault();
                    closeModalEl(this);
                } else if (e.key === "Tab" || e.keyCode === 9) {
                    trapTab(this, e);
                }
            });

            // Backdrop click handler
            mod.addEventListener("click", function(e) {
                if (this.getAttribute("data-close-backdrop") === "1" && e.target === this) {
                    closeModalEl(this);
                }
            });

            // Close buttons inside modal (header and footer)
            var closeBtns = mod.querySelectorAll(".wpvr-navbar-modal-close-btn, .wpvr-navbar-modal-footer-close-btn");
            for (var cb = 0; cb < closeBtns.length; cb++) {
                closeBtns[cb].addEventListener("click", function(e) {
                    e.stopPropagation();
                    e.preventDefault();
                    var pModal = findParentModal(this);
                    if (pModal) closeModalEl(pModal);
                });
            }
        }

        // Modal trigger buttons
        var modalButtons = pano.querySelectorAll(".wpvr-navbar-btn--modal");
        for (var mb = 0; mb < modalButtons.length; mb++) {
            modalButtons[mb].addEventListener("click", function(e) {
                e.stopPropagation();
                e.preventDefault();
                var targetModalId = this.getAttribute("data-modal-target");
                if (!targetModalId) return;
                var targetModal = pano.querySelector("#" + targetModalId);
                if (targetModal) {
                    openModalEl(targetModal, this);
                }
            });
        }

        // "More" overflow menu: a disclosure button plus arrow keys inside the panel (NB-25)
        function openMorePanel(wrap, focusFirst) {
            closeAllMorePanels();
            wrap.classList.add("is-open");
            wrap.querySelector(".wpvr-navbar-more-btn").setAttribute("aria-expanded", "true");
            if (focusFirst) {
                var its = moreItems(wrap);
                if (its.length) focusEl(its[0]);
            }
        }

        var moreButtons = pano.querySelectorAll(".wpvr-navbar-more-btn");
        for (var mo = 0; mo < moreButtons.length; mo++) {
            var moreWrapEl = moreButtons[mo].parentNode;
            var morePanelEl = moreWrapEl.querySelector(".wpvr-navbar-more-panel");
            if (morePanelEl) {
                morePanelEl.id = "wpvr-more-" + panoId + "-" + mo;
                moreButtons[mo].setAttribute("aria-controls", morePanelEl.id);
            }

            moreButtons[mo].addEventListener("click", function(e) {
                e.stopPropagation();
                e.preventDefault();
                var wrap = this.parentNode;
                if (wrap.classList.contains("is-open")) {
                    closeMorePanel(wrap);
                } else {
                    // detail 0 = activated by Enter or Space: move focus into the panel.
                    openMorePanel(wrap, e.detail === 0);
                }
            });

            moreButtons[mo].addEventListener("keydown", function(e) {
                var wrap = this.parentNode;
                var isLeftBar = !!(wrap.closest && wrap.closest(".wpvr-frontend-navbar--left"));
                if (e.key === "ArrowDown" || (isLeftBar && e.key === "ArrowRight")) {
                    e.preventDefault();
                    e.stopPropagation();
                    openMorePanel(wrap, true);
                } else if (isEscKey(e) && wrap.classList.contains("is-open")) {
                    e.preventDefault();
                    e.stopPropagation();
                    closeMorePanel(wrap);
                }
            });

            if (morePanelEl) {
                morePanelEl.addEventListener("keydown", function(e) {
                    var wrap = this.parentNode;
                    var its = moreItems(wrap);
                    var idx = its.indexOf(document.activeElement);
                    var to = -1;
                    if (e.key === "ArrowDown") {
                        to = idx < 0 || idx >= its.length - 1 ? 0 : idx + 1;
                    } else if (e.key === "ArrowUp") {
                        to = idx <= 0 ? its.length - 1 : idx - 1;
                    } else if (e.key === "Home") {
                        to = 0;
                    } else if (e.key === "End") {
                        to = its.length - 1;
                    } else if (isEscKey(e)) {
                        e.preventDefault();
                        e.stopPropagation();
                        closeMorePanel(wrap);
                        focusEl(wrap.querySelector(".wpvr-navbar-more-btn"));
                        return;
                    } else {
                        return;
                    }
                    e.preventDefault();
                    e.stopPropagation();
                    if (to >= 0 && its[to]) focusEl(its[to]);
                });
            }

            // Tabbing (or moving focus any other way) out of the More block closes its panel.
            moreWrapEl.addEventListener("focusout", function(e) {
                var next = e.relatedTarget;
                if (next && this.classList.contains("is-open") && !this.contains(next)) {
                    closeMorePanel(this);
                }
            });
        }

        // Selecting an item inside a More panel closes it
        pano.addEventListener("click", function(e) {
            var panel = e.target.closest ? e.target.closest(".wpvr-navbar-more-panel") : null;
            if (panel && e.target.closest(".wpvr-navbar-btn")) {
                closeAllMorePanels();
            } else if (!e.target.closest || !e.target.closest(".wpvr-navbar-more")) {
                closeAllMorePanels();
            }
        });
        document.addEventListener("click", function(e) {
            if (!e.target.closest || !e.target.closest("#wpvr-navbars-" + panoId)) {
                closeAllMorePanels();
            }
        });

        // Escape key to dismiss open modals
        document.addEventListener("keydown", function(e) {
            if (e.key === "Escape" || e.keyCode === 27) {
                closeAllModals();
            }
        });

        // Dynamic modal dimension updates on tour resize
        function handleModalResize() {
            for (var mr = 0; mr < activeModals.length; mr++) {
                updateModalDimensions(activeModals[mr]);
            }
        }

        var overflowRaf = null;
        function handleOverflowResize() {
            if (overflowRaf) cancelAnimationFrame(overflowRaf);
            overflowRaf = requestAnimationFrame(function() {
                overflowRaf = null;
                recalcAllVisibleOverflow();
            });
        }

        window.addEventListener("resize", function() {
            handleModalResize();
            handleOverflowResize();
        });

        if (typeof ResizeObserver !== "undefined") {
            var ro = new ResizeObserver(function() {
                handleModalResize();
                handleOverflowResize();
            });
            ro.observe(pano);
        }

        // Attach to viewer scene change events
        function handleSceneChange(scId) {
            var targetId = scId;
            if (!targetId || typeof targetId !== "string") {
                var v = (window.wpvrViewers && window.wpvrViewers[panoId])
                    || window["panoshow" + panoId.replace(/^pano/, "")]
                    || window["panoshow"];
                if (v && typeof v.getScene === "function") {
                    targetId = v.getScene();
                }
            }
            if (targetId) {
                syncNavbars(targetId);
            }
        }

        function markLoadedAndSync(scId) {
            var p = document.getElementById(panoId);
            if (p) {
                p.classList.add("wpvr-panorama-loaded");
            }
            if (scId) {
                handleSceneChange(scId);
            }
        }

        function attachViewer(viewer) {
            if (!viewer || viewer._wpvrNavbarBound) return;
            viewer._wpvrNavbarBound = true;
            viewer.on("scenechange", function(newSceneId) {
                handleSceneChange(newSceneId);
            });
            viewer.on("load", function() {
                var cur = viewer.getScene ? viewer.getScene() : null;
                markLoadedAndSync(cur);
            });
            if (typeof viewer.isLoaded === "function" && viewer.isLoaded()) {
                var curScene = viewer.getScene ? viewer.getScene() : null;
                markLoadedAndSync(curScene);
            }
        }

        if (window.wpvrViewers && window.wpvrViewers[panoId]) {
            attachViewer(window.wpvrViewers[panoId]);
        }

        document.addEventListener("wpvr:viewer-ready", function(e) {
            if (e.detail && e.detail.containerId === panoId && e.detail.viewer) {
                attachViewer(e.detail.viewer);
            }
        });

        if (window.jQuery) {
            window.jQuery(document).on("wpvr_scene_changed", function(e, scId) {
                handleSceneChange(scId);
            });
        }

        var attempts = 0;
        var checkInterval = setInterval(function() {
            attempts++;
            var p = document.getElementById(panoId);
            if (p) {
                var w = document.getElementById("wpvr-navbars-" + panoId);
                if (w && w.parentNode !== p) {
                    p.appendChild(w);
                }
            }
            var v = (window.wpvrViewers && window.wpvrViewers[panoId])
                || window["panoshow" + panoId.replace(/^pano/, "")]
                || window["panoshow"];
            if (v && typeof v.getScene === "function") {
                attachViewer(v);
                clearInterval(checkInterval);
            } else if (attempts > 50) {
                clearInterval(checkInterval);
            }
        }, 100);

        syncNavbars(defaultSceneId);
    }

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", initNavbars);
    } else {
        initNavbars();
    }
})();
</script>';
    }
}
