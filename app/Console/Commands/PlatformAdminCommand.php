<?php

namespace App\Console\Commands;

use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Notifications\PlatformPasswordLink;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password as PasswordRule;

/**
 * Creates the first platform admin on a new server, or gets someone back in.
 *
 *   php artisan platform:admin you@example.com --name="Your Name"   create; asks for a password
 *   php artisan platform:admin you@example.com --link               email a set-password link instead
 *   php artisan platform:admin you@example.com --reset-2fa          connect a new authenticator app at next sign-in
 */
class PlatformAdminCommand extends Command
{
    protected $signature = 'platform:admin
        {email : The team member\'s email}
        {--name= : Name, when creating}
        {--role=admin : admin or support, when creating}
        {--link : Email a link to set the password instead of typing one}
        {--reset-2fa : Remove their authenticator app so they set it up again}';

    protected $description = 'Create a platform admin, set their password, or reset their 2FA';

    public function handle(): int
    {
        $email = Str::lower($this->argument('email'));
        $admin = PlatformAdmin::where('email', $email)->first();

        if (! $admin) {
            $name = $this->option('name') ?: $this->ask('Name');
            $role = $this->option('role');

            $validator = Validator::make(['email' => $email, 'name' => $name, 'role' => $role], [
                'email' => ['required', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'role' => ['required', 'in:'.implode(',', PlatformAdmin::ROLES)],
            ]);
            if ($validator->fails()) {
                $this->error($validator->errors()->first());

                return self::FAILURE;
            }

            $admin = PlatformAdmin::create(['name' => $name, 'email' => $email, 'role' => $role, 'password' => Str::random(64), 'is_active' => true]);
            PlatformAuditLog::record('team.added', "Added {$admin->name} ({$admin->email}) as {$admin->role} from the command line", meta: ['member_id' => $admin->id]);
            $this->info("Created {$admin->role} account for {$admin->email}.");
        } elseif (! $this->option('reset-2fa') && ! $this->option('link') && ! $this->confirm("{$admin->email} already exists. Set a new password?", true)) {
            return self::SUCCESS;
        }

        if ($this->option('reset-2fa')) {
            $admin->forceFill(['two_factor_secret' => null, 'two_factor_recovery_codes' => null, 'two_factor_confirmed_at' => null, 'is_active' => true])->save();
            PlatformAuditLog::record('team.two_factor_reset', "Reset {$admin->name}'s authenticator app from the command line", meta: ['member_id' => $admin->id]);
            $this->info('Authenticator app removed. They will connect a new one at next sign-in.');

            if ($admin->wasRecentlyCreated === false) {
                return self::SUCCESS;
            }
        }

        if ($this->option('link')) {
            $admin->notify(new PlatformPasswordLink(Password::broker('platform_admins')->createToken($admin), invite: $admin->last_login_at === null));
            $this->info("Emailed a set-password link to {$admin->email}.");

            return self::SUCCESS;
        }

        $password = $this->secret('Password (12+ characters)');
        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $this->secret('Repeat the password')],
            ['password' => ['required', 'confirmed', PasswordRule::min(12)]],
        );
        if ($validator->fails()) {
            $this->error($validator->errors()->first());

            return self::FAILURE;
        }

        $admin->forceFill(['password' => $password, 'is_active' => true])->save();
        PlatformAuditLog::record('password.reset', "Set {$admin->name}'s password from the command line", meta: ['member_id' => $admin->id]);
        $this->info('Password set. Sign in at '.route('platform.login').' and connect an authenticator app.');

        return self::SUCCESS;
    }
}
