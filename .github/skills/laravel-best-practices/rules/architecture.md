# Arquitectura

Reglas de diseño para el backend Laravel de Autotributo. Fuente de verdad: `docs/01-architecture.md` y los ADR en `docs/adr/`.

## Capas y responsabilidades

| Elemento | Responsabilidad | Prohibido |
|---|---|---|
| Controller | Orquestar, delegar en una Action, devolver un JsonResource | Queries, cálculos, transacciones largas |
| FormRequest | Validación y autorización de entrada | Reglas de negocio complejas |
| Action | Un caso de uso, transaccional | Depender de `Request`/`Response` |
| Service | Coordinar varias Actions/adaptadores | Ser un "cajón de sastre" |
| Model | Relaciones, scopes, casts, accessors | Lógica fiscal, llamadas HTTP |
| Policy | Autorización por recurso | Consultas pesadas |
| Resource | Serialización | Lógica de negocio |
| Job | Ejecutar una unidad idempotente | Transportar payloads grandes |

## Actions

- `final readonly` clases con un único método `handle()`.
- Una operación de negocio por clase; nombre en inglés de intención (p. ej. `CreateCompany`, `SyncSriRun`).
- Inyección de dependencias en el constructor; evitar el helper `app()`.
- Ejemplo:

```php
<?php

declare(strict_types=1);

namespace App\Domain\Companies\Actions;

use App\Domain\Companies\Models\Company;
use App\Models\User;

final readonly class CreateCompany
{
    public function __construct(private Clock $clock) {}

    public function handle(array $attributes, User $actor): Company
    {
        return DB::transaction(function () use ($attributes, $actor) {
            $company = Company::query()->create([
                ...$attributes,
                'created_by' => $actor->getKey(),
                'status' => Company::STATUS_ACTIVE,
            ]);

            event(new CompanyCreated($company));

            return $company;
        });
    }
}
```

## Módulos

- Estructura: `app/Domain/<Module>/{Actions,Models,Data,Enums,Policies,Http,...}`.
- `app/Models` solo para modelos transversales (p. ej. `User`).
- No existen `app/Actions`, `app/DTOs` ni `app/Services` como raíz.
- HTTP layer bajo `app/Http/{Controllers,Requests,Resources}`; integraciones externas bajo `app/Integrations/Sri`.

## DTOs

- DTOs `readonly` en namespaces `Data/` (spatie/laravel-data), en los límites: HTTP, XML, LLM, Lambda.
- Nunca arrays sueltos entre capas.

## General

- `declare(strict_types=1);` en cada archivo `.php`.
- Preferir paquetes oficiales de Laravel y seguir sus convenciones; no anular defaults sin motivo.
- Orden por defecto: `ORDER BY id DESC` o `created_at DESC`.
- Funciones `mb_*` para seguridad UTF-8.
- `defer()` para trabajo post-respuesta; `Context` para datos de alcance de request.
