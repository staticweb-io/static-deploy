<?php declare(strict_types=1);

namespace StaticDeploy;

use PHPUnit\Framework\TestCase;

/**
 * Plugin and wp-includes assets are detected by their paths
 * even when their URLs have a different scheme or host than
 * the home URL, such as when siteurl uses https and home uses http.
 */
final class DetectAssetURLsTest extends TestCase {

    use ITTrait;

    public function testAssetURLsWithDifferentSchemeThanHome(): void {
        $this->installStringPlugin(
            'sd-https-asset-urls',
            '<?php
            /* Plugin Name: HTTPS Asset URLs */
            $https = fn( string $url ): string => set_url_scheme( $url, "https" );
            add_filter( "includes_url", $https );
            add_filter( "plugins_url", $https );'
        );
        file_put_contents(
            ITEnv::getPluginsDir() . '/sd-https-asset-urls/style.css',
            'body {}'
        );

        $this->pluginCli( [ 'detect' ] );

        $lines = $this->pluginCli( [ 'detected-files', 'list' ] )['output'];
        $this->assertContains( '/wp-content/plugins/sd-https-asset-urls/style.css', $lines );
        $this->assertContains( '/wp-includes/js/jquery/jquery.min.js', $lines );
        $this->assertSame( [], preg_grep( '#://#', $lines ) );
    }
}
