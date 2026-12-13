<?php

namespace App\Filament\Resources\ShippingBoxResource\Pages;

use App\Filament\Resources\ShippingBoxResource;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditShippingBox extends EditRecord
{
    protected static string $resource = ShippingBoxResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\DeleteAction::make(),
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
