<?php

namespace StaticDeploy;

class DetectCustomPostTypeURLs {

    /**
     * Detect Custom Post Type URLs
     *
     * @return \Iterator<PathInfo>
     */
    public static function detect(): \Iterator {
        if ( STATIC_DEPLOY_DEBUG ) {
            WsLog::d( 'Detecting custom post type URLs' );
        }

        global $wpdb;

        // Not those of post types that no plugin registers now, such as
        // a removed plugin's, which have no permalink
        $post_types = array_values(
            array_diff(
                get_post_types(),
                [ 'nav_menu_item', 'revision', 'wp_navigation' ]
            )
        );
        if ( $post_types === [] ) {
            return;
        }

        // phpcs:ignore WordPress.DB.DirectDatabaseQuery
        $post_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND post_type IN ("
                    . implode( ',', array_fill( 0, count( $post_types ), '%s' ) )
                    . ')',
                $post_types
            )
        );

        foreach ( $post_ids as $post_id ) {
            $permalink = get_post_permalink( $post_id );

            if ( ! is_string( $permalink ) ) {
                continue;
            }

            if ( str_contains( $permalink, '?post_type' ) ) {
                continue;
            }

            $url = URLHelper::makeAbsolutePath( $permalink );

            if ( $url->getQuery() !== '' ) {
                if ( STATIC_DEPLOY_DEBUG ) {
                    WsLog::d( 'Skipping detected URL with query string: ' . $url->write() );
                }
                continue;
            }

            yield new PathInfo( $url );
        }
    }
}
