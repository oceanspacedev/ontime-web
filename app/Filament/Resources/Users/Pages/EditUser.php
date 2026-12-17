<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            UserResource::impersonateAction()->record($this->getRecord()),
            DeleteAction::make(),
        ];
    }

    protected function afterSave(): void
    {
        $this->record->clearUnusedDataAccess();
    }
}
