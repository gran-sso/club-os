<?php

namespace App\Filament\Resources\Accounts\Pages;

use App\Domain\Shared\Enums\AccountType;
use App\Filament\Resources\Accounts\AccountResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAccount extends CreateRecord
{
    protected static string $resource = AccountResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (AccountResource::isExpenseHeadOnlyMode()) {
            $data['type'] = AccountType::EXPENSE->value;
        }

        return $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}

