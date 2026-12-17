<?php declare(strict_types=1);

namespace StaticDeploy;

use PHPUnit\Framework\TestCase;

final class UninstallTest extends TestCase {

    use ITTrait;

    public function testUninstall(): void
    {
        $this->wpCli(
            [
                'plugin',
                'uninstall',
                'staticweb-deploy',
                '--deactivate',
                '--skip-delete',
            ]
        );

        try {
            $this->assertSame( [], $this->getPluginTables() );
        } finally {
            // Reactivate so that when running tests against the dev server,
            // I don't have to manually activate it again.
            $this->wpCli( [ 'plugin', 'activate', 'staticweb-deploy' ] );
        }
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
