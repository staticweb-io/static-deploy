<?php
/*
    Crawler

    Crawls URLs in WordPressSite, saving them to StaticSite

*/

namespace StaticDeploy;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use Psr\Http\Message\ResponseInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Pool;
use GuzzleHttp\Promise;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Promise\PromiseInterface;

define( 'STATIC_DEPLOY_REDIRECT_CODES', [ 301, 302, 303, 307, 308 ] );

class Crawler {

    private readonly \GuzzleHttp\Client $client;

    private readonly Uri $site_uri;

    private int $crawled = 0;

    private int $cache_hits = 0;

    private int $concurrency;

    /**
     * Crawler constructor
     */
    public function __construct(
        public CrawlConfig $crawl_config,
    ) {
        $site_path = rtrim( SiteInfo::getURL( 'site' ), '/' );
        $this->site_uri = Psr7Utils::uriFor( $site_path );

        $port_override = apply_filters(
            Controller::getHookName( 'curl_port' ),
            null
        );
        $base_uri = $this->site_uri;
        if ( $port_override ) {
            $base_uri = $base_uri->withPort( $port_override );
        }

        $opts = [
            'base_uri' => (string) $base_uri,
            'verify' => false,
            'http_errors' => false,
            'allow_redirects' => false,
            'connect_timeout'  => 0,
            'timeout' => 600,
            'headers' => [
                'User-Agent' => apply_filters(
                    Controller::getHookName( 'curl_user_agent' ),
                    'staticdeploy.com',
                ),
            ],
        ];

        $auth_user = Options::getValue( 'basicAuthUser' );

        if ( $auth_user !== '' ) {
            $auth_password = Options::getValue( 'basicAuthPassword' );

            if ( $auth_password !== '' ) {
                WsLog::l( 'Using basic auth credentials to crawl' );
                $opts['auth'] = [ $auth_user, $auth_password ];
            }
        }

        $this->client = new Client( $opts );

        WsLog::l( 'Starting crawl.' );
    }

    public static function crawl(
        string $crawler_slug,
        CrawlConfig $crawl_config,
    ): void {
        global $wpdb;

        if ( 'static-deploy' === $crawler_slug ) {
            $crawler = new Crawler( $crawl_config );
            $url_discovery = new URLDiscovery();

            $detected = CrawledFiles::removeIgnored(
                DetectedFiles::getPathsIter(),
                new FileFiltering(),
            );
            $last_now = Db::now();
            $crawled = $crawler->crawlIter( $detected );
            $crawled = CrawledFiles::removeOutdated( $crawled );
            $crawled = $crawler->writeFilesIter( $crawled );
            $crawled = CrawledFiles::addPathsIter( $crawled );
            $crawled = $url_discovery->discoverURLs( $crawled );
            foreach ( $crawled as $_ ) {
                // Intentionally empty to consume the iterator
                continue;
            }

            $has_new = true;
            while ( $has_new ) {
                $detected = DetectedFiles::getPathsIter( $last_now );
                $last_now = Db::now();
                $crawled = $crawler->crawlIter( $detected );
                $crawled = $crawler->writeFilesIter( $crawled );
                $crawled = CrawledFiles::addPathsIter( $crawled );
                $crawled = $url_discovery->discoverURLs( $crawled );
                $has_new = false;
                foreach ( $crawled as $_ ) {
                    $has_new = true;
                }
            }
            $crawler->crawlComplete();
        }
    }

    public function crawlComplete(): void {
        WsLog::l(
            "Crawling complete. $this->crawled crawled, $this->cache_hits skipped (cached)."
        );

        $args = [
            'crawled' => $this->crawled,
            'cache_hits' => $this->cache_hits,
        ];

        do_action( Controller::getHookName( 'crawling_complete' ), $args );
    }

    /**
     * @param string[] $site_urls
     */
    public function crawlPath( PathInfo $detected, array $site_urls ): PromiseInterface {
        $absolute_uri = URLHelper::normalize( $this->site_uri . $detected->path );
        try {
            if ( $detected->filename ) {
                $request = new Request( 'HEAD', $absolute_uri );
            } else {
                $request = new Request( 'GET', $absolute_uri );
            }
        } catch ( \InvalidArgumentException $e ) {
            return new FulfilledPromise( $e );
        }

        return $this->client->sendAsync( $request )->then(
            function ( $response ) use ( $request, &$detected, &$site_urls ): array {
                $path = $request->getUri()->getPath();
                $status = $response->getStatusCode();

                if ( STATIC_DEPLOY_DEBUG ) {
                    WsLog::d(
                        "Crawler received {$status} response for {$path}"
                    );
                }

                if ( in_array( $status, STATIC_DEPLOY_REDIRECT_CODES, true ) ) {
                    $location = $response->getHeaderLine( 'Location' );
                    $redirect_to = str_replace( $site_urls, '', $location );
                    // The site's own URL without a trailing slash, as
                    // home_url() gives, maybe with a query or fragment
                    if ( $location !== '' && preg_match( '/^([?#]|$)/', $redirect_to ) ) {
                        $redirect_to = '/' . $redirect_to;
                    }
                    $path_info = new PathInfo(
                        $detected->path,
                        redirect_to: $redirect_to,
                        status: $status,
                    );

                    if ( STATIC_DEPLOY_DEBUG ) {
                        WsLog::d(
                            'Crawler encountered redirect from '
                            . $path . ' to ' . $redirect_to
                        );
                    }
                } elseif ( $status === 404 ) {
                    $path_info = new PathInfo(
                        $detected->path,
                        status: $status,
                    );
                } elseif ( $detected->filename ) {
                    $path_info = new PathInfo(
                        $detected->path,
                        filename: $detected->filename,
                        content_type: $response->getHeaderLine( 'Content-Type' ),
                        status: $status,
                    );

                    if ( STATIC_DEPLOY_DEBUG ) {
                        WsLog::d(
                            "Crawler processed {$path} at filename "
                            . $detected->filename
                        );
                    }
                } else {
                    $body = (string) $response->getBody();
                    $path_info = new PathInfo(
                        $detected->path,
                        body: $body,
                        content_type: $response->getHeaderLine( 'Content-Type' ),
                        status: $status,
                    );

                    if ( STATIC_DEPLOY_DEBUG ) {
                        $bytes = strlen( $body );
                        $hash = $path_info->getContentHash();
                        WsLog::d(
                            "Crawler received {$bytes} bytes, content_hash {$hash} for {$path}"
                        );
                    }
                }

                return [
                    'path' => $path_info,
                ];
            },
            function () use ( &$detected ): array {
                return [
                    'error' => 'Error crawling ' . $detected->path,
                    'path' => $detected,
                ];
            }
        );
    }

    /**
     * @param \Iterator<PathInfo> $path_iter
     * @return \Iterator<PathInfo>
     */
    public function crawlIter( \Iterator $path_iter ): \Iterator {
        if ( ! isset( $this->concurrency ) ) {
            $this->concurrency = intval( Options::getValue( 'crawlConcurrency' ) );
        }

        $path_hash_prefix = $this->crawl_config->path_hash_prefix;
        if ( $path_hash_prefix !== null && $path_hash_prefix !== '' ) {
            $path_iter = new \CallbackFilterIterator(
                $path_iter,
                fn( $path ): bool => str_starts_with(
                    md5( (string) $path->path ),
                    $path_hash_prefix
                )
            );
            $path_iter->rewind();
        }

        $site_host = $this->site_uri->getHost();
        $site_port = $this->site_uri->getPort();
        $site_host = $site_port ? $site_host . ":{$site_port}" : $site_host;
        $site_urls = [ "http://{$site_host}", "https://{$site_host}" ];

        $in_flight = [];
        $start_next = function () use ( &$in_flight, &$path_iter, &$site_urls ): void {
            $detected = $path_iter->current();
            $path = $detected->path;
            $in_flight[ $path ] = $this->crawlPath( $detected, $site_urls );
            $path_iter->next();
        };

        $i = 0;
        while ( $i++ < $this->concurrency && $path_iter->valid() ) {
            $start_next();
        }

        $last_log_time = microtime( true );

        $responses = function ( \Iterator &$path_iter ) use (
            &$in_flight,
            $last_log_time,
            $start_next,
        ) {
            while ( $in_flight !== [] ) {
                $response = Promise\Utils::any( $in_flight )->wait( true );

                if ( $response instanceof \Throwable ) {
                    WsLog::l( 'Error crawling: ' . $response->getMessage() );
                    return;
                }

                unset( $in_flight[ $response['path']->path ] );

                ++$this->crawled;
                $now = microtime( true );

                if ( $now - $last_log_time >= 60 ) {
                    WsLog::l( 'Crawled ' . $response['path']->path );
                    $notice = "Crawling progress: $this->crawled crawled," .
                                " $this->cache_hits skipped (cached).";
                    WsLog::l( $notice );
                    $last_log_time = microtime( true );
                }

                if ( $response['error'] ?? false ) {
                    WsLog::w( $response['error'] );
                } else {
                    yield $response['path'];
                }

                if ( $path_iter->valid() ) {
                    $start_next();
                }
            }
        };

        return $responses( $path_iter );
    }

    /**
     * Write path contents to the crawled site dir,
     * returning an Iterator of the same paths.
     *
     * @param \Iterator<PathInfo> $paths
     * @return \Iterator<PathInfo>
     */
    public function writeFilesIter( \Iterator $paths ): \Iterator {
        foreach ( $paths as $path ) {
            $is_cacheable = true;

            if ( $path->status === 404 ) {
                $is_cacheable = false;
            } elseif ( in_array( $path->status, STATIC_DEPLOY_REDIRECT_CODES, true ) ) {
                $is_cacheable = false;
            }

            $content_hash = $path->getContentHash();
            if ( $is_cacheable
            && $content_hash
            && CrawledFiles::getUrl( $path->path, $content_hash ) ) {
                ++$this->cache_hits;
            } elseif ( $path->body ) {
                StaticSite::add( $path );
            }

            yield $path;
        }
    }
}
