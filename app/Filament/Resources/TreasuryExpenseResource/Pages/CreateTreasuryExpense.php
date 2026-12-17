<?php

namespace App\Filament\Resources\TreasuryExpenseResource\Pages;

use App\Filament\Resources\TreasuryExpenseResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\CreateRecord;

class CreateTreasuryExpense extends CreateRecord
{
    protected static string $resource = TreasuryExpenseResource::class;

    protected static ?string $title = 'صرف جديد';

    protected static ?string $breadcrumb = 'صرف جديد';

    protected function getCreateFormAction(): Action
    {
        return parent::getCreateFormAction()->label('حفظ الصرف');
    }

    protected function getCreateAnotherFormAction(): Action
    {
        return parent::getCreateAnotherFormAction()->label('حفظ وإضافة يوم تاني');
    }

    protected function getCancelFormAction(): Action
    {
        return parent::getCancelFormAction()->label('رجوع من غير حفظ');
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return TreasuryExpenseResource::mutateFormDataBeforeCreate($data);
    }

    protected function afterCreate(): void
    {
        foreach ($this->record->items as $item) {
            if (! $item->created_by) {
                $item->update(['created_by' => auth()->id()]);
            }
        }

        $this->record->update([
            'total_amount' => $this->record->items()->sum('amount'),
        ]);
    }
}
