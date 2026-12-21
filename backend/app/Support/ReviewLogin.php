<?php

namespace App\Support;

use App\Enums\AreaType;
use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\DocumentType;
use App\Models\DriverProfile;
use App\Models\ServiceArea;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleType;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Sign-in for the app stores' reviewers, who can't receive our text messages: two made-up numbers (a rider and an
 * approved driver) that take one fixed code, set by an admin under Settings → Store review login. Nothing is sent
 * for these numbers. Off, or with no code set, the two numbers can't sign in at all. Only a hash of the code is kept.
 */
final class ReviewLogin
{
    public const RIDER = '+12465550101';

    public const DRIVER = '+12465550102';

    /** Wrong codes allowed per number per hour before it locks. */
    public const MAX_FAILS = 10;

    public static function isPhone(string $phone): bool
    {
        return $phone === self::RIDER || $phone === self::DRIVER;
    }

    public static function on(): bool
    {
        return (bool) AppSetting::get('review.enabled', false);
    }

    public static function hasCode(): bool
    {
        return filled(AppSetting::get('review.code_hash'));
    }

    public static function usable(): bool
    {
        return self::on() && self::hasCode();
    }

    public static function codeHash(): ?string
    {
        return AppSetting::get('review.code_hash');
    }

    public static function locked(string $phone): bool
    {
        return (int) Cache::get(self::failKey($phone), 0) >= self::MAX_FAILS;
    }

    public static function failed(string $phone): void
    {
        Cache::add(self::failKey($phone), 0, 3600);
        Cache::increment(self::failKey($phone));
    }

    public static function unlock(): void
    {
        Cache::forget(self::failKey(self::RIDER));
        Cache::forget(self::failKey(self::DRIVER));
    }

    /** Turn it on or off; a non-empty $code replaces the code. Turning it on (re)makes the two accounts. */
    public static function save(bool $on, ?string $code = null): void
    {
        if (filled($code)) {
            AppSetting::put('review.code_hash', Hash::make($code));
        }
        AppSetting::put('review.enabled', $on);
        self::unlock();
        if ($on) {
            self::accounts();
        } else {
            // Off also signs the two accounts out of any phone still holding a session.
            User::query()->whereIn('phone', [self::RIDER, self::DRIVER])->get()->each(fn (User $u) => $u->tokens()->delete());
        }
    }

    /**
     * Makes or repairs the two accounts: a rider, and a driver who is approved with an approved car and papers,
     * so a reviewer reaches the real screens instead of "awaiting approval".
     *
     * @return array{rider: User, driver: User}
     */
    public static function accounts(): array
    {
        $area = ServiceArea::query()->where('type', AreaType::Service->value)->where('is_active', true)->orderBy('id')->first();
        if (! $area) {
            throw new RuntimeException('There is no active service area yet. Add one first.');
        }
        $domain = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'example.com';

        $rider = self::user(self::RIDER, UserRole::Rider, 'Store Reviewer', "review.rider@{$domain}");
        $driver = self::user(self::DRIVER, UserRole::Driver, 'Store Review Driver', "review.driver@{$domain}");

        $type = VehicleType::query()->where('key', 'standard')->value('key') ?? VehicleType::query()->orderBy('id')->value('key');
        $car = Vehicle::query()->firstOrNew(['plate' => 'REVIEW1']);
        $car->forceFill(['driver_id' => $driver->id, 'fleet_id' => null, 'make' => 'Toyota', 'model' => 'Corolla', 'colour' => 'White',
            'vehicle_type' => $type, 'status' => 'approved', 'approved_at' => $car->approved_at ?? now()])->save();

        $profile = DriverProfile::query()->firstOrNew(['user_id' => $driver->id]);
        $profile->forceFill(['service_area_id' => $area->id, 'status' => 'approved', 'status_note' => null,
            'current_vehicle_id' => $car->id, 'approved_at' => $profile->approved_at ?? now()])->save();

        // Approved placeholder papers (no files), the same way the load-test accounts get theirs.
        foreach ([[$profile, 'driver'], [$car, 'vehicle']] as [$owner, $kind]) {
            foreach (DocumentType::query()->applicable($kind, $area->id)->get() as $doc) {
                $paper = $owner->documents()->where('document_type_id', $doc->id)->where('status', 'approved')->first();
                if ($paper) {
                    if ($doc->requires_expiry) {
                        $paper->forceFill(['expires_at' => now()->addYear()])->save();
                    }

                    continue;
                }
                $owner->documents()->create(['document_type_id' => $doc->id, 'number' => $doc->requires_number ? 'REVIEW' : null,
                    'expires_at' => $doc->requires_expiry ? now()->addYear() : null, 'disk' => 'local', 'path' => 'review/none',
                    'original_name' => 'review.txt', 'mime' => 'text/plain', 'size' => 0, 'status' => 'approved', 'reviewed_at' => now()]);
            }
        }

        return ['rider' => $rider, 'driver' => $driver->fresh()];
    }

    private static function user(string $phone, UserRole $role, string $name, string $email): User
    {
        $user = User::query()->withTrashed()->where('phone', $phone)->first();
        if ($user && $user->role !== $role) {
            throw new RuntimeException("{$phone} is already a {$user->role->value} account, so it can't be the review {$role->value}.");
        }
        if (User::query()->withTrashed()->where('email', $email)->where('phone', '!=', $phone)->exists()) {
            throw new RuntimeException("{$email} is already used by another account.");
        }
        $user ??= new User(['phone' => $phone, 'role' => $role, 'name' => $name]);
        if ($user->trashed()) {
            $user->restore();
        }
        $user->forceFill(['email' => $user->email ?: $email, 'is_active' => true, 'phone_verified_at' => $user->phone_verified_at ?? now()])->save();

        return $user;
    }

    private static function failKey(string $phone): string
    {
        return 'review-login:fails:'.$phone;
    }
}
