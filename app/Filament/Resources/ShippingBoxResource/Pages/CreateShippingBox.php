<?php

namespace App\Filament\Resources\ShippingBoxResource\Pages;

use App\Filament\Resources\ShippingBoxResource;
use Filament\Resources\Pages\CreateRecord;

class CreateShippingBox extends CreateRecord
{
    protected static string $resource = ShippingBoxResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
