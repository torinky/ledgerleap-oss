<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Models\User;
use App\Rules\AvailableTenantId;
use App\Services\TenantSetupService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Stancl\Tenancy\Database\Models\Domain;
use Throwable;

/**
 * 空のスペースを作り、管理者を割り当てる。
 *
 * 指定したメールアドレスの利用者がいなければ、名前とパスワードを聞いて作る。
 * パスワードはコマンドの履歴に残るため、引数では受け取らない。
 */
class SetupTenant extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:setup-tenant {tenant_id : The ID of the tenant} {name : The name of the tenant} {admin_email : The email of the admin user (created if it does not exist)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create an empty tenant and its admin user';

    public function handle(TenantSetupService $tenantSetupService): int
    {
        $tenantId = $this->argument('tenant_id');
        $name = $this->argument('name');
        $adminEmail = $this->argument('admin_email');
        $domain = TenantSetupService::domainFor($tenantId);

        if (Tenant::find($tenantId)) {
            $this->error("Tenant with ID '{$tenantId}' already exists.");

            return self::FAILURE;
        }

        $idErrors = Validator::make(['id' => $tenantId], ['id' => [new AvailableTenantId]])->errors();

        if ($idErrors->isNotEmpty()) {
            $this->error($idErrors->first());

            return self::FAILURE;
        }

        if (Domain::where('domain', $domain)->exists()) {
            $this->error("Domain '{$domain}' already exists.");

            return self::FAILURE;
        }

        $admin = User::query()->where('email', $adminEmail)->first() ?? $this->askForNewAdmin($adminEmail);

        if (! $admin) {
            return self::FAILURE;
        }

        $this->info("Creating tenant: {$tenantId} ({$name})");

        try {
            $tenantSetupService->create($tenantId, $name, $admin);
        } catch (Throwable $e) {
            report($e);
            $this->error('An error occurred: '.$e->getMessage());
            $this->warn('Nothing was created.');

            return self::FAILURE;
        }

        $this->info("Tenant '{$tenantId}' is ready. Sign in as {$adminEmail}.");

        return self::SUCCESS;
    }

    /** 名前とパスワードを聞き、まだ保存していない利用者を返す。入力が正しくなければ null。 */
    private function askForNewAdmin(string $email): ?User
    {
        if (! $this->input->isInteractive()) {
            $this->error("User '{$email}' does not exist. Run this command interactively to create the admin user.");

            return null;
        }

        $this->info("User '{$email}' does not exist. Creating a new admin user.");

        $input = [
            'email' => $email,
            'name' => $this->ask('Name'),
            'password' => $this->secret('Password'),
            'password_confirmation' => $this->secret('Confirm password'),
        ];

        // unique は削除済みの利用者も数える。同じメールアドレスでは作り直せないため、ここで止める
        $validator = Validator::make($input, [
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'name' => ['required', 'string', 'max:255'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return null;
        }

        return (new User)->forceFill([
            'email' => $email,
            'name' => $input['name'],
            'password' => $input['password'],
            'email_verified_at' => now(),
        ]);
    }
}
