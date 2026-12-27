<?php

namespace App\Filament\Resources\TenantResource\Pages;

use App\Filament\Resources\TenantResource;
use App\Models\User;
use App\Services\TenantSetupService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Models\Domain;
use Throwable;

class CreateTenant extends CreateRecord
{
    protected static string $resource = TenantResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        $domain = TenantSetupService::domainFor($data['id']);

        // Domain existence check
        if (Domain::where('domain', $domain)->exists()) {
            Notification::make()
                ->title(__('tenant.creation_failed'))
                ->body(__('tenant.domain_already_exists', ['domain' => $domain]))
                ->danger()
                ->send();
            $this->halt();
        }

        try {
            $tenant = app(TenantSetupService::class)->create(
                $data['id'],
                $data['name'],
                User::query()->where('email', $data['admin_email'])->firstOrFail(),
                $data['description'] ?? null,
            );
        } catch (Throwable $e) {
            report($e);

            Notification::make()
                ->title(__('tenant.creation_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            $this->halt();
        }

        Notification::make()
            ->title(__('tenant.creation_successful'))
            ->success()
            ->send();

        return $tenant;
    }
}
