<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Keeps a Routind user's account in UKP Routind Academy (ukp.routind.com, connection tryout_db) in step.
 *
 * Rows are never deleted there: a participant's exam history hangs off the account, so removing
 * access only deactivates it. Every method reports a failure and returns false instead of throwing,
 * so an unreachable UKP database never blocks Routind itself.
 */
class TryoutUkpAccount
{
    private const CONNECTION = 'tryout_db';

    public function exists(string $email): bool
    {
        return $this->attempt(fn () => DB::connection(self::CONNECTION)->table('users')
            ->where('email', self::email($email))
            ->where('is_active', true)
            ->exists());
    }

    /**
     * Give access: create the participant, or update and reactivate an existing account.
     * The password hash is copied, so the Routind password works in UKP too.
     */
    public function grant(string $email, string $name, ?string $phone, string $passwordHash, ?string $previousEmail = null): bool
    {
        return $this->attempt(function () use ($email, $name, $phone, $passwordHash, $previousEmail) {
            $users = DB::connection(self::CONNECTION)->table('users');
            $existing = (clone $users)->where('email', self::email($previousEmail ?? $email))->first()
                ?? (clone $users)->where('email', self::email($email))->first();
            $now = now();
            $values = [
                'name' => $name,
                'email' => self::email($email),
                'phone' => $phone,
                'password' => $passwordHash,
                'is_active' => true,
                'updated_at' => $now,
            ];

            if ($existing !== null) {
                // An existing account keeps its role and source (for example an UKP admin).
                (clone $users)->where('id', $existing->id)->update($values);
            } else {
                (clone $users)->insert([
                    ...$values,
                    'role' => 'peserta',
                    'source' => 'routind',
                    'email_verified_at' => $now,
                    'created_at' => $now,
                ]);
            }

            return true;
        });
    }

    /**
     * Take access away. The account stays, deactivated, so it can be given back later.
     */
    public function revoke(string $email): bool
    {
        return $this->update($email, ['is_active' => false]);
    }

    public function syncPassword(string $email, string $passwordHash): bool
    {
        return $this->update($email, ['password' => $passwordHash]);
    }

    /**
     * Name, phone and (when it changed) email, for an account that already exists.
     */
    public function syncProfile(string $email, string $name, ?string $phone, ?string $previousEmail = null): bool
    {
        return $this->update($previousEmail ?? $email, [
            'name' => $name,
            'phone' => $phone,
            'email' => self::email($email),
        ]);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function update(string $email, array $values): bool
    {
        return $this->attempt(function () use ($email, $values) {
            DB::connection(self::CONNECTION)->table('users')
                ->where('email', self::email($email))
                ->update([...$values, 'updated_at' => now()]);

            return true;
        });
    }

    private function attempt(callable $callback): bool
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            report($e);

            return false;
        }
    }

    private static function email(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
