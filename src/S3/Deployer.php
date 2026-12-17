<?php

namespace StaticDeploy\S3;

use Aws\CloudFront\CloudFrontClient;
use Aws\CommandPool;
use Aws\Credentials\Credentials;
use Aws\Exception\AwsException;
use Aws\S3\S3Client;
use StaticDeploy\CrawledFiles;
use StaticDeploy\DeployCache;
use StaticDeploy\DeployerTrait;
use StaticDeploy\FileFiltering;
use StaticDeploy\Options;
use StaticDeploy\ProcessedSite;
use StaticDeploy\StaticDeployException;
use StaticDeploy\WsLog;

class Deployer {

    use DeployerTrait {
        uploadFiles as uploadProcessedSite;
    }

    const DEFAULT_NAMESPACE = 'static-deploy-addon-s3/default';

    /**
     * WordPress option recording when stale objects were last deleted,
     * and from which bucket and prefix
     */
    const STALE_OBJECTS_LAST_RUN_OPTION = 'static_deploy_s3_deleteStaleObjectsLastRun';

    private int $cf_max_paths;

    /**
     * @var array<string, true>
     * Keys of objects that are part of the site, from all paths
     * passed to uploadFilesIter, whether or not they were uploaded.
     */
    private array $current_keys = [];

    /**
     * @var array
     */
    private $cf_stale_paths = [];

    private int $deployed_ct = 0;

    private int $deploy_cache_ct = 0;

    private int $deploy_error_ct = 0;

    private S3Client $s3_client;

    public function __construct() {
        $cf_max_paths_str = S3Options::getValue( 'maxPathsToInvalidate' );
        $this->cf_max_paths = intval( $cf_max_paths_str );
        $this->s3_client = self::s3Client();
    }

    public static function getDeployerSlug(): string {
        return 'static-deploy-addon-s3';
    }

    /**
     * @return array<string, string>
     */
    public static function getDeployerData(): array {
        return [
            'description' => 'Deploys to Amazon S3',
            'name' => 'S3 Deployment',
            'url' => 'https://github.com/staticweb-io/static-deploy',
        ];
    }

    /**
     * @param \Iterator<PathInfo> $path_infos
     */
    public function uploadFilesIter( \Iterator $path_infos ): void {
        $object_acl = S3Options::getValue( 'objectAcl' );
        $base_put_data = [
            'Bucket' => S3Options::getValue( 'bucketName' ),
            'ACL'    => $object_acl === '' ? 'public-read' : $object_acl,
        ];

        $cache_control = S3Options::getValue( 'headerCacheControl' );
        if ( $cache_control !== '' ) {
            $base_put_data['CacheControl'] = $cache_control;
        }

        $items_by_iter_key = [];

        $command_generator = function (
            \Iterator $iterator,
        ) use (
            &$items_by_iter_key,
            $base_put_data,
        ) {
            $iter_key = 0;
            $last_log_time = microtime( true );

            foreach ( $iterator as $path_info ) {
                $now = microtime( true );
                $total = $this->deployed_ct + $this->deploy_cache_ct + $this->deploy_error_ct;
                if ( $total > 0 && $now - $last_log_time >= 60 ) {
                    WsLog::l( 'Deployed ' . $path_info->path );
                    $notice = "Deploy progress: $this->deployed_ct deployed," .
                        " $this->deploy_error_ct failed," .
                        " $this->deploy_cache_ct skipped (cached).";
                    WsLog::l( $notice );
                    $last_log_time = microtime( true );
                }

                $body = $path_info->body;
                $content_type = $path_info->content_type;
                $filename = $path_info->filename;
                $redirect_to = $path_info->redirect_to;
                $status = $path_info->status;

                $cache_key = self::cacheKey( $path_info->path );
                $s3_key = self::s3Key( $cache_key );

                if ( $status !== 404 ) {
                    $this->current_keys[ $s3_key ] = true;
                }

                if ( ! $body && $filename ) {
                    $real_filepath = realpath( $filename );

                    if ( ! $real_filepath ) {
                        $err = 'Trying to deploy unknown file to S3: ' . $filename;
                        WsLog::l( $err );
                        continue;
                    }

                    // Standardise all paths to use / (Windows support)
                    $filename = str_replace( '\\', '/', $filename );

                    if ( ! is_string( $filename ) ) {
                        continue;
                    }
                }

                if ( ! $content_type && $filename ) {
                    $content_type = MimeTypes::guessMimeType( $filename );
                    if ( str_starts_with( $content_type, 'text/' ) ) {
                        $content_type .= '; charset=UTF-8';
                    }
                }

                if ( $status === 404 ) {
                    $cmd_name = 'DeleteObject';
                    $cmd_data = [
                        'Bucket' => $base_put_data['Bucket'],
                        'Key' => $s3_key,
                    ];
                    $hash = md5( $cmd_name . json_encode( $cmd_data ) );
                } else {
                    $cmd_name = 'PutObject';
                    $cmd_data = array_merge( [], $base_put_data );

                    if ( $redirect_to ) {
                        $cmd_data['WebsiteRedirectLocation'] = $redirect_to;
                    } elseif ( ! $path_info->getContentHash() ) {
                        WsLog::l(
                            'Failed to hash file for path "' . $path_info->path . '"'
                            . ( $filename ? ': ' . $filename : '' )
                        );
                        continue;
                    } else {
                        $file_hash = hex2bin( (string) $path_info->getContentHash() );
                        $cmd_data['ContentMD5'] = base64_encode( $file_hash );
                        $cmd_data['ContentType'] = $content_type;
                    }

                    $cmd_data['Key'] = $s3_key;
                    $hash = md5( $cmd_name . json_encode( $cmd_data ) );

                    if ( $body !== null ) {
                        $cmd_data['Body'] = $body;
                    } elseif ( $filename ) {
                        $cmd_data['SourceFile'] = $filename;
                    }

                    if ( empty( $cmd_data['Key'] ) ) {
                        unset( $cmd_data['Body'] );
                        $msg = 'Invalid deploy data for path "' . $path_info->path .
                            '": ' . json_encode( $cmd_data );
                        if ( defined( 'STATIC_DEPLOY_ESCAPE_EXCEPTIONS' )
                        && STATIC_DEPLOY_ESCAPE_EXCEPTIONS ) {
                            throw WsLog::ex( esc_html( $msg ) );
                        }
                        throw WsLog::ex( $msg );
                    }

                    if ( ! isset( $cmd_data['Body'] )
                    && ! isset( $cmd_data['SourceFile'] )
                    && ! isset( $cmd_data['WebsiteRedirectLocation'] )
                    ) {
                        $msg = 'Invalid deploy data: ' . json_encode( $cmd_data );
                        if ( defined( 'STATIC_DEPLOY_ESCAPE_EXCEPTIONS' )
                        && STATIC_DEPLOY_ESCAPE_EXCEPTIONS ) {
                            throw WsLog::ex( esc_html( $msg ) );
                        }
                        throw WsLog::ex( $msg );
                    }
                }

                if ( isset( $path_info->deploy_cache )
                && ( $path_info->deploy_cache[ self::DEFAULT_NAMESPACE ] ?? null ) === $hash ) {
                    ++$this->deploy_cache_ct;
                    if ( STATIC_DEPLOY_DEBUG ) {
                        WsLog::d( 'Skipping deploy of cached file ' . $cache_key );
                    }
                    continue;
                }

                // Save data so we can retrieve it by iter_key
                // in the fulfilled handler
                $items_by_iter_key[ $iter_key ] = [
                    'cache_key' => $cache_key,
                    'hash' => $hash,
                ];
                ++$iter_key;

                if ( STATIC_DEPLOY_DEBUG ) {
                    $d = $cmd_data;
                    if ( isset( $d['Body'] ) ) {
                        $d['Body'] = '...' . strlen( (string) $d['Body'] ) . ' bytes...';
                    }
                    $pi = $path_info->withBody( '' );
                    WsLog::d(
                        "Command {$cmd_name}: " . json_encode( $d )
                        . ' for : ' . json_encode( $pi )
                    );
                }

                yield $this->s3_client->getCommand( $cmd_name, array_merge( [], $cmd_data ) );
            }
        };

        $commands = $command_generator( $path_infos );

        $concurrency = intval( S3Options::getValue( 'concurrency' ) );
        $config = [
            'concurrency' => $concurrency,
        ];

        if ( STATIC_DEPLOY_DEBUG ) {
            WsLog::d( 'CommandPool config: ' . json_encode( $config ) );
        }

        $cmd_pool = new CommandPool(
            $this->s3_client,
            $commands,
            [
                // phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter
                'fulfilled' =>
                function ( $result, $iter_key, $promise ) use ( &$items_by_iter_key ): void {
                    $item = $items_by_iter_key[ $iter_key ];
                    DeployCache::addFile(
                        $item['cache_key'],
                        $item['hash'],
                        self::DEFAULT_NAMESPACE,
                    );
                    $this->addCfPath( $item['cache_key'] );
                    unset( $items_by_iter_key[ $iter_key ] );
                    if ( STATIC_DEPLOY_DEBUG ) {
                        WsLog::d( 'Deployed ' . $item['cache_key'] );
                    }
                    $this->deployed_ct++;
                },
                // phpcs:disable Generic.CodeAnalysis.UnusedFunctionParameter
                'rejected' =>
                function ( mixed $reason, $iter_key, $promise ) use ( &$items_by_iter_key ): void {
                    $item = $items_by_iter_key[ $iter_key ];
                    // The reason is usually an exception, such as for missing credentials
                    $message = $reason instanceof \Throwable
                        ? $reason->getMessage()
                        : wp_json_encode( $reason );
                    WsLog::e( 'Error uploading file ' . $item['cache_key'] . ': ' . $message );
                    unset( $items_by_iter_key[ $iter_key ] );
                    $this->deploy_error_ct++;
                },
            ],
            $config
        );

        $cmd_pool->promise()->wait();

        $notice = "Deployed $this->deployed_ct files," .
            " $this->deploy_error_ct failed," .
            " $this->deploy_cache_ct skipped (cached).";
        WsLog::l( $notice );

        $this->invalidateStalePaths();
    }

    public function uploadFiles( string $processed_site_path ): void {
        $this->uploadProcessedSite( $processed_site_path );
        $this->deleteStaleObjects();
    }

    /**
     * Delete objects under the bucket prefix that are not part of
     * the site, if the deleteStaleObjects option is set.
     *
     * Skipped if it already ran for the same bucket and prefix within
     * the deleteStaleObjectsCooldown period.
     *
     * Call this only after deploying the whole site. An object is part
     * of the site if its path was passed to uploadFilesIter by this
     * instance, or if it is in the crawled files. The crawled files
     * also cover paths that a deployment skipped, such as from a
     * crawl that stopped early.
     */
    public function deleteStaleObjects(): void {
        $mode = S3Options::getValue( 'deleteStaleObjects' );
        if ( $mode !== 'all' && $mode !== 'except-ignored' ) {
            return;
        }

        if ( $this->current_keys === [] ) {
            WsLog::l( 'Not deleting stale S3 objects because no files were deployed.' );
            return;
        }

        $target = S3Options::getValue( 'bucketName' ) . '/' . self::s3Prefix();
        $cooldown_hours = intval( S3Options::getValue( 'deleteStaleObjectsCooldown' ) );
        $last_run = get_option( self::STALE_OBJECTS_LAST_RUN_OPTION );
        if ( $cooldown_hours > 0
        && is_array( $last_run )
        && ( $last_run['target'] ?? null ) === $target
        && time() - intval( $last_run['time'] ?? 0 ) < $cooldown_hours * HOUR_IN_SECONDS ) {
            WsLog::l(
                'Not deleting stale S3 objects because they were deleted' .
                " less than {$cooldown_hours} hours ago."
            );
            return;
        }

        $this->deleteObjectsNotInSite( $mode, $this->siteKeys() );
    }

    /**
     * Delete objects under the bucket prefix that are not part of
     * the site, without deploying and regardless of the cooldown.
     * The site is the processed site and the crawled files.
     *
     * @param ?string $mode "all" or "except-ignored", or null to use
     * the deleteStaleObjects option
     * @throws StaticDeployException If the mode is "off" or the site
     * has no files, since then every object would look stale
     */
    public function deleteStaleObjectsNow( ?string $mode = null ): void {
        $mode ??= S3Options::getValue( 'deleteStaleObjects' );
        if ( $mode !== 'all' && $mode !== 'except-ignored' ) {
            throw WsLog::ex(
                'Not deleting stale S3 objects because Delete Stale Objects is off.'
            );
        }

        $processed_site_path = ProcessedSite::getPath();
        if ( is_dir( $processed_site_path ) ) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator(
                    $processed_site_path,
                    \RecursiveDirectoryIterator::SKIP_DOTS
                )
            );
            foreach ( $files as $filename => $file ) {
                $path = str_replace( $processed_site_path, '', $filename );
                $this->current_keys[ self::s3Key( self::cacheKey( $path ) ) ] = true;
            }
        }

        $site_keys = $this->siteKeys();
        if ( $site_keys === [] ) {
            throw WsLog::ex(
                'Not deleting stale S3 objects because the site has no' .
                ' processed or crawled files.'
            );
        }

        $this->deleteObjectsNotInSite( $mode, $site_keys );
    }

    /**
     * Returns the keys of objects that are part of the site: the keys
     * passed to uploadFilesIter and the keys of the crawled files.
     *
     * @return array<string, true>
     */
    private function siteKeys(): array {
        $site_keys = $this->current_keys;
        foreach ( CrawledFiles::getPathsIter() as $path_info ) {
            if ( $path_info->status !== 404 ) {
                $site_keys[ self::s3Key( self::cacheKey( $path_info->path ) ) ] = true;
            }
        }
        return $site_keys;
    }

    /**
     * Delete objects under the bucket prefix that are not part of
     * the site, and record when it ran for the cooldown.
     *
     * @param string $mode "all" or "except-ignored"
     * @param array<string, true> $site_keys
     */
    private function deleteObjectsNotInSite( string $mode, array $site_keys ): void {
        $bucket = S3Options::getValue( 'bucketName' );
        $prefix = self::s3Prefix();
        $target = $bucket . '/' . $prefix;
        $started_at = time();

        $filtering = $mode === 'except-ignored' ? new FileFiltering() : null;
        $pages = $this->s3_client->getPaginator(
            'ListObjectsV2',
            [
                'Bucket' => $bucket,
                'Prefix' => $prefix,
            ]
        );

        $stale_keys = [];
        foreach ( $pages as $page ) {
            foreach ( $page['Contents'] ?? [] as $object ) {
                $key = $object['Key'];
                if ( isset( $site_keys[ $key ] ) ) {
                    continue;
                }
                $path = '/' . substr( (string) $key, strlen( $prefix ) );
                if ( $filtering instanceof FileFiltering
                && ! $filtering->pathLooksCrawlable( $path ) ) {
                    continue;
                }
                $stale_keys[] = $key;
            }
        }

        if ( $stale_keys === [] ) {
            WsLog::l( 'No stale S3 objects to delete.' );
            $this->recordStaleObjectsDeleted( $target, $started_at );
            return;
        }

        $this->cf_stale_paths = [];
        $deleted_ct = 0;
        $error_ct = 0;
        // DeleteObjects accepts up to 1000 keys per request
        foreach ( array_chunk( $stale_keys, 1000 ) as $chunk ) {
            $result = $this->s3_client->deleteObjects(
                [
                    'Bucket' => $bucket,
                    'Delete' => [
                        'Objects' => array_map(
                            fn( string $key ): array => [ 'Key' => $key ],
                            $chunk,
                        ),
                        'Quiet' => true,
                    ],
                ]
            );

            $failed = [];
            foreach ( $result['Errors'] ?? [] as $error ) {
                $failed[ $error['Key'] ] = true;
                WsLog::e(
                    'Error deleting S3 object ' . $error['Key'] . ': ' . $error['Message']
                );
            }
            $error_ct += count( $failed );

            $deleted_paths = [];
            foreach ( $chunk as $key ) {
                if ( ! isset( $failed[ $key ] ) ) {
                    $path = '/' . substr( $key, strlen( $prefix ) );
                    if ( STATIC_DEPLOY_DEBUG ) {
                        WsLog::d( 'Deleted stale S3 object ' . $key );
                    }
                    $deleted_paths[] = $path;
                    $this->addCfPath( $path );
                }
            }
            DeployCache::rmPaths( $deleted_paths, self::DEFAULT_NAMESPACE );
            $deleted_ct += count( $deleted_paths );
        }

        WsLog::l( "Deleted $deleted_ct stale S3 objects, $error_ct failed." );

        // Record time even if some deletions failed because
        // listing the bucket can be expensive. It's okay if
        // some files stick around for the next deletion pass.
        $this->recordStaleObjectsDeleted( $target, $started_at );

        $this->invalidateStalePaths();
    }

    private function recordStaleObjectsDeleted( string $target, int $time ): void {
        update_option(
            self::STALE_OBJECTS_LAST_RUN_OPTION,
            [
                'target' => $target,
                'time' => $time,
            ],
            false
        );
    }

    /**
     * Returns the deploy cache key for a path, which is the
     * path of the file it is deployed to.
     */
    public static function cacheKey( string $path ): string {
        if ( mb_substr( $path, -1 ) === '/' ) {
            return $path . 'index.html';
        }
        return $path;
    }

    /**
     * Returns the bucket prefix that all objects are deployed under,
     * ending with a / unless it is empty.
     */
    public static function s3Prefix(): string {
        $s3_remote_path = S3Options::getValue( 'bucketPrefix' );
        return $s3_remote_path !== '' ? $s3_remote_path . '/' : '';
    }

    /**
     * Returns the S3 object key for a deploy cache key.
     */
    public static function s3Key( string $cache_key ): string {
        return self::s3Prefix() . ltrim( $cache_key, '/' );
    }

    /**
     * Invalidate the CloudFront paths of deployed files, if a
     * distribution is set.
     */
    public function invalidateStalePaths(): void {
        $distribution_id = S3Options::getValue( 'distributionId' );
        $num_stale = count( $this->cf_stale_paths );
        if ( $distribution_id && $num_stale > 0 ) {
            if ( $num_stale > $this->cf_max_paths ) {
                WsLog::l( 'Invalidating all CloudFront paths' );
                self::invalidateItems( $distribution_id, [ '/*' ] );
            } else {
                $path_text = ( $num_stale === 1 ) ? 'path' : 'paths';
                WsLog::l( "Invalidating {$num_stale} CloudFront {$path_text}" );
                self::invalidateItems( $distribution_id, $this->cf_stale_paths );
            }
        }
    }

    /**
     * @return array<string, string|bool>
     */
    public static function awsClientOpts(): array {
        $opts = [
            'region' => S3Options::getValue( 'awsRegion' ),
        ];

        $endpoint = S3Options::getValue( 'awsEndpoint' );
        if ( $endpoint !== '' ) {
            $opts['endpoint'] = $endpoint;

            // Work-around for localstack.
            // Docs suggest to use s3.localhost.localstack.cloud,
            // but the DNS lookups fail in test.
            if ( str_starts_with( $endpoint, 'http://localhost:4668' ) ) {
                $opts['use_path_style_endpoint'] = true;
            }
        }

        /*
         * If no credentials option, SDK attempts to load credentials from
         * your environment in the following order:
         *
         * - environment variables.
         * - a credentials .ini file.
         * - an IAM role.
         */
        if (
            S3Options::getValue( 'awsAccessKeyId' ) &&
            S3Options::getValue( 'awsSecretAccessKey' )
        ) {
            $opts['credentials'] = [
                'key' => S3Options::getValue( 'awsAccessKeyId' ),
                'secret' => Options::encrypt_decrypt(
                    'decrypt',
                    S3Options::getValue( 'awsSecretAccessKey' )
                ),
            ];
        } else {
            $profile = S3Options::getValue( 'awsProfile' );
            if ( $profile !== '' ) {
                $opts['profile'] = $profile;
            }
        }

        return $opts;
    }

    public static function s3Client(): \Aws\S3\S3Client {
        return new \Aws\S3\S3Client( self::awsClientOpts() );
    }

    public static function cloudfrontClient(): \Aws\CloudFront\CloudFrontClient {
        return new \Aws\CloudFront\CloudFrontClient( self::awsClientOpts() );
    }

    public function addCfPath( string $path ): void {
        if ( $this->cf_max_paths >= count( $this->cf_stale_paths ) ) {
            if ( str_ends_with( $path, '/index.html' ) ) {
                $path = substr( $path, 0, -10 );
            }
            $path = str_replace( ' ', '%20', $path );
            $this->cf_stale_paths[] = $path;
        }
    }

    /**
     * Create invalidation in CloudFront
     *
     * @param mixed[] $items mixed array
     */
    public static function createInvalidation( string $distribution_id, array $items ): string {
        $client = self::cloudfrontClient();

        return $client->createInvalidation(
            [
                'DistributionId' => $distribution_id,
                'InvalidationBatch' => [
                    'CallerReference' => uniqid( 'Static Deploy S3 Add-on ', true ),
                    'Paths' => [
                        'Items' => $items,
                        'Quantity' => count( $items ),
                    ],
                ],
            ]
        );
    }

    /**
     * Invalidate paths in CloudFront, catching and logging exceptions.
     *
     * @param mixed[] $items mixed array
     */
    public static function invalidateItems( string $distribution_id, array $items ): ?string {
        try {
            return self::createInvalidation( $distribution_id, $items );
        } catch ( AwsException $e ) {
            WsLog::l( 'Error creating CloudFront invalidation: ' . $e->getMessage() );
            return null;
        }
    }
}
