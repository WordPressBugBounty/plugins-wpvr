<?php

namespace RexTheme\WPVR\Content;

/**
 * Navbar groups (NB-31).
 *
 * Every navbar holds one or more named groups ( `groups` = [ { id, name } ] )
 * and each item names its group in `groupId`. The groups sit in one row (one
 * column on a left bar), placed by the navbar's `groupAlignment`: start, center,
 * end or space-between. A Branding item ( type `branding`, settings in `branding` ) is
 * the logo.
 *
 * to_groups() turns the older shapes (one items row with `itemPosition` and a
 * navbar-level `branding`, the NB-30 zones, or groups with a per-group
 * `alignment`) into this one, so the renderer and the REST sanitizer read one
 * shape. Mirrors app/utils/navbarGroups.js.
 */
final class NavbarGroups {

    const GROUP_ALIGNMENTS = [ 'start', 'center', 'end', 'space-between' ];

    // Placement of the pre-NB-31 zones and of NB-31's first per-group alignment.
    const ALIGNMENTS = [ 'start', 'center', 'end' ];

    const NAME_MAX = 60;

    const ITEM_ALIGNMENTS = [ 'start', 'center', 'end' ];

    /**
     * A group's width: 'auto', or a whole percent clamped to 10–100.
     *
     * @param mixed $value Raw width.
     *
     * @return string|int
     */
    public static function group_width( $value ) {
        if ( 'auto' === $value || null === $value || '' === $value || is_bool( $value ) || ! is_numeric( $value ) ) {
            return 'auto';
        }
        return max( 10, min( 100, (int) round( (float) $value ) ) );
    }

    const LEGACY_KEYS = [ 'layoutMode', 'itemPosition', 'branding' ];

    /**
     * @return int Most groups a navbar keeps.
     */
    public static function max_groups() {
        return (int) NavbarDefaults::get( 'limits.groups', 10 );
    }

    /**
     * @param mixed $item Navbar item.
     *
     * @return bool
     */
    public static function is_branding_item( $item ) {
        return is_array( $item ) && ( $item['type'] ?? '' ) === 'branding';
    }

    /**
     * A group's name, or "Group N" when it has none.
     *
     * @param mixed $group Group.
     * @param int   $index Its position (0-based).
     *
     * @return string
     */
    public static function group_name( $group, $index ) {
        $name = is_array( $group ) && is_string( $group['name'] ?? null ) ? trim( sanitize_text_field( $group['name'] ) ) : '';
        return '' !== $name ? $name : 'Group ' . ( $index + 1 );
    }

    /**
     * Valid groups: unique non-empty ids, a name, at most max_groups().
     *
     * @param mixed $groups Raw groups.
     *
     * @return array
     */
    public static function clean_groups( $groups ) {
        $out  = [];
        $seen = [];
        if ( ! is_array( $groups ) ) {
            return $out;
        }
        $i = 0;
        foreach ( $groups as $g ) {
            $i++;
            if ( ! is_array( $g ) || count( $out ) >= self::max_groups() ) {
                continue;
            }
            $id = isset( $g['id'] ) && is_string( $g['id'] ) ? sanitize_text_field( $g['id'] ) : '';
            if ( '' === $id ) {
                $id = 'g' . $i;
            }
            while ( isset( $seen[ $id ] ) ) {
                $id .= '_';
            }
            $seen[ $id ] = true;
            $out[]       = [
                'id'        => $id,
                'name'      => function_exists( 'mb_substr' ) ? mb_substr( self::group_name( $g, count( $out ) ), 0, self::NAME_MAX ) : substr( self::group_name( $g, count( $out ) ), 0, self::NAME_MAX ),
                'width'     => self::group_width( $g['width'] ?? 'auto' ),
                'itemAlign' => in_array( $g['itemAlign'] ?? '', self::ITEM_ALIGNMENTS, true ) ? $g['itemAlign'] : 'start',
            ];
        }
        return $out;
    }

    /**
     * Groups that carry a per-group `alignment` (NB-31's first version): ordered
     * by their old slot (start, center, end), and one alignment for all.
     *
     * @param array $groups Raw groups.
     *
     * @return array { groups, groupAlignment }
     */
    private static function convert_slot_groups( array $groups ) {
        $ordered = [];
        $used    = [];
        foreach ( self::ALIGNMENTS as $slot ) {
            foreach ( $groups as $g ) {
                $g_slot = in_array( $g['alignment'] ?? '', self::ALIGNMENTS, true ) ? $g['alignment'] : 'center';
                if ( $g_slot === $slot ) {
                    $ordered[]      = $g;
                    $used[ $slot ] = true;
                }
            }
        }
        $alignment = 'start';
        if ( count( $used ) > 1 ) {
            $alignment = 'space-between';
        } elseif ( isset( $used['end'] ) ) {
            $alignment = 'end';
        } elseif ( isset( $used['center'] ) ) {
            $alignment = 'center';
        }
        return [
            'groups'         => $ordered,
            'groupAlignment' => $alignment,
        ];
    }

    /**
     * The navbar in the groups shape: `groups` valid, `groupAlignment` known, every
     * item's `groupId` naming one of the groups, no `layoutMode` / `itemPosition` /
     * navbar `branding` / item `zone` / group `alignment`.
     *
     * @param array $nav Navbar.
     *
     * @return array
     */
    public static function to_groups( array $nav ) {
        $raw_groups = is_array( $nav['groups'] ?? null ) ? array_values( array_filter( $nav['groups'], 'is_array' ) ) : [];
        $alignment  = $nav['groupAlignment'] ?? '';
        $items      = array_values( array_filter( is_array( $nav['items'] ?? null ) ? $nav['items'] : [], 'is_array' ) );

        if ( ! in_array( $alignment, self::GROUP_ALIGNMENTS, true ) && ! empty( array_filter( $raw_groups, function ( $g ) { return isset( $g['alignment'] ); } ) ) ) {
            $converted  = self::convert_slot_groups( $raw_groups );
            $raw_groups = $converted['groups'];
            $alignment  = $converted['groupAlignment'];
        }
        $groups = self::clean_groups( $raw_groups );

        if ( empty( $groups ) ) {
            $converted = self::convert_legacy( $nav, $items );
            $groups    = self::clean_groups( $converted['groups'] );
            $items     = $converted['items'];
            $alignment = $converted['groupAlignment'];
        }
        if ( ! in_array( $alignment, self::GROUP_ALIGNMENTS, true ) ) {
            $alignment = (string) NavbarDefaults::get( 'navbar.groupAlignment', 'start' );
        }

        $ids = array_column( $groups, 'id' );
        foreach ( $items as $k => $it ) {
            unset( $items[ $k ]['zone'] );
            if ( ! in_array( $it['groupId'] ?? '', $ids, true ) ) {
                $items[ $k ]['groupId'] = $ids[0];
            }
        }

        foreach ( self::LEGACY_KEYS as $key ) {
            unset( $nav[ $key ] );
        }
        $nav['groups']         = $groups;
        $nav['groupAlignment'] = $alignment;
        $nav['items']          = $items;
        return $nav;
    }

    /**
     * Groups from an old navbar (no `groups`). See the NB-31 plan §2.4.
     *
     * @param array $nav   Navbar.
     * @param array $items Its items (arrays only).
     *
     * @return array { groups, items }
     */
    private static function convert_legacy( array $nav, array $items ) {
        $is_left   = ( $nav['position'] ?? '' ) === 'left' || ( $nav['template'] ?? '' ) === 'left';
        $raw_brand = is_array( $nav['branding'] ?? null ) ? $nav['branding'] : null;
        $has_brand = null !== $raw_brand && ! empty( $raw_brand['enabled'] ) && $raw_brand['enabled'] !== 'false';
        $brand_pos = in_array( $raw_brand['position'] ?? '', self::ALIGNMENTS, true ) ? $raw_brand['position'] : 'start';
        $brand_id  = ( isset( $nav['id'] ) && '' !== (string) $nav['id'] ? (string) $nav['id'] : 'nav' ) . '_brand';

        $group_of    = []; // item index → group id
        $brand_group = null;
        $brand_first = true;

        if ( ( $nav['layoutMode'] ?? '' ) === 'zones' ) {
            $brand_group = $has_brand ? 'g_' . $brand_pos : null;
            $brand_first = ( $raw_brand['zoneOrder'] ?? '' ) !== 'last';
            $used        = [];
            foreach ( $items as $i => $it ) {
                $zone           = in_array( $it['zone'] ?? '', self::ALIGNMENTS, true ) ? $it['zone'] : 'start';
                $group_of[ $i ] = 'g_' . $zone;
                $used[ $zone ]  = true;
            }
            $slot_groups = [];
            foreach ( self::ALIGNMENTS as $zone ) {
                if ( isset( $used[ $zone ] ) || $brand_group === 'g_' . $zone ) {
                    $slot_groups[] = [ 'id' => 'g_' . $zone, 'alignment' => $zone ];
                }
            }
        } else {
            // Space between in one row → start (as NB-30 D4).
            $align = in_array( $nav['itemPosition'] ?? '', [ 'center', 'end' ], true ) ? $nav['itemPosition'] : 'start';
            // A centred logo split the items in halves on a top bar (NB-16).
            $split = $has_brand && 'center' === $brand_pos && ! $is_left && ! empty( $items );
            if ( $split ) {
                $half   = (int) ceil( count( $items ) / 2 );
                $slot_groups = [ [ 'id' => 'g_start', 'alignment' => 'start' ], [ 'id' => 'g_center', 'alignment' => 'center' ] ];
                if ( count( $items ) > $half ) {
                    $slot_groups[] = [ 'id' => 'g_end', 'alignment' => 'end' ];
                }
                foreach ( $items as $i => $it ) {
                    $group_of[ $i ] = $i < $half ? 'g_start' : 'g_end';
                }
                $brand_group = 'g_center';
            } else {
                $slot_groups = [ [ 'id' => 'g1', 'alignment' => $align ] ];
                foreach ( $items as $i => $it ) {
                    $group_of[ $i ] = 'g1';
                }
                $brand_group = $has_brand ? 'g1' : null;
                $brand_first = 'end' !== $brand_pos;
            }
        }

        if ( empty( $slot_groups ) ) {
            $groups    = self::clean_groups( NavbarDefaults::get( 'navbar.groups' ) );
            $alignment = (string) NavbarDefaults::get( 'navbar.groupAlignment', 'start' );
            if ( empty( $groups ) ) {
                $groups = [ [ 'id' => 'g1', 'name' => 'Group 1' ] ];
            }
        } else {
            $converted = self::convert_slot_groups( $slot_groups );
            $alignment = $converted['groupAlignment'];
            $groups    = [];
            foreach ( $converted['groups'] as $i => $g ) {
                $groups[] = [ 'id' => $g['id'], 'name' => 'Group ' . ( $i + 1 ) ];
            }
        }

        foreach ( $items as $i => $it ) {
            $items[ $i ]['groupId'] = $group_of[ $i ] ?? $groups[0]['id'];
        }

        if ( null !== $brand_group ) {
            $brand = $raw_brand;
            unset( $brand['enabled'], $brand['position'], $brand['zoneOrder'] );
            $brand_item = [
                'id'      => $brand_id,
                'label'   => 'Logo',
                'type'    => 'branding',
                'groupId' => $brand_group,
                'branding' => $brand,
            ];
            $at = -1;
            foreach ( $items as $i => $it ) {
                if ( $it['groupId'] === $brand_group && ( $at < 0 || ! $brand_first ) ) {
                    $at = $brand_first ? $i : $i + 1;
                }
            }
            if ( $at < 0 ) {
                $at = count( $items );
            }
            array_splice( $items, $at, 0, [ $brand_item ] );
        }

        return [
            'groups'         => $groups,
            'items'          => $items,
            'groupAlignment' => $alignment,
        ];
    }
}
