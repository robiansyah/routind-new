<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\ServiceLaunch;
use App\Services\TryoutUkpAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The UKP Routind Academy database is replaced by an in-memory SQLite one with the same users columns.
 */
class TryoutUkpAccountTest extends TestCase
{
    private TryoutUkpAccount $ukp;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.tryout_db' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('tryout_db');

        Schema::connection('tryout_db')->create('users', function ($table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->string('role', 20)->default('peserta');
            $table->boolean('is_active')->default(true);
            $table->string('source', 20)->default('manual');
            $table->string('phone', 30)->nullable();
            $table->timestamps();
        });

        $this->ukp = new TryoutUkpAccount;
    }

    private function row(string $email): ?object
    {
        return DB::connection('tryout_db')->table('users')->where('email', $email)->first();
    }

    public function test_granting_access_creates_a_routind_participant_with_the_same_password(): void
    {
        $this->assertTrue($this->ukp->grant('Dewi@Example.com', 'Dewi Lestari', '081234567890', '$2y$hash'));

        $row = $this->row('dewi@example.com');
        $this->assertSame('Dewi Lestari', $row->name);
        $this->assertSame('$2y$hash', $row->password);
        $this->assertSame('peserta', $row->role);
        $this->assertSame('routind', $row->source);
        $this->assertSame(1, (int) $row->is_active);
        $this->assertNotNull($row->email_verified_at);
        $this->assertTrue($this->ukp->exists('dewi@example.com'));
    }

    public function test_granting_again_updates_and_keeps_the_role_and_source(): void
    {
        DB::connection('tryout_db')->table('users')->insert([
            'name' => 'Admin UKP', 'email' => 'admin@example.com', 'password' => 'old',
            'role' => 'admin', 'source' => 'manual', 'is_active' => false,
        ]);

        $this->ukp->grant('admin@example.com', 'Admin Baru', null, 'new');

        $row = $this->row('admin@example.com');
        $this->assertSame(['Admin Baru', 'new', 'admin', 'manual', 1], [$row->name, $row->password, $row->role, $row->source, (int) $row->is_active]);
        $this->assertSame(1, DB::connection('tryout_db')->table('users')->count());
    }

    public function test_a_changed_email_moves_the_existing_account(): void
    {
        $this->ukp->grant('lama@example.com', 'Dewi', null, 'hash');
        $this->ukp->grant('baru@example.com', 'Dewi', null, 'hash', 'lama@example.com');
        $this->ukp->syncProfile('lebih-baru@example.com', 'Dewi L', '0899', 'baru@example.com');

        $this->assertSame(1, DB::connection('tryout_db')->table('users')->count());
        $this->assertSame('0899', $this->row('lebih-baru@example.com')->phone);
    }

    public function test_revoking_deactivates_instead_of_deleting(): void
    {
        $this->ukp->grant('dewi@example.com', 'Dewi', null, 'hash');

        $this->assertTrue($this->ukp->revoke('dewi@example.com'));
        $this->assertSame(0, (int) $this->row('dewi@example.com')->is_active);
        $this->assertFalse($this->ukp->exists('dewi@example.com'));
        $this->assertFalse((new ServiceLaunch)->isRegistered(new User(['email' => 'dewi@example.com']), 'tryout-ukp'));

        $this->ukp->grant('dewi@example.com', 'Dewi', null, 'hash');
        $this->assertTrue((new ServiceLaunch)->isRegistered(new User(['email' => 'dewi@example.com']), 'tryout-ukp'));
    }

    public function test_password_changes_follow_and_unknown_users_are_ignored(): void
    {
        $this->ukp->grant('dewi@example.com', 'Dewi', null, 'old');

        $this->assertTrue($this->ukp->syncPassword('DEWI@example.com', 'new'));
        $this->assertTrue($this->ukp->syncPassword('nobody@example.com', 'new'));
        $this->assertSame('new', $this->row('dewi@example.com')->password);
        $this->assertSame(1, DB::connection('tryout_db')->table('users')->count());
    }

    public function test_an_unreachable_database_reports_instead_of_breaking_routind(): void
    {
        Exceptions::fake();
        config(['database.connections.tryout_db' => ['driver' => 'sqlite', 'database' => '/nonexistent/ukp.sqlite', 'prefix' => '']]);
        DB::purge('tryout_db');

        $this->assertFalse($this->ukp->grant('dewi@example.com', 'Dewi', null, 'hash'));
        $this->assertFalse($this->ukp->exists('dewi@example.com'));
        Exceptions::assertReportedCount(2);
    }
}
