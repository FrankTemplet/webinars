<?php

namespace App\Support;

use App\Models\Webinar;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * Lo que la API de escritura acepta de un webinar: las mismas reglas que el
 * editor de Filament (WebinarForm) y la misma limpieza de los IDs de tracking.
 *
 * El cliente nunca viene en el cuerpo: lo pone la llave.
 */
class WebinarApiInput
{
    public const FIELD_TYPES = ['text', 'email', 'tel', 'number', 'select', 'checkbox', 'textarea', 'radio', 'multiselect'];

    private const WITH_OPTIONS = ['select', 'radio', 'multiselect'];

    private const HEX = 'regex:/^#[0-9A-Fa-f]{6}$/';

    private const ZOOM_ID = 'regex:/^\d{9,12}$/';

    /**
     * @return array<string, mixed>
     */
    public static function rules(int $clientId, ?Webinar $webinar = null): array
    {
        // Al editar, cada campo es opcional; al crear, el título es obligatorio.
        $present = $webinar ? 'sometimes' : 'required';

        return [
            'title' => [$present, 'string', 'max:255'],
            'show_title' => ['sometimes', 'boolean'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:265'],
            'slug' => [
                'sometimes', 'string', 'max:255', 'alpha_dash',
                Rule::unique('webinars', 'slug')->where('client_id', $clientId)->ignore($webinar?->id),
            ],
            'event_date' => ['sometimes', 'nullable', 'date'],
            'zoom_webinar_id' => ['sometimes', 'nullable', 'string', self::ZOOM_ID],
            'multiple_sessions' => ['sometimes', 'boolean'],
            'sessions_label' => ['sometimes', 'nullable', 'string', 'max:255'],
            'sessions' => ['sometimes', 'nullable', 'array', 'required_if_accepted:multiple_sessions', 'min:2'],
            'sessions.*.zoom_webinar_id' => ['required', 'string', self::ZOOM_ID],
            'sessions.*.label' => ['required', 'string', 'max:255'],
            'sessions.*.date' => ['required', 'date'],
            'clay_webhook_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
            'meta_campaign_id' => ['sometimes', 'nullable', 'string', 'max:255'],
            'campaign' => ['sometimes', 'nullable', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string'],
            'footer_text' => ['sometimes', 'nullable', 'string', 'max:500'],
            ...self::themeRules(),
            ...self::trackingRules(),
            ...self::thankYouRules(),
            ...self::formRules(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function themeRules(): array
    {
        return [
            'accent_color' => ['sometimes', 'nullable', self::HEX],
            'accent_text_color' => ['sometimes', 'nullable', Rule::in(['#FFFFFF', '#1A1A1A'])],
            'background_color' => ['sometimes', 'nullable', self::HEX],
            'button_radius' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:64'],
            'field_radius' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:64'],
            'custom_css' => ['sometimes', 'nullable', 'string', 'max:20000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function trackingRules(): array
    {
        return [
            'tracking_scripts' => ['sometimes', 'nullable', 'array'],
            'tracking_scripts.*.platform' => ['required', Rule::in(['facebook', 'linkedin'])],
            'tracking_scripts.*.pixel_id' => ['required_if:tracking_scripts.*.platform,facebook', 'nullable', 'string', 'max:64'],
            'tracking_scripts.*.access_token' => ['sometimes', 'nullable', 'string', 'max:1024'],
            'tracking_scripts.*.partner_id' => ['required_if:tracking_scripts.*.platform,linkedin', 'nullable', 'string', 'max:64'],
            'tracking_scripts.*.conversion_id' => ['required_if:tracking_scripts.*.platform,linkedin', 'nullable', 'string', 'max:64'],
            'tracking_scripts.*.enabled' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function thankYouRules(): array
    {
        return [
            'thank_you_enabled' => ['sometimes', 'boolean'],
            'thank_you_title' => ['sometimes', 'nullable', 'string', 'max:255'],
            'thank_you_message' => ['sometimes', 'nullable', 'string'],
            'thank_you_cta_text' => ['sometimes', 'nullable', 'string', 'max:255'],
            'thank_you_cta_url' => ['sometimes', 'nullable', 'url', 'max:2048'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function formRules(): array
    {
        return [
            'submit_label' => ['sometimes', 'nullable', 'string', 'max:60'],
            'chartable_fields' => ['sometimes', 'nullable', 'array'],
            'chartable_fields.*' => ['string', 'max:255'],
            'form_schema' => ['sometimes', 'nullable', 'array'],
            'form_schema.*.type' => ['required', Rule::in(self::FIELD_TYPES)],
            'form_schema.*.label' => ['required', 'string', 'max:255'],
            'form_schema.*.placeholder' => ['sometimes', 'nullable', 'string', 'max:255'],
            'form_schema.*.name' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9_]+$/', 'distinct'],
            'form_schema.*.required' => ['sometimes', 'boolean'],
            'form_schema.*.options' => ['sometimes', 'nullable', 'array'],
            'form_schema.*.options.*' => ['string', 'max:255'],
        ];
    }

    /**
     * Reglas que dependen de varios campos a la vez, sobre el webinar ya
     * combinado con lo que llega. Devuelve los errores por campo.
     *
     * @param  array<string, mixed>  $merged
     * @return array<string, string>
     */
    public static function crossFieldErrors(array $merged): array
    {
        $errors = [];

        foreach (array_values($merged['form_schema'] ?? []) as $i => $field) {
            $options = array_filter((array) ($field['options'] ?? []), fn ($o) => trim((string) $o) !== '');
            $type = $field['type'] ?? null;

            if (in_array($type, self::WITH_OPTIONS, true) && count($options) === 0) {
                $errors["form_schema.{$i}.options"] = 'Este tipo de campo necesita opciones.';
            } elseif (in_array($type, ['radio', 'multiselect'], true) && count($options) < 2) {
                $errors["form_schema.{$i}.options"] = 'El grupo de opciones debe tener al menos 2 opciones.';
            }
        }

        $names = array_column($merged['form_schema'] ?? [], 'name');
        foreach (array_values($merged['chartable_fields'] ?? []) as $i => $name) {
            if (! in_array($name, $names, true)) {
                $errors["chartable_fields.{$i}"] = "El formulario no tiene un campo '{$name}'.";
            }
        }

        if (! empty($merged['thank_you_enabled']) && empty($merged['thank_you_image'])) {
            $errors['thank_you_image'] = 'La página de gracias necesita una imagen (súbela con /images/thank_you_image).';
        }

        if (! empty($merged['multiple_sessions']) && count($merged['sessions'] ?? []) < 2) {
            $errors['sessions'] = 'Con sesiones hacen falta al menos 2.';
        }

        if (! empty($merged['multiple_sessions']) && empty($merged['sessions_label'])) {
            $errors['sessions_label'] = 'Con sesiones hace falta la pregunta que las acompaña.';
        }

        return $errors;
    }

    /**
     * Limpia los IDs de tracking como el editor (solo dígitos) y conserva el
     * token de acceso guardado cuando la petición no lo trae: la API nunca lo
     * devuelve, así que quien edita no lo tiene para reenviarlo.
     *
     * @param  array<int, array<string, mixed>>  $incoming
     * @param  array<int, array<string, mixed>>  $stored
     * @return array<int, array<string, mixed>>
     */
    public static function trackingScripts(array $incoming, array $stored): array
    {
        $storedTokens = collect($stored)
            ->filter(fn ($s) => ($s['platform'] ?? null) === 'facebook' && ! empty($s['access_token']))
            ->mapWithKeys(fn ($s) => [self::digits($s['pixel_id'] ?? '') => $s['access_token']]);

        return array_values(array_map(function (array $script) use ($storedTokens) {
            foreach (['pixel_id', 'partner_id', 'conversion_id'] as $key) {
                if (isset($script[$key])) {
                    $script[$key] = self::digits($script[$key]);
                }
            }

            if (($script['platform'] ?? null) === 'facebook') {
                $script['access_token'] = array_key_exists('access_token', $script)
                    ? (self::trimToken($script['access_token']) ?: null)
                    : $storedTokens->get($script['pixel_id'] ?? '');
            }

            $script['enabled'] = (bool) ($script['enabled'] ?? true);

            return $script;
        }, $incoming));
    }

    /**
     * Los campos que Zoom exige para registrar a alguien, si faltan.
     *
     * @param  array<int, array<string, mixed>>  $schema
     * @return array<int, array<string, mixed>>
     */
    public static function withZoomRequiredFields(array $schema): array
    {
        $names = array_column($schema, 'name');

        if (! in_array('email', $names, true)) {
            $schema[] = ['type' => 'email', 'label' => 'Email', 'name' => 'email', 'required' => true];
        }
        if (! in_array('first_name', $names, true) && ! in_array('nombre', $names, true)) {
            $schema[] = ['type' => 'text', 'label' => 'Nombre', 'name' => 'first_name', 'required' => true];
        }
        if (! in_array('last_name', $names, true) && ! in_array('apellido', $names, true)) {
            $schema[] = ['type' => 'text', 'label' => 'Apellido', 'name' => 'last_name', 'required' => true];
        }

        return $schema;
    }

    /**
     * El webinar tal como lo devuelve la API: sin los tokens de tracking, que
     * se pueden reemplazar pero nunca leer.
     *
     * @return array<string, mixed>
     */
    public static function present(Webinar $webinar): array
    {
        $data = Arr::except($webinar->toArray(), ['client', 'deleted_at']);

        $data['tracking_scripts'] = array_map(function (array $script) {
            $script['has_access_token'] = ! empty($script['access_token']);
            unset($script['access_token']);

            return $script;
        }, $webinar->tracking_scripts ?? []);

        foreach (['hero_image', 'mobile_hero_image', 'header_logo', 'thank_you_image'] as $image) {
            $data["{$image}_url"] = $webinar->{$image} ? Storage::disk('public')->url($webinar->{$image}) : null;
        }

        $data['public_url'] = $webinar->publicUrl();
        $data['preview_url'] = $webinar->previewUrl();

        return $data;
    }

    private static function digits(mixed $value): string
    {
        return preg_replace('/\D+/', '', (string) $value);
    }

    private static function trimToken(mixed $value): string
    {
        return preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', (string) $value);
    }
}
