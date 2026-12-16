<?php

namespace Tests\Unit;

use Tests\TestCase;

class SeedTidbCommandTest extends TestCase
{
    public function test_seed_tidb_command_is_registered(): void
    {
        $this->artisan('campusconnect:seed-tidb', ['--help' => true])
            ->assertSuccessful();
    }

    public function test_seed_tidb_requires_env_file(): void
    {
        $this->artisan('campusconnect:seed-tidb', [
            '--env-file' => '.env.tidb.missing-for-test',
            '--dry-run' => true,
        ])->assertFailed();
    }

    public function test_user_seeder_requires_seed_passwords(): void
    {
        putenv('SEED_ADMIN_PASSWORD');
        putenv('SEED_FACULTY_PASSWORD');
        putenv('SEED_STUDENT_PASSWORD');
        unset(
            $_ENV['SEED_ADMIN_PASSWORD'],
            $_ENV['SEED_FACULTY_PASSWORD'],
            $_ENV['SEED_STUDENT_PASSWORD'],
            $_SERVER['SEED_ADMIN_PASSWORD'],
            $_SERVER['SEED_FACULTY_PASSWORD'],
            $_SERVER['SEED_STUDENT_PASSWORD']
        );
        config(['campusconnect.seed.passwords' => []]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('MISSING');

        $this->seed(\Database\Seeders\UserSeeder::class);
    }

    public function test_user_seeder_rejects_short_passwords(): void
    {
        config([
            'campusconnect.seed.passwords' => [
                'SEED_ADMIN_PASSWORD' => 'shortpass1', // 10 chars
                'SEED_FACULTY_PASSWORD' => 'facultyok12', // 12 chars
                'SEED_STUDENT_PASSWORD' => 'studentok1', // 10 chars
            ],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('TOO SHORT');

        $this->seed(\Database\Seeders\UserSeeder::class);
    }

    public function test_gitignore_excludes_env_tidb(): void
    {
        $gitignore = file_get_contents(base_path('.gitignore'));
        $this->assertNotFalse($gitignore);
        $this->assertStringContainsString('.env.tidb', $gitignore);
        $this->assertFileExists(base_path('.env.tidb.example'));
    }

    public function test_deploy_start_does_not_auto_seed(): void
    {
        $start = file_get_contents(base_path('deploy/start.sh'));
        $this->assertNotFalse($start);
        $this->assertStringContainsString('migrate --force', $start);
        $this->assertDoesNotMatchRegularExpression('/^\s*php artisan db:seed/m', $start);
        $this->assertDoesNotMatchRegularExpression('/campusconnect:seed-tidb/m', $start);
    }
}
