<?php declare(strict_types=1);

namespace StaticDeploy;

use PHPUnit\Framework\TestCase;

final class CrawlTest extends TestCase {

    use ITTrait;

    public function testIndexCrawl(): void
    {
        $this->pluginCli( [ 'detect' ] );
        $this->pluginCli( [ 'crawl' ] );

        $content = $this->getCrawledFileContents( 'index.html' );
        $this->assertStringContainsString( 'Welcome to WordPress', $content );

        $content = $this->getCrawledFileContents( 'robots.txt' );
        $this->assertStringContainsString(
            'Sitemap: http://localhost:8888/wp-sitemap.xml',
            $content
        );
    }

    /**
     * A redirect to the site's own URL, with no trailing slash, as
     * Yoast SEO redirects disabled author archives to home_url(),
     * is a redirect to /
     */
    public function testRedirectToSiteURL(): void {
        $this->installStringPlugin(
            'sd-redirect-authors',
            '<?php
            /* Plugin Name: Redirect Authors */
            add_action( "template_redirect", function () {
                if ( is_author() ) {
                    wp_redirect( home_url(), 301 );
                    exit;
                }
            } );'
        );

        $this->pluginCli( [ 'detect' ] );
        $this->pluginCli( [ 'crawl' ] );

        $redirects = json_decode(
            (string) $this->wpCli(
                [ 'eval', 'echo json_encode( ' . CrawledFiles::class . '::listRedirects() );' ]
            )['final_line'],
            true
        );
        $author_redirects = array_column(
            array_filter(
                $redirects,
                fn( array $r ): bool => str_starts_with( $r['path'], '/author/' ),
            ),
            'redirect_to',
            'path',
        );
        $this->assertNotEmpty( $author_redirects );
        $this->assertSame( [ '/' ], array_values( array_unique( $author_redirects ) ) );
    }
}
