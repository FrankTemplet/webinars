<?php

namespace App\Filament\Resources\Webinars\Pages;

use App\Filament\Actions\FormPreviewAction;
use App\Filament\Resources\Webinars\WebinarResource;
use App\Models\Webinar;
use Filament\Resources\Pages\CreateRecord;

class CreateWebinar extends CreateRecord
{
    protected static string $resource = WebinarResource::class;

    protected function getHeaderActions(): array
    {
        return [
            FormPreviewAction::forWebinar(),
        ];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        // Si no hay form_schema o está vacío, establecer campos por defecto
        if (empty($data['form_schema'])) {
            $data['form_schema'] = Webinar::DEFAULT_FORM_SCHEMA;
        }

        return $data;
    }
}
