<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ApiKey extends Model
{
    protected $fillable = ['name', 'client_id', 'can_write', 'key_hash', 'key_prefix', 'last_used_at', 'revoked_at'];

    protected $casts = [
        'can_write' => 'boolean',
        'last_used_at' => 'datetime',
        'revoked_at' => 'datetime',
    ];

    protected $hidden = ['key_hash'];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /**
     * Genera una llave nueva. Devuelve [ApiKey, string $plainKey];
     * el texto plano solo se puede ver en este momento.
     *
     * Una llave de escritura tiene que estar restringida a un cliente: una
     * sin cliente podría crear o editar webinars de cualquiera.
     *
     * @return array{0: self, 1: string}
     */
    public static function generate(string $name, ?int $clientId = null, bool $canWrite = false): array
    {
        if ($canWrite && $clientId === null) {
            throw new \InvalidArgumentException('Una llave de escritura tiene que estar restringida a un cliente.');
        }

        $plain = 'wbn_'.Str::random(48);

        $apiKey = static::create([
            'name' => $name,
            'client_id' => $clientId,
            'can_write' => $canWrite,
            'key_hash' => hash('sha256', $plain),
            'key_prefix' => substr($plain, 0, 12),
        ]);

        return [$apiKey, $plain];
    }

    public static function findByPlainKey(string $plain): ?self
    {
        return static::whereNull('revoked_at')
            ->where('key_hash', hash('sha256', $plain))
            ->first();
    }

    /**
     * Puede escribir solo si tiene el permiso y sigue atada a un cliente. Si
     * el cliente se borra, client_id queda en null (nullOnDelete) y la llave
     * pierde la escritura en vez de ganar acceso a todos.
     */
    public function canWrite(): bool
    {
        return $this->can_write && $this->client_id !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }
}
