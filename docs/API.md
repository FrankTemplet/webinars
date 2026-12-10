# API de Webinars

API de solo lectura para consumir submissions, asistentes y estadísticas desde
otras plataformas (ej. `templet_operator`).

- **Base URL:** `https://<host>/api/v1`
- **Documentación Swagger UI:** `https://<host>/api/documentation`
- **Spec OpenAPI (JSON):** `https://<host>/docs/api-docs.json`

## Autenticación

Todas las rutas requieren una API key en el header:

```
X-Api-Key: wbn_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxx
```

También se acepta `Authorization: Bearer wbn_...`.

### Generar una llave

```bash
# Llave con acceso a todos los clientes
php artisan api-key:create "templet_operator"

# Llave restringida a un solo cliente
php artisan api-key:create "operator-libertynet" --client=libertynet

# Llave que además puede crear y editar los webinars de ese cliente
php artisan api-key:create "operator-libertynet-write" --client=libertynet --write
```

La llave en texto plano solo se muestra al crearla (en la BD se guarda el hash
SHA-256). Una llave restringida ignora/rechaza el parámetro `client` de otro
cliente con un `403`.

Para revocar: poner `revoked_at` en el registro de `api_keys`.

`--write` exige `--client`: una llave de escritura siempre está atada a un
cliente. Si ese cliente se borra, la llave pierde la escritura.

## Endpoints

| Método | Ruta | Descripción |
|---|---|---|
| GET | `/api/v1/submissions` | Registros de las landings, paginados |
| GET | `/api/v1/submissions/{id}` | Detalle de un registro |
| GET | `/api/v1/attendees` | Asistentes reales sincronizados de Zoom |
| GET | `/api/v1/stats` | Métricas por webinar + totales |
| GET | `/api/v1/stats/utm` | Registros agrupados por campo UTM |
| GET | `/api/v1/stats/timeseries` | Registros por día / semana / mes |
| GET | `/api/v1/stats/domains` | Composición de la asistencia por dominio de correo |
| GET | `/api/v1/webinars` | Webinars del cliente, con su configuración completa |
| GET | `/api/v1/webinars/{id}` | Un webinar |
| POST | `/api/v1/webinars` | Crear un webinar (llave `--write`) |
| PATCH | `/api/v1/webinars/{id}` | Editar los campos enviados (llave `--write`) |
| POST | `/api/v1/webinars/{id}/images/{campo}` | Subir `hero_image`, `mobile_hero_image`, `header_logo` o `thank_you_image` (multipart, campo `file`) |
| DELETE | `/api/v1/webinars/{id}/images/{campo}` | Quitar esa imagen |

Filtros comunes: `client` (slug o ID), `webinar_id`, `webinar_slug`,
`campaign`, `from`, `to`, `per_page`, `page`.

### Crear y editar webinars

- El cliente lo pone la llave. Un `client_id` en el cuerpo se ignora y un
  webinar de otro cliente responde `404`, como si no existiera. Si la petición
  trae `client`, tiene que ser el de la llave (`403` si no): operator lo manda
  siempre, para confirmar a qué cliente cree que escribe.
- Las reglas son las del editor del admin (`WebinarForm`): opciones de los
  campos de selección, campos graficables que existan en el formulario, imagen
  obligatoria con la página de gracias, al menos 2 sesiones, slug único dentro
  del cliente.
- Zoom va solo por ID (`zoom_webinar_id` o el de cada sesión). La API nunca
  lista los webinars de la cuenta de Zoom, que es compartida entre clientes.
  Con un ID y sin `event_date`, la fecha se toma de Zoom, y se agregan al
  formulario los campos que Zoom exige (correo, nombre, apellido).
- Los tokens de tracking (`access_token` del pixel de Meta) se escriben pero
  nunca se devuelven: la respuesta trae `has_access_token`. Si un PATCH manda
  `tracking_scripts` sin el token, se conserva el guardado para ese pixel.
- Un webinar nuevo sin `form_schema` recibe el formulario por defecto del
  admin y un slug sacado del título.

### Campaign Salesforce Field

El campo `campaign` del webinar ("Campaign Salesforce Field" en el admin) es el
identificador con el que se enlaza la campaña en Salesforce. Se puede usar como
filtro en todos los endpoints y viene en cada respuesta como
`webinar.campaign_salesforce_field`.

```bash
curl -H "X-Api-Key: $KEY" \
  "https://<host>/api/v1/submissions?campaign=7013h000000abcAAA"
```

## Audiencia externa vs. interna

Los organizadores, ponentes y la gente del propio cliente se conectan al webinar
y quedan en `attendees`. Contarlos como audiencia infla el número: en el webinar
9, 36 de 225 asistentes únicos eran internos.

`/stats` devuelve las tres cifras por separado en lugar de filtrar a escondidas:
`unique_attendees`, `unique_attendees_external` y `unique_attendees_internal`
(igual para registros). `show_up_rate` y `cost_per_lead` se calculan **sobre
externos**, y cada fila incluye `internal_domains` con los patrones aplicados.

Qué se considera interno:

- Nuestros dominios, en `config/webinars.php` → `internal_domains`.
- Los del cliente, en su ficha del admin (campo "Dominios de correo internos",
  guardado en `clients.internal_email_domains`).

Un patrocinador o ponente externo (ej. `amazon.com`) **no** va en esas listas:
aparece en `/stats/domains` con `internal: false` y lo decide quien lee el
reporte. Filtrar a ciegas fue justo el origen del bug que tenía el dashboard,
donde la lista escrita a mano decía `liberynet` sin la b y nunca excluyó nada.

## Asistentes (Zoom)

Los asistentes se guardan en la tabla `attendees`. La sincronización corre cada
hora (`SyncAttendeesJob`) y también se puede ejecutar a mano:

```bash
php artisan webinars:sync-attendees
php artisan webinars:sync-attendees --webinar=12
```

Solo se sincronizan los webinars con `zoom_webinar_id`, y Zoom publica el
reporte de participantes cuando el webinar ya terminó.

El reporte de Zoom devuelve `name`, `user_email`, `join_time`, `leave_time`,
`duration` y `status`. **No** devuelve ubicación ni dispositivo: las columnas
`location`, `ip_address` y `device` de `attendees` quedan vacías (806 de 806
filas al momento de escribir esto), así que no se exponen en la API. Las
columnas se conservan por si un plan o scope distinto las llena.

## Regenerar la documentación

Después de cambiar anotaciones en `app/Http/Controllers/Api` o
`app/OpenApi/Schemas.php`:

```bash
php artisan l5-swagger:generate
```
