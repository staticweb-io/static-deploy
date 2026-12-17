<?php

namespace StaticDeploy;

class DetectWPIncludesAssets {

    /**
     * Detect assets within wp-includes path
     *
     * @return \Iterator<PathInfo>
     * @throw StaticDeployException
     */
    public static function detect(
        FileFiltering $filtering,
    ): \Iterator {
        if ( STATIC_DEPLOY_DEBUG ) {
            WsLog::d( 'Detecting assets within wp-includes path' );
        }

        $includes_path = SiteInfo::getPath( 'includes' );
        $includes_url_path = SiteInfo::getUrlPath( 'includes' );

        if ( is_dir( $includes_path ) ) {
            $iterator = $filtering->crawlableFiles( $includes_path );

            foreach ( $iterator as $filename => $file_object ) {
                // Standardise all paths to use / (Windows support)
                $filename = str_replace( '\\', '/', $filename );

                yield new PathInfo(
                    str_replace( $includes_path, $includes_url_path, $filename ),
                    filename: $filename,
                );
            }
        }
    }
}
