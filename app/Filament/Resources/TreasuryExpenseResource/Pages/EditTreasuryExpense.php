<?php

namespace App\Filament\Resources\TreasuryExpenseResource\Pages;

use App\Filament\Resources\TreasuryExpenseResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditTreasuryExpense extends EditRecord
{
    protected static string $resource = TreasuryExpenseResource::class;

    protected static ?string $breadcrumb = 'تعديل الصرف';

    public function getTitle(): string
    {
        $record = $this->getRecord();

        return trim('صرف '.$record->warehouse?->name).' يوم '.$record->expense_date?->format('d/m/Y');
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return TreasuryExpenseResource::mutateFormDataBeforeSave($data);
    }

    protected function afterSave(): void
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

    protected function getSaveFormAction(): Actions\Action
    {
        return parent::getSaveFormAction()->label('حفظ الصرف');
    }

    protected function getCancelFormAction(): Actions\Action
    {
        return parent::getCancelFormAction()->label('رجوع من غير حفظ');
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\ViewAction::make()->label('رجوع للخزنة')->icon('heroicon-m-arrow-uturn-right'),
            Actions\DeleteAction::make()->label('حذف اليوم كله')->icon('heroicon-m-trash'),
        ];
    }
}
