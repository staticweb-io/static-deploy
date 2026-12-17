<?php declare(strict_types=1);

namespace StaticDeploy;

/**
 * Integration test helper trait
 */
trait ITTrait {
    public function setUp(): void {
        $plugins = $this->wpCli( [ 'plugin', 'list', '--format=json' ] )['final_line'];
        foreach ( json_decode( (string) $plugins, true ) as $plugin ) {
            if ( $plugin['name'] !== 'staticweb-deploy' && $plugin['status'] !== 'dropin' ) {
                $this->wpCli( [ 'plugin', 'deactivate', $plugin['name'] ] );
                $this->wpCli(
                    [
                        'plugin',
                        'uninstall',
                        $plugin['name'],
                        '--deactivate',
                        '--skip-delete',
                    ]
                );
            }
        }

        exec( 'rm -rf ' . escapeshellarg( ITEnv::getLocalDeployDir() ) );
        exec( 'rm -rf ' . escapeshellarg( ITEnv::getTestContentDir() ) );

        $this->wpCli( [ 'plugin', 'activate', 'staticweb-deploy' ] );
        $this->pluginCli( [ 'delete-all-cache', '--force' ] );
        $this->pluginCli( [ 'jobs', 'delete', '--yes' ] );
    }

    /**
     * @return array<string, int|string|list<string>|null>
     */
    public function wpCli(
        array $args,
        array $expect_warnings = [],
        int $expect_exit = 0,
    ): array {
        $wordpress_dir = ITEnv::getWordPressDir();
        $cmd = implode(
            ' ',
            array_map(
                escapeshellarg( ... ),
                array_merge( [ 'wp', '--path=' . $wordpress_dir ], $args )
            )
        );
        $output = [];
        $exit_code = 0;
        exec( $cmd . ' 2>&1', $output, $exit_code );

        foreach ( $expect_warnings as $pattern => $expected_count ) {
            $matches = array_filter(
                $output,
                fn( string $line ): bool => preg_match( $pattern, $line ) === 1,
            );
            $this->assertCount(
                $expected_count,
                $matches,
                "Expected {$expected_count} matches for pattern: {$pattern}"
            );
        }

        $this->assertSame(
            $expect_exit,
            $exit_code,
            "WP CLI command failed: {$cmd}\nOutput: " . implode( "\n", $output )
        );

        return [
            'exit' => $exit_code,
            'final_line' => $output === [] ? null : $output[ count( $output ) - 1 ],
            'output' => $output,
        ];
    }

    public function pluginCli(
        array $args,
        array $expect_warnings = [],
        int $expect_exit = 0,
    ): array {
        return $this->wpCli( [ 'static-deploy', ...$args ], $expect_warnings, $expect_exit );
    }

    public function getFileContents(
        string $base_dir,
        string $path,
    ): string {
        $content = file_get_contents( "{$base_dir}/{$path}" );
        $this->assertNotFalse( $content, "Failed to read file: {$base_dir}/{$path}" );
        return $content;
    }

    public function getCrawledFileContents( string $path ): string
    {
        return $this->getFileContents(
            ITEnv::getWordPressDir() .
            '/wp-content/uploads/' .
            $this->getOptionValue( 'crawledSitePath' ),
            $path
        );
    }

    public function getLocalDeployFileContents( string $path ): string {
        return $this->getFileContents(
            ITEnv::getLocalDeployDir(),
            $path
        );
    }

    public function getProcessedFileContents( string $path ): string
    {
        return $this->getFileContents(
            ITEnv::getWordPressDir() .
            '/wp-content/uploads/' .
            $this->getOptionValue( 'processedSitePath' ),
            $path
        );
    }

    public function getOptionValue( string $option_name ): string {
        $lines = $this->pluginCli( [ 'options', 'get', $option_name ] )['output'];
        // Ignore extra lines from things like deprecation warnings
        return $lines[ count( $lines ) - 1 ];
    }

    /**
     * Install a plugin from a string
     */
    public function installStringPlugin(
        string $plugin_name,
        string $plugin_content,
    ): void {
        $plugin_dir = ITEnv::getPluginsDir() . '/' . $plugin_name;
        $result = exec( 'mkdir -p ' . escapeshellarg( $plugin_dir ) );
        $this->assertNotFalse( $result );
        $plugin_filename = $plugin_dir . '/' . $plugin_name . '.php';
        $written = file_put_contents( $plugin_filename, $plugin_content );
        $this->assertNotFalse( $written );
        $this->wpCli( [ 'plugin', 'activate', $plugin_name ] );
    }

    public function setOptionValue(
        string $option_name,
        string $option_value,
    ): string {
        $args = [ 'options', 'set', $option_name, $option_value ];
        $lines = $this->pluginCli( $args )['output'];
        // Ignore extra lines from things like deprecation warnings
        return $lines[ count( $lines ) - 1 ];
    }
}
