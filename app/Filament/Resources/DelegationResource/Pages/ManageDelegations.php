<?php

namespace App\Filament\Resources\DelegationResource\Pages;

use App\Filament\Resources\DelegationResource;
use App\Models\Delegation;
use App\Services\DelegationService;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Validation\ValidationException;

class ManageDelegations extends ManageRecords
{
    protected static string $resource = DelegationResource::class;

    /**
     * Allowed to delegate but holding nothing to give: say why the button
     * is missing.
     */
    public function getSubheading(): ?string
    {
        $user = auth()->user();
        $service = app(DelegationService::class);

        return $user !== null && $user->can(DelegationService::PERMISSION_GRANT) && ! $service->canRecord($user)
            ? __('ui.delegation_nothing_to_give')
            : null;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                ->label(__('ui.delegation_give'))
                ->createAnother(false)
                ->using(function (array $data, Actions\CreateAction $action): ?Delegation {
                    try {
                        return app(DelegationService::class)->grant(auth()->user(), $data);
                    } catch (ValidationException $exception) {
                        Notification::make()->danger()
                            ->title(__('ui.delegation_not_given'))
                            ->body(collect($exception->errors())->flatten()->implode(' '))
                            ->send();
                        $action->halt();

                        return null;
                    }
                })
                ->successNotificationTitle(__('ui.delegation_given')),
        ];
    }
}
