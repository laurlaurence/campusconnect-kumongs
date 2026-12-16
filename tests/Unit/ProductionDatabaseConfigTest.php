<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;

class ProductionDatabaseConfigTest extends TestCase
{
    public function test_production_mysql_defaults_are_tidb_oriented(): void
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'config'.DIRECTORY_SEPARATOR.'database.php';
        $contents = file_get_contents($path);

        $this->assertNotFalse($contents);
        $this->assertStringContainsString("env('APP_ENV') === 'production'", $contents);
        $this->assertStringContainsString("'4000'", $contents);
        $this->assertStringContainsString("'campusconnect'", $contents);
        $this->assertStringContainsString('/etc/ssl/certs/ca-certificates.crt', $contents);
        $this->assertStringContainsString('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', $contents);
        $this->assertStringContainsString('PDO::MYSQL_ATTR_SSL_CA', $contents);
    }

    public function test_deploy_start_script_refuses_localhost_and_destructive_migrate(): void
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'deploy'.DIRECTORY_SEPARATOR.'start.sh';
        $contents = file_get_contents($path);

        $this->assertNotFalse($contents);
        $this->assertStringContainsString('migrate --force', $contents);
        $this->assertDoesNotMatchRegularExpression('/^\s*php artisan migrate:(fresh|refresh)/m', $contents);
        $this->assertDoesNotMatchRegularExpression('/^\s*php artisan db:wipe/m', $contents);
        $this->assertDoesNotMatchRegularExpression('/^\s*php artisan db:seed/m', $contents);
        $this->assertStringContainsString('DB_HOST must not be localhost', $contents);
        $this->assertStringContainsString('apache2-foreground', $contents);
    }

    public function test_render_yaml_contains_required_tidb_env(): void
    {
        $path = dirname(__DIR__, 2).DIRECTORY_SEPARATOR.'render.yaml';
        $contents = file_get_contents($path);

        $this->assertNotFalse($contents);
        $this->assertStringContainsString('runtime: docker', $contents);
        $this->assertStringContainsString('region: singapore', $contents);
        $this->assertStringContainsString('plan: free', $contents);
        $this->assertStringContainsString('healthCheckPath: /api/v1/health', $contents);
        $this->assertStringContainsString('DB_CONNECTION', $contents);
        $this->assertStringContainsString('DB_PORT', $contents);
        $this->assertStringContainsString('"4000"', $contents);
        $this->assertStringContainsString('campusconnect', $contents);
        $this->assertStringContainsString('MYSQL_ATTR_SSL_CA', $contents);
        $this->assertStringContainsString('APP_DEBUG', $contents);
        $this->assertStringContainsString('"false"', $contents);
    }
}
