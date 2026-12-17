<?php

namespace App\Filament\Resources\InternResource\Pages;

use App\Filament\Resources\InternResource;
use App\Services\WorkerAccountService;
use Filament\Resources\Pages\EditRecord;

class EditIntern extends EditRecord
{
    protected static string $resource = InternResource::class;

    protected function getHeaderActions(): array
    {
        return [
            InternResource::createAccountAction(),
            InternResource::workerDeleteAction(),
        ];
    }

    /**
     * Ending the contract here (an ended status, or an end date already past) switches the account off and
     * signs it out like the end-contract action; taking the worker back on switches it on again.
     */
    protected function afterSave(): void
    {
        if (! $this->record->wasChanged(['status', 'end_date'])) {
            return;
        }

        app(WorkerAccountService::class)->syncContractStatus($this->record, $this->record->getPrevious()['status'] ?? $this->record->status);
    }
}
