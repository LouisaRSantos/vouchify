<?php

namespace App\Console\Commands;

use App\Models\ActivityLog;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class MakeAdmin extends Command
{
    protected $signature = 'vouchify:make-admin';

    protected $description = 'Create an active admin account (use it once for the first admin)';

    public function handle(): int
    {
        $role = Role::where('code', 'admin')->first();
        if (! $role) {
            $this->error('The admin role is missing. Run php artisan db:seed first.');

            return self::FAILURE;
        }

        $input = [
            'name' => trim((string) $this->ask('Name')),
            'email' => Str::lower(trim((string) $this->ask('Email'))),
            'password' => (string) $this->secret('Password (at least 8 characters)'),
            'password_confirmation' => (string) $this->secret('Password again'),
        ];

        $check = Validator::make($input, [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
        ]);
        if ($check->fails()) {
            foreach ($check->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = DB::transaction(function () use ($input, $role) {
            $user = new User;
            $user->forceFill([
                'name' => $input['name'],
                'email' => $input['email'],
                'password' => $input['password'],
                'role_id' => $role->id,
                'is_active' => true,
            ])->save();

            ActivityLog::record('user.created', 'system', subject: $user, meta: [
                'after' => ['name' => $user->name, 'email' => $user->email, 'role' => $role->code, 'is_active' => true],
            ]);

            return $user;
        });

        $this->info("Admin {$user->email} created. Sign in at /login.");

        return self::SUCCESS;
    }
}
