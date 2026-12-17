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
        $this->assertSame( [ '/' ], $this->crawlAuthorRedirects( 'home_url()' ) );
    }

    /**
     * A query string after the site's own URL, with no trailing
     * slash, is a query string on /
     */
    public function testRedirectToSiteURLWithQuery(): void {
        $this->assertSame(
            [ '/?sd=1' ],
            $this->crawlAuthorRedirects( 'home_url() . "?sd=1"' )
        );
    }

    /**
     * Crawl with a plugin that redirects author archives
     *
     * @param string $location_code PHP expression for the redirect location
     * @return string[] Unique redirect_to values of the author archives
     */
    private function crawlAuthorRedirects( string $location_code ): array {
        $this->installStringPlugin(
            'sd-redirect-authors',
            '<?php
            /* Plugin Name: Redirect Authors */
            add_action( "template_redirect", function () {
                if ( is_author() ) {
                    wp_redirect( ' . $location_code . ', 301 );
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
        return array_values( array_unique( $author_redirects ) );
    }
}
