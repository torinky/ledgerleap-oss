<?php

namespace Tests\Feature;

use App\Enums\FolderPermissionType;
use App\Filament\Resources\TenantResource\Pages\CreateTenant;
use App\Models\Folder;
use App\Models\Ledger;
use App\Models\LedgerDefine;
use App\Models\NotificationType;
use App\Models\Organization;
use App\Models\Role;
use App\Models\RoleFolderPermission;
use App\Models\Tag;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Tests\TestCase;
use Tests\Traits\RefreshDatabaseWithTenant;

class SetupTenantCommandTest extends TestCase
{
    use RefreshDatabaseWithTenant;

    private const string EMAIL = 'first-admin@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpRefreshDatabaseWithTenant();
        $this->app[Kernel::class]->bootstrap();
    }

    private function runInteractively(string $password = 'a-long-passphrase', ?string $confirmation = null)
    {
        return $this->artisan('app:setup-tenant', [
            'tenant_id' => 'new-space',
            'name' => '本社',
            'admin_email' => self::EMAIL,
        ])
            ->expectsQuestion('Name', '最初の管理者')
            ->expectsQuestion('Password', $password)
            ->expectsQuestion('Confirm password', $confirmation ?? $password);
    }

    #[Test]
    public function it_creates_an_empty_space_and_the_admin_entered_at_the_prompt(): void
    {
        $usersBefore = User::count();
        $organizationsBefore = Organization::count();

        $this->runInteractively()->assertExitCode(0)->run();

        $tenant = Tenant::findOrFail('new-space');
        $this->assertSame('本社', $tenant->name);
        $this->assertDatabaseHas('domains', ['tenant_id' => 'new-space', 'domain' => 'new-space.localhost']);

        $admin = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertTrue(Hash::check('a-long-passphrase', $admin->password));
        $this->assertNotNull($admin->email_verified_at);
        $this->assertTrue($admin->hasAllRoles([Role::SUPER_ADMIN, 'All Users']));
        $this->assertTrue($admin->can('manage_users'));

        // 見本のデータと、既知のパスワードの利用者が入らない
        $this->assertSame($usersBefore + 1, User::count());
        $this->assertSame($organizationsBefore, Organization::count());
        $this->assertDatabaseMissing('users', ['email' => 'super_admin@ll.com']);
        $this->assertTrue(NotificationType::where('name', 'ledger_created')->exists());

        // 管理者の任命は活動履歴に残る
        $this->assertTrue($this->superAdminGrantIsLogged($admin));

        $tenant->run(function () use ($admin): void {
            $root = Folder::sole();
            $this->assertSame('/', $root->title);
            $this->assertSame($admin->id, $root->creator_id);
            $this->assertDatabaseHas('role_folder_permissions', [
                'role_id' => Role::findByName(Role::SUPER_ADMIN)->id,
                'folder_id' => $root->id,
                'permission' => FolderPermissionType::ADMIN->value,
            ]);
            $this->assertSame(0, LedgerDefine::count());
            $this->assertSame(0, Ledger::count());
            $this->assertSame(0, Tag::count());
        });
    }

    #[Test]
    public function it_uses_an_existing_user_and_keeps_customized_role_permissions(): void
    {
        $this->runInteractively()->assertExitCode(0)->run();
        Role::findByName('Viewer')->revokePermissionTo('view_folders');

        $user = User::factory()->create();
        $this->artisan('app:setup-tenant', [
            'tenant_id' => 'second-space',
            'name' => '支社',
            'admin_email' => $user->email,
            '--no-interaction' => true,
        ])->assertExitCode(0)->run();

        $this->assertTrue($user->fresh()->hasRole(Role::SUPER_ADMIN));
        $this->assertFalse(Role::findByName('Viewer')->hasPermissionTo('view_folders'));
        $this->assertSame(1, Tenant::findOrFail('second-space')->run(fn () => Folder::count()));
    }

    #[Test]
    public function it_creates_nothing_when_the_password_is_not_acceptable(): void
    {
        $this->runInteractively('short')->assertExitCode(1)->run();
        $this->runInteractively('a-long-passphrase', 'another-passphrase')->assertExitCode(1)->run();

        $this->assertNull(Tenant::find('new-space'));
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
    }

    #[Test]
    public function it_creates_nothing_when_the_admin_is_missing_and_no_one_can_answer(): void
    {
        $this->artisan('app:setup-tenant', [
            'tenant_id' => 'new-space',
            'name' => '本社',
            'admin_email' => self::EMAIL,
            '--no-interaction' => true,
        ])->assertExitCode(1)->run();

        $this->assertNull(Tenant::find('new-space'));
    }

    #[Test]
    public function it_fails_if_the_tenant_already_exists(): void
    {
        Tenant::create(['id' => 'new-space']);

        $this->artisan('app:setup-tenant', [
            'tenant_id' => 'new-space',
            'name' => '本社',
            'admin_email' => self::EMAIL,
        ])
            ->expectsOutput("Tenant with ID 'new-space' already exists.")
            ->assertExitCode(1)
            ->run();
    }

    #[Test]
    public function it_leaves_nothing_behind_when_it_fails_halfway(): void
    {
        RoleFolderPermission::creating(fn () => throw new RuntimeException('途中の失敗'));

        $this->runInteractively()->assertExitCode(1)->run();

        $this->assertNull(Tenant::find('new-space'));
        $this->assertDatabaseMissing('domains', ['tenant_id' => 'new-space']);
        $this->assertDatabaseMissing('folders', ['tenant_id' => 'new-space']);
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertNotSame('new-space', tenant()?->getTenantKey());
        $this->assertFalse(app(ActivityLogStatus::class)->disabled());
    }

    #[Test]
    #[TestWith([''])]
    #[TestWith(['a/b'])]
    #[TestWith(['本社'])]
    #[TestWith(['Main'])]
    #[TestWith(['login'])]
    #[TestWith(['app'])]
    #[TestWith(['build'])]
    public function it_rejects_an_id_that_cannot_be_opened_as_a_url(string $id): void
    {
        $admin = User::factory()->create();

        $this->artisan('app:setup-tenant', [
            'tenant_id' => $id,
            'name' => '本社',
            'admin_email' => $admin->email,
        ])->assertExitCode(1)->run();

        $this->assertNull(Tenant::find($id));
    }

    #[Test]
    public function the_admin_screen_rejects_an_unusable_id_and_a_deleted_admin(): void
    {
        $this->runInteractively()->assertExitCode(0)->run();
        $this->actingAs(User::where('email', self::EMAIL)->firstOrFail());
        $deleted = User::factory()->create();
        $deleted->delete();

        Livewire::test(CreateTenant::class)
            ->fillForm(['name' => '支社', 'id' => 'login', 'admin_email' => $deleted->email])
            ->call('create')
            ->assertHasFormErrors(['id', 'admin_email']);
    }

    private function superAdminGrantIsLogged(User $subject, ?User $causer = null): bool
    {
        $roleId = Role::findByName(Role::SUPER_ADMIN)->id;

        return Activity::query()
            ->whereMorphedTo('subject', $subject)
            ->where('event', 'attached')
            ->when($causer, fn ($query) => $query->whereMorphedTo('causer', $causer))
            ->get()
            ->contains(fn (Activity $activity): bool => in_array($roleId, $activity->getProperty('related_model_ids', []), true));
    }

    #[Test]
    public function the_admin_screen_also_creates_an_empty_space(): void
    {
        $this->runInteractively()->assertExitCode(0)->run();
        $admin = User::where('email', self::EMAIL)->firstOrFail();
        $this->actingAs($admin);
        $appointee = User::factory()->create();
        $usersBefore = User::count();

        Livewire::test(CreateTenant::class)
            ->fillForm([
                'name' => '支社',
                'id' => 'second-space',
                'description' => '支社の記録',
                'admin_email' => $appointee->email,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $tenant = Tenant::findOrFail('second-space');
        $this->assertSame('支社', $tenant->name);
        $this->assertTrue($this->superAdminGrantIsLogged($appointee, $admin));
        $this->assertSame('支社の記録', $tenant->description);
        $this->assertSame($usersBefore, User::count());
        $tenant->run(function (): void {
            $this->assertSame(1, Folder::count());
            $this->assertSame(0, LedgerDefine::count());
        });
    }
}
