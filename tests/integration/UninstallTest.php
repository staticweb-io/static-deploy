<?php declare(strict_types=1);

namespace StaticDeploy;

use PHPUnit\Framework\TestCase;

final class UninstallTest extends TestCase {

    use ITTrait;

    public function testUninstall(): void
    {
        $this->uninstall();

        try {
            $this->assertSame( [], $this->getPluginTables() );
        } finally {
            // Reactivate so that when running tests against the dev server,
            // I don't have to manually activate it again.
            $this->wpCli( [ 'plugin', 'activate', 'staticweb-deploy' ] );
        }
    }

    /**
     * Activating on a site without the plugin's tables, as on a new
     * site, creates them before registering the add-ons.
     */
    public function testActivateWithoutTables(): void {
        $this->uninstall();

        $this->wpCli(
            [ 'plugin', 'activate', 'staticweb-deploy' ],
            [ '/WordPress database error/' => 0 ]
        );

        // Skip plugins so that loading this one doesn't register the add-ons
        $code = 'global $wpdb; echo json_encode( $wpdb->get_col( $wpdb->prepare('
            . ' "SELECT slug FROM %i ORDER BY slug", $wpdb->prefix . "static_deploy_addons" ) ) );';
        $slugs = json_decode(
            (string) $this->wpCli( [ 'eval', '--skip-plugins', $code ] )['final_line'],
            true
        );
        $this->assertSame( [ 'static-deploy-addon-local', 'static-deploy-addon-s3' ], $slugs );
    }

    private function uninstall(): void {
        $this->wpCli(
            [
                'plugin',
                'uninstall',
                'staticweb-deploy',
                '--deactivate',
                '--skip-delete',
            ]
        );
    }

    /**
     * @return string[]
     */
    private function getPluginTables(): array {
        $code = 'global $wpdb;'
            . ' echo json_encode( $wpdb->get_col( $wpdb->prepare( "SHOW TABLES LIKE %s",'
            . ' $wpdb->esc_like( $wpdb->prefix . "static_deploy_" ) . "%" ) ) );';
        return json_decode( (string) $this->wpCli( [ 'eval', $code ] )['final_line'], true );
    }
}
