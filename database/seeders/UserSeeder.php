<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use RuntimeException;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $adminPassword = $this->requiredPassword('SEED_ADMIN_PASSWORD');
        $facultyPassword = $this->requiredPassword('SEED_FACULTY_PASSWORD');
        $studentPassword = $this->requiredPassword('SEED_STUDENT_PASSWORD');

        // firstOrCreate: never overwrites password, role, or other attributes on existing users.
        User::firstOrCreate(
            ['email' => 'admin@university.edu'],
            [
                'name' => 'System Administrator',
                'password' => $adminPassword,
                'role' => 'admin',
                'email_verified_at' => now(),
            ]
        );

        $faculty = [
            ['Prof. Maria Santos', 'msantos@university.edu'],
            ['Prof. Jose Reyes', 'jreyes@university.edu'],
            ['Prof. Ana Dizon', 'adizon@university.edu'],
            ['Prof. Carlos Mendoza', 'cmendoza@university.edu'],
        ];

        foreach ($faculty as [$name, $email]) {
            User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => $facultyPassword,
                    'role' => 'faculty',
                    'email_verified_at' => now(),
                ]
            );
        }

        $students = [
            ['Juan dela Cruz', 'student@university.edu', '2021-00123'],
            ['Maria Santos', 'maria@university.edu', '2021-00456'],
            ['Pedro Reyes', 'pedro@university.edu', '2021-00789'],
            ['Ana Gonzales', 'ana@university.edu', '2021-01012'],
            ['Carlo Villanueva', 'carlo@university.edu', '2022-00111'],
        ];

        foreach ($students as [$name, $email, $sid]) {
            User::firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => $studentPassword,
                    'role' => 'student',
                    'student_id' => $sid,
                    'email_verified_at' => now(),
                ]
            );
        }

        $this->command?->info('Users seeded (1 admin, 4 faculty, 5 students). Existing accounts left unchanged.');
    }

    private function requiredPassword(string $key): string
    {
        // Prefer runtime config published by campusconnect:seed-tidb (survives config:cache).
        $value = config("campusconnect.seed.passwords.{$key}");

        if (! is_string($value) || $value === '') {
            $value = env($key);
        }

        if (! is_string($value) || trim($value) === '') {
            throw new RuntimeException(
                "{$key} status=MISSING. Set it in .env (local) or .env.tidb (TiDB seed). Min 12 characters."
            );
        }

        if (strlen($value) < 12) {
            throw new RuntimeException(
                "{$key} status=TOO SHORT (len=".strlen($value).'). Must be at least 12 characters.'
            );
        }

        return $value;
    }
}
