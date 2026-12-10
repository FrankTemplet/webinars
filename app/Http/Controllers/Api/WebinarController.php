<?php

namespace App\Http\Controllers\Api;

use App\Models\Webinar;
use App\Services\ZoomService;
use App\Support\WebinarApiInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Leer, crear y editar los webinars del cliente de la llave.
 *
 * El cliente lo decide siempre la llave, nunca el cuerpo ni la URL: un
 * webinar de otro cliente responde 404, como si no existiera. Las lecturas
 * aceptan cualquier llave restringida; las escrituras pasan además por
 * `api.write`.
 *
 * Zoom es una sola cuenta para todos los clientes, así que esta API nunca
 * lista sus webinars: solo acepta el ID que se le da y saca de él la fecha.
 */
class WebinarController extends ApiController
{
    public const IMAGES = [
        'hero_image' => 'webinars/heroes',
        'mobile_hero_image' => 'webinars/heroes',
        'header_logo' => 'webinars/logos',
        'thank_you_image' => 'webinars/thank-you',
    ];

    public function index(Request $request): JsonResponse
    {
        $webinars = $this->query($request)->orderByDesc('id')->get();

        return response()->json(['data' => $webinars->map(fn (Webinar $w) => WebinarApiInput::present($w))->all()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return response()->json(['data' => WebinarApiInput::present($this->find($request, $id))]);
    }

    public function store(Request $request): JsonResponse
    {
        $clientId = $this->writeClientId($request);
        $input = $request->validate(WebinarApiInput::rules($clientId));

        $webinar = new Webinar(['client_id' => $clientId, 'show_title' => true]);
        $this->fill($webinar, $input, $clientId);
        $webinar->save();

        return response()->json(['data' => WebinarApiInput::present($webinar->refresh())], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $clientId = $this->writeClientId($request);
        $webinar = $this->find($request, $id);
        $input = $request->validate(WebinarApiInput::rules($clientId, $webinar));

        $this->fill($webinar, $input, $clientId);
        $webinar->save();

        return response()->json(['data' => WebinarApiInput::present($webinar->refresh())]);
    }

    /** Sube (POST, campo `file`) o quita (DELETE) una de las imágenes del webinar. */
    public function storeImage(Request $request, int $id, string $field): JsonResponse
    {
        $this->writeClientId($request);
        $webinar = $this->find($request, $id);
        $request->validate(['file' => ['required', 'image', 'max:5120']]);

        // El archivo anterior se queda en el disco: otra página puede estar usándolo.
        $webinar->{$field} = $request->file('file')->store(self::IMAGES[$field], 'public');
        $webinar->save();

        return response()->json(['data' => WebinarApiInput::present($webinar->refresh())]);
    }

    public function destroyImage(Request $request, int $id, string $field): JsonResponse
    {
        $this->writeClientId($request);
        $webinar = $this->find($request, $id);

        if ($field === 'thank_you_image' && $webinar->thank_you_enabled) {
            throw ValidationException::withMessages(['thank_you_image' => 'Apaga la página de gracias antes de quitar su imagen.']);
        }

        $webinar->{$field} = null;
        $webinar->save();

        return response()->json(['data' => WebinarApiInput::present($webinar->refresh())]);
    }

    /**
     * Combina lo que llega con lo guardado, aplica lo que el editor de
     * Filament hace al guardar y valida las reglas entre campos.
     *
     * @param  array<string, mixed>  $input
     */
    private function fill(Webinar $webinar, array $input, int $clientId): void
    {
        if (array_key_exists('tracking_scripts', $input)) {
            $input['tracking_scripts'] = WebinarApiInput::trackingScripts($input['tracking_scripts'] ?? [], $webinar->tracking_scripts ?? []);
        }

        $webinar->fill(Arr::except($input, ['client_id']));
        $webinar->client_id = $clientId;

        if (! $webinar->exists && ! $webinar->slug) {
            $webinar->slug = Str::slug($webinar->title);
        }
        if (! $webinar->exists && empty($webinar->form_schema)) {
            $webinar->form_schema = Webinar::DEFAULT_FORM_SCHEMA;
        }

        $this->applyZoom($webinar);

        // Los campos con cast van leídos (arrays), no como el JSON crudo de getAttributes().
        $errors = WebinarApiInput::crossFieldErrors([
            'form_schema' => $webinar->form_schema,
            'chartable_fields' => $webinar->chartable_fields,
            'sessions' => $webinar->sessions,
        ] + $webinar->getAttributes());
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    /** Lo que el editor hace al elegir un webinar de Zoom: la fecha, si falta, y los campos que Zoom exige. */
    private function applyZoom(Webinar $webinar): void
    {
        $ids = $webinar->multiple_sessions
            ? array_column($webinar->sessions ?? [], 'zoom_webinar_id')
            : array_filter([$webinar->zoom_webinar_id]);

        if (! $ids) {
            return;
        }

        $webinar->form_schema = WebinarApiInput::withZoomRequiredFields($webinar->form_schema ?? []);

        if (! $webinar->multiple_sessions && ! $webinar->event_date) {
            $webinar->event_date = $this->zoomDate((string) $webinar->zoom_webinar_id);
        }
    }

    /** La fecha de un webinar de Zoom, o null si Zoom no lo encuentra o no responde: la fecha se puede poner a mano. */
    private function zoomDate(string $zoomId): ?string
    {
        try {
            $zoom = app(ZoomService::class);
            $found = $zoom->findWebinar($zoomId);

            return $found ? $zoom->startDate($found)->toDateString() : null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        }
    }

    /** Los webinars del cliente de la llave, sin el filtro de usuario del admin. */
    private function query(Request $request)
    {
        $clientId = $this->resolveClientId($request);
        abort_if($clientId === null, 422, 'Indica el cliente con el parámetro client.');

        return Webinar::withoutGlobalScopes()->whereNull('deleted_at')->where('client_id', $clientId);
    }

    private function find(Request $request, int $id): Webinar
    {
        return $this->query($request)->findOrFail($id);
    }

    /**
     * El cliente de una llave de escritura. `api.write` ya garantizó que
     * existe; si la petición trae `client`, tiene que ser ese mismo (403 si no),
     * así quien llama confirma a qué cliente cree que escribe.
     */
    private function writeClientId(Request $request): int
    {
        return (int) $this->resolveClientId($request);
    }
}
