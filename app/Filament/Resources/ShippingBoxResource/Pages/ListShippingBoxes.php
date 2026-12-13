<?php

namespace App\Filament\Resources\ShippingBoxResource\Pages;

use App\Filament\Resources\ShippingBoxResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListShippingBoxes extends ListRecords
{
    protected static string $resource = ShippingBoxResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make(),
        ];
    }
}
