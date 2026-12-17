<?php

namespace App\Console\Commands;

use App\Enums\AreaType;
use App\Enums\UserRole;
use App\Models\Fleet;
use App\Models\ServiceArea;
use App\Models\User;
use App\Support\Phone;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Makes (or resets) a demo fleet owner for trying the fleet portal: a login with a fresh password and an approved
 * fleet it owns. Safe to run again: it gives the same login a new password and leaves the fleet's cars, vans and
 * drivers as they are.
 *   php artisan bentorm:demo-fleet
 *   php artisan bentorm:demo-fleet --email=me@example.com --phone=2465550100 --fleet="Demo Vans"
 */
class DemoFleet extends Command
{
    protected $signature = 'bentorm:demo-fleet {--email=demo.fleet@ridecoop.net : Email to sign in with} {--phone=+12465550100 : Phone of the demo owner (not a real number by default)} {--name=Demo Fleet Owner} {--fleet=Demo Vans : Name of the fleet}';

    protected $description = 'Create or reset a demo fleet owner login with an approved fleet';

    public function handle(): int
    {
        $email = mb_strtolower(trim((string) $this->option('email')));
        $phone = Phone::normalise((string) $this->option('phone'));

        $user = User::query()->where('phone', $phone)->first();
        $emailOwner = User::query()->where('email', $email)->first();
        if ($emailOwner && $emailOwner->id !== $user?->id) {
            $this->error("{$email} is already used by another account ({$emailOwner->phone}). Give a different --email, or that account's --phone.");

            return self::FAILURE;
        }
        if ($user?->role === UserRole::Admin) {
            $this->error("{$phone} is an admin account; admins can't sign in to the fleet portal. Give a different --phone.");

            return self::FAILURE;
        }
        $area = ServiceArea::query()->where('type', AreaType::Service->value)->where('is_active', true)->orderBy('id')->first();
        if (! $area) {
            $this->error('There is no active service area yet. Add one in the admin panel first.');

            return self::FAILURE;
        }

        $password = Str::password(14, symbols: false);
        $user ??= new User(['phone' => $phone, 'role' => UserRole::Rider, 'name' => (string) $this->option('name')]);
        $user->forceFill(['email' => $email, 'password' => $password, 'is_active' => true, 'phone_verified_at' => $user->phone_verified_at ?? now()])->save();

        $fleet = $user->fleets()->where('name', (string) $this->option('fleet'))->first();
        if (! $fleet) {
            $fleet = Fleet::query()->create(['name' => (string) $this->option('fleet'), 'phone' => $phone, 'email' => $email, 'service_area_id' => $area->id]);
            $fleet->users()->attach($user->id, ['role' => 'owner']);
        }
        if ($fleet->status !== 'approved') {
            $fleet->forceFill(['status' => 'approved', 'approved_at' => now()])->save();
        }

        $host = config('bentorm.fleet_host') ?: config('bentorm.admin_host');
        $this->info('Demo fleet owner ready:');
        $this->line('  sign in at : '.($host ? "https://{$host}/fleet" : '/fleet on the admin address'));
        $this->line("  email      : {$email}");
        $this->line("  password   : {$password}");
        $this->line("  fleet      : {$fleet->name} (approved, {$area->name})");
        $this->warn('Keep this password to yourself. Run the command again for a new one.');

        return self::SUCCESS;
    }
}
