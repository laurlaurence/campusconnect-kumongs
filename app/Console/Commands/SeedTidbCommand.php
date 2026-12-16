<?php

namespace App\Console\Commands;

use App\Models\Announcement;
use App\Models\Event;
use App\Models\EventRsvp;
use App\Models\Notification;
use App\Models\Schedule;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\AnnouncementSeeder;
use Database\Seeders\EventSeeder;
use Database\Seeders\NotificationSeeder;
use Database\Seeders\ScheduleSeeder;
use Database\Seeders\StudentSeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

class SeedTidbCommand extends Command
{
    protected $signature = 'campusconnect:seed-tidb
                            {--env-file=.env.tidb : Path to TiDB env file (relative to project root or absolute)}
                            {--dry-run : Verify target DB and report planned inserts without writing}
                            {--force : Skip interactive confirmation (still refuses destructive targets)}';

    protected $description = 'One-time idempotent seed against TiDB Cloud (TLS). Never runs on Render deploy.';

    /** @var array<string, string> */
    private array $tidbVars = [];

    public function handle(): int
    {
        try {
            $this->loadTidbEnvFile((string) $this->option('env-file'));
            $this->publishSeedCredentials();
            $passwordReport = $this->reportSeedPasswordStatus();

            $this->applyTidbDatabaseConfig();
            $this->assertSafeTarget();
            $this->verifyLiveConnection();
            $plan = $this->buildSeedPlan();
            $this->renderPlan($plan);

            $passwordsOk = $this->seedPasswordsAreValid($passwordReport);

            if ($this->option('dry-run')) {
                if (! $passwordsOk) {
                    $this->error('Dry-run DB checks passed, but SEED_* passwords are not ready (see status table).');
                    $this->line('Update .env.tidb so each SEED_* password is at least 12 characters, then re-run --dry-run.');

                    return self::FAILURE;
                }

                $this->info('Dry-run complete. No records were written. SEED_* passwords: PASS.');

                return self::SUCCESS;
            }

            if (! $passwordsOk) {
                throw new RuntimeException(
                    'SEED_* password validation failed. Fix statuses marked MISSING or TOO SHORT in .env.tidb (min 12 chars).'
                );
            }

            $pending = array_sum(array_column($plan, 'missing'));
            if ($pending === 0) {
                $this->info('Nothing to seed. All expected demo rows already exist.');

                return self::SUCCESS;
            }

            if (! $this->option('force') && ! $this->confirm('Apply idempotent seeders to this TiDB database?', false)) {
                $this->warn('Aborted. No records were written.');

                return self::SUCCESS;
            }

            $this->runSeeders();
            $this->info('Seeding finished. Existing rows were preserved (firstOrCreate only).');

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($this->redact($e->getMessage()));

            return self::FAILURE;
        }
    }

    private function loadTidbEnvFile(string $path): void
    {
        $full = $this->resolvePath($path);

        if (! is_file($full)) {
            throw new RuntimeException(
                "TiDB env file not found at {$path}. Copy .env.tidb.example to .env.tidb and fill secrets locally."
            );
        }

        $this->tidbVars = $this->parseEnvFile($full);

        foreach ($this->tidbVars as $key => $value) {
            // Override process env so env() / getenv() / $_ENV stay aligned with .env.tidb.
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $this->info('Loaded TiDB env file (values not printed).');
    }

    /**
     * Push credentials into runtime config so seeders do not depend on env() alone
     * (env() is unreliable when config is cached).
     */
    private function publishSeedCredentials(): void
    {
        $passwords = [];
        foreach (['SEED_ADMIN_PASSWORD', 'SEED_FACULTY_PASSWORD', 'SEED_STUDENT_PASSWORD'] as $key) {
            $passwords[$key] = $this->tidb($key, '');
            putenv("{$key}={$passwords[$key]}");
            $_ENV[$key] = $passwords[$key];
            $_SERVER[$key] = $passwords[$key];
        }

        config([
            'campusconnect.seed.passwords' => $passwords,
        ]);
    }

    /**
     * @return array<string, array{status: string, length: int}>
     */
    private function reportSeedPasswordStatus(): array
    {
        $report = [];
        $rows = [];

        foreach (['SEED_ADMIN_PASSWORD', 'SEED_FACULTY_PASSWORD', 'SEED_STUDENT_PASSWORD'] as $key) {
            $fromFile = $this->tidbVars[$key] ?? null;
            $fromConfig = config("campusconnect.seed.passwords.{$key}");
            $fromEnv = env($key);

            $value = is_string($fromFile) ? $fromFile : '';
            if ($value === '' && is_string($fromConfig)) {
                $value = $fromConfig;
            }
            if ($value === '' && is_string($fromEnv)) {
                $value = $fromEnv;
            }

            $length = strlen($value);
            if ($value === '') {
                $status = 'MISSING';
            } elseif ($length < 12) {
                $status = 'TOO SHORT';
            } else {
                $status = 'PASS';
            }

            $report[$key] = ['status' => $status, 'length' => $length];
            $rows[] = [$key, $status, $status === 'MISSING' ? '-' : (string) $length];
        }

        $this->info('SEED_* password validation (values hidden):');
        $this->table(['Variable', 'Status', 'Length'], $rows);

        return $report;
    }

    /**
     * @param  array<string, array{status: string, length: int}>  $report
     */
    private function seedPasswordsAreValid(array $report): bool
    {
        foreach ($report as $row) {
            if ($row['status'] !== 'PASS') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function parseEnvFile(string $fullPath): array
    {
        $vars = [];
        $lines = file($fullPath, FILE_IGNORE_NEW_LINES) ?: [];

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $value = substr($value, 1, -1);
            }

            $vars[$key] = $value;
        }

        return $vars;
    }

    private function applyTidbDatabaseConfig(): void
    {
        $host = $this->tidb('DB_HOST');
        $port = $this->tidb('DB_PORT', '4000');
        $database = $this->tidb('DB_DATABASE', 'campusconnect');
        $username = $this->tidb('DB_USERNAME');
        $password = $this->tidb('DB_PASSWORD');
        $sslCa = $this->tidb('MYSQL_ATTR_SSL_CA', '/etc/ssl/certs/ca-certificates.crt');
        $sslVerify = filter_var(
            $this->tidb('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', 'true'),
            FILTER_VALIDATE_BOOLEAN
        );

        if ($host === '' || $username === '' || $password === '') {
            throw new RuntimeException('DB_HOST, DB_USERNAME, and DB_PASSWORD are required in the TiDB env file.');
        }

        $options = [];
        if (extension_loaded('pdo_mysql')) {
            if ($sslCa !== '') {
                if (! is_file($sslCa)) {
                    throw new RuntimeException(
                        "MYSQL_ATTR_SSL_CA file not found. Set a valid CA path for TLS verification."
                    );
                }
                $options[PDO::MYSQL_ATTR_SSL_CA] = $sslCa;
            }
            $options[PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT] = $sslVerify;
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.host' => $host,
            'database.connections.mysql.port' => $port,
            'database.connections.mysql.database' => $database,
            'database.connections.mysql.username' => $username,
            'database.connections.mysql.password' => $password,
            'database.connections.mysql.options' => $options,
        ]);

        DB::purge('mysql');
        DB::reconnect('mysql');
    }

    private function assertSafeTarget(): void
    {
        $host = strtolower($this->tidb('DB_HOST'));
        $port = $this->tidb('DB_PORT', '4000');
        $database = $this->tidb('DB_DATABASE', 'campusconnect');
        $connection = $this->tidb('DB_CONNECTION', 'mysql');

        if ($connection !== 'mysql') {
            throw new RuntimeException('DB_CONNECTION must be mysql for TiDB seeding.');
        }

        if (in_array($host, ['localhost', '127.0.0.1', '0.0.0.0', '::1'], true)) {
            throw new RuntimeException('Refusing to seed: DB_HOST must not be localhost.');
        }

        if ($port !== '4000') {
            throw new RuntimeException('Refusing to seed: DB_PORT must be 4000 for TiDB Cloud.');
        }

        if ($database !== 'campusconnect') {
            throw new RuntimeException('Refusing to seed: DB_DATABASE must be campusconnect.');
        }

        $sslVerify = filter_var(
            $this->tidb('MYSQL_ATTR_SSL_VERIFY_SERVER_CERT', 'true'),
            FILTER_VALIDATE_BOOLEAN
        );
        if (! $sslVerify) {
            throw new RuntimeException('Refusing to seed: MYSQL_ATTR_SSL_VERIFY_SERVER_CERT must be true.');
        }
    }

    private function verifyLiveConnection(): void
    {
        $this->info('Verifying TiDB connectivity (read-only checks)...');

        $database = DB::selectOne('select database() as name');
        $name = is_object($database) ? (string) ($database->name ?? '') : '';

        if ($name !== 'campusconnect') {
            throw new RuntimeException("Connected database is '{$name}', expected campusconnect.");
        }

        $tables = (int) DB::selectOne(
            'select count(*) as c from information_schema.tables where table_schema = ?',
            ['campusconnect']
        )->c;

        if ($tables < 1) {
            throw new RuntimeException('No tables found in campusconnect. Run migrations before seeding.');
        }

        $this->table(
            ['Check', 'Result'],
            [
                ['database()', $name],
                ['table_count', (string) $tables],
                ['ssl_verify', 'required/true'],
                ['host', $this->maskHost($this->tidb('DB_HOST'))],
                ['port', '4000'],
            ]
        );
    }

    /**
     * @return list<array{entity: string, existing: int, expected: int, missing: int}>
     */
    private function buildSeedPlan(): array
    {
        $userEmails = [
            'admin@university.edu',
            'msantos@university.edu',
            'jreyes@university.edu',
            'adizon@university.edu',
            'cmendoza@university.edu',
            'student@university.edu',
            'maria@university.edu',
            'pedro@university.edu',
            'ana@university.edu',
            'carlo@university.edu',
        ];

        $existingUsers = User::query()->whereIn('email', $userEmails)->count();
        $announcementTitles = [
            'Enrollment for Second Semester Now Open',
            'Campus WiFi Maintenance — August 10',
            'Foundation Week Activities — August 18-22',
            'Scholarship Application Period Open',
            'Library Hours Extended During Exam Week',
        ];
        $existingAnnouncements = Announcement::query()->whereIn('title', $announcementTitles)->count();

        $eventTitles = [
            'University Foundation Week 2025',
            'IT Summit 2025: AI in the Real World',
            'Campus Job Fair 2025',
        ];
        $existingEvents = Event::query()->whereIn('title', $eventTitles)->count();

        $student = User::query()->where('email', 'student@university.edu')->first();
        $expectedSchedules = 7;
        $existingSchedules = $student
            ? Schedule::query()->where('user_id', $student->id)->count()
            : 0;

        $expectedNotifications = 5 + 3 + 2;
        $notificationUsers = User::query()
            ->whereIn('email', [
                'student@university.edu',
                'admin@university.edu',
                'msantos@university.edu',
            ])
            ->pluck('id');
        $existingNotifications = $notificationUsers->isEmpty()
            ? 0
            : Notification::query()->whereIn('user_id', $notificationUsers)->count();

        $studentEmails = [];
        $names = [
            'Juan dela Cruz', 'Maria Clara Santos', 'Jose Rizal Mercado', 'Andres Bonifacio',
            'Gabriela Silang', 'Emilio Aguinaldo', 'Apolinario Mabini', 'Melchora Aquino',
            'Antonio Luna', 'Gregorio del Pilar', 'Teresa Magbanua', 'Marcelo del Pilar',
            'Graciano Lopez Jaena', 'Juan Luna', 'Josefa Llanes Escoda', 'Diego Silang',
            'Lapu Lapu', 'Sultan Kudarat', 'Francisco Balagtas', 'Leona Florentino',
            'Trinidad Tecson', 'Macario Sakay', 'Jose Burgos', 'Paciano Rizal', 'Corazon Reyes',
        ];
        foreach ($names as $name) {
            $slug = strtolower(str_replace(' ', '.', $name));
            $studentEmails[] = "{$slug}@nemsu.edu.ph";
        }
        $existingStudents = Student::query()->whereIn('email', $studentEmails)->count();

        $foundation = Event::query()->where('title', 'University Foundation Week 2025')->first();
        $rsvpStudents = User::query()
            ->where('role', 'student')
            ->where('email', '!=', 'student@university.edu')
            ->count();
        $existingRsvps = ($foundation && $rsvpStudents > 0)
            ? EventRsvp::query()->where('event_id', $foundation->id)->count()
            : 0;
        $expectedRsvps = max($rsvpStudents, 4); // 5 seeded students minus primary test account

        return [
            ['entity' => 'users', 'existing' => $existingUsers, 'expected' => count($userEmails), 'missing' => max(0, count($userEmails) - $existingUsers)],
            ['entity' => 'announcements', 'existing' => $existingAnnouncements, 'expected' => count($announcementTitles), 'missing' => max(0, count($announcementTitles) - $existingAnnouncements)],
            ['entity' => 'events', 'existing' => $existingEvents, 'expected' => count($eventTitles), 'missing' => max(0, count($eventTitles) - $existingEvents)],
            ['entity' => 'event_rsvps (Foundation)', 'existing' => $existingRsvps, 'expected' => $expectedRsvps, 'missing' => max(0, $expectedRsvps - $existingRsvps)],
            ['entity' => 'schedules', 'existing' => min($existingSchedules, $expectedSchedules), 'expected' => $expectedSchedules, 'missing' => max(0, $expectedSchedules - $existingSchedules)],
            ['entity' => 'notifications', 'existing' => min($existingNotifications, $expectedNotifications), 'expected' => $expectedNotifications, 'missing' => max(0, $expectedNotifications - $existingNotifications)],
            ['entity' => 'students', 'existing' => $existingStudents, 'expected' => count($studentEmails), 'missing' => max(0, count($studentEmails) - $existingStudents)],
        ];
    }

    /**
     * @param  list<array{entity: string, existing: int, expected: int, missing: int}>  $plan
     */
    private function renderPlan(array $plan): void
    {
        $this->info('Seed plan (idempotent; existing rows will not be updated):');
        $this->table(
            ['Entity', 'Existing', 'Expected', 'Missing (approx)'],
            array_map(static fn (array $row) => [
                $row['entity'],
                (string) $row['existing'],
                (string) $row['expected'],
                (string) $row['missing'],
            ], $plan)
        );
    }

    private function runSeeders(): void
    {
        // Order preserves FKs. No fresh/refresh/wipe/truncate.
        $this->info('Running seeders in FK-safe order...');

        Artisan::call('db:seed', [
            '--class' => UserSeeder::class,
            '--force' => true,
        ], $this->output);

        Artisan::call('db:seed', [
            '--class' => AnnouncementSeeder::class,
            '--force' => true,
        ], $this->output);

        Artisan::call('db:seed', [
            '--class' => EventSeeder::class,
            '--force' => true,
        ], $this->output);

        Artisan::call('db:seed', [
            '--class' => ScheduleSeeder::class,
            '--force' => true,
        ], $this->output);

        Artisan::call('db:seed', [
            '--class' => NotificationSeeder::class,
            '--force' => true,
        ], $this->output);

        Artisan::call('db:seed', [
            '--class' => StudentSeeder::class,
            '--force' => true,
        ], $this->output);
    }

    private function tidb(string $key, ?string $default = null): string
    {
        if (array_key_exists($key, $this->tidbVars)) {
            return (string) $this->tidbVars[$key];
        }

        $value = env($key, $default);

        return is_string($value) || is_numeric($value) ? (string) $value : (string) $default;
    }

    private function resolvePath(string $path): string
    {
        if (preg_match('/^[A-Za-z]:\\\\|^\//', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }

    private function maskHost(string $host): string
    {
        if (strlen($host) <= 8) {
            return str_repeat('*', strlen($host));
        }

        return substr($host, 0, 4).str_repeat('*', max(3, strlen($host) - 8)).substr($host, -4);
    }

    private function redact(string $message): string
    {
        $redacted = $message;
        foreach ($this->tidbVars as $key => $value) {
            if ($value !== '' && (str_contains(strtoupper($key), 'PASSWORD') || str_contains(strtoupper($key), 'SECRET'))) {
                $redacted = str_replace($value, '[redacted]', $redacted);
            }
        }

        return $redacted;
    }
}
