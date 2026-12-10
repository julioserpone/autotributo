---
name: laravel-best-practices
description: "Aplica esta skill al escribir, revisar o refactorizar código Laravel PHP de Autotributo. Incluye controladores, modelos, migraciones, form requests, policies, actions, jobs, comandos programados, consultas Eloquent e integración fiscal/SRI. Disparadores: problemas N+1 y rendimiento de consultas, estrategias de caché, autorización y seguridad, validación, manejo de errores, colas y jobs, definición de rutas, decisiones de arquitectura, aislamiento de tenancy y manejo de dinero en centavos. Úsala también para revisiones de código Laravel y para refactorizar código existente siguiendo las mejores prácticas del proyecto. Cubre cualquier tarea con patrones de código PHP de backend Laravel."
license: MIT
metadata:
  author: autotributo
---

# Laravel Best Practices (Autotributo)

Mejores prácticas para Laravel, priorizadas por impacto. Cada regla enseña qué hacer y por qué. Para la sintaxis exacta de la API, verifica contra `docs/01-architecture.md`, `docs/07-governance-and-best-practices.md`, `docs/ai/` y la versión instalada de Laravel (13.x).

## Consistencia primero

Antes de aplicar cualquier regla, revisa lo que ya hace la aplicación. Laravel ofrece múltiples enfoques válidos —la mejor elección es el que ya usa el códigobase, incluso si otro patrón fuera teóricamente mejor. La inconsistencia es peor que un patrón subóptimo.

Revisa archivos hermanos, controladores, modelos o tests relacionados en busca de patrones establecidos. Si existe uno, síguelo —no introduzcas una segunda forma. Estas reglas son valores por defecto cuando no hay patrón aún, no anulaciones.

## Referencia rápida

### 1. Arquitectura → `rules/architecture.md`

- Actions de un solo propósito (`final readonly`, `handle()`); inyección de dependencias sobre `app()`
- Módulos bajo `app/Domain/<Module>/{Actions,Models,Data,Enums,Policies,Http,...}`
- DTOs en namespaces `Data/` (nunca `app/DTOs`); `readonly`, nunca arrays sueltos entre capas
- `declare(strict_types=1);` en cada `.php`
- Sin lógica de negocio en controladores, modelos ni middleware
- `env()` solo dentro de `config/`; sin `config()` dentro de bucles
- `defer()` para trabajo post-respuesta; `Context` para datos de alcance de request

### 2. Tenancy (single-DB, tenant-ready) → `rules/tenancy.md`

- Una sola BD, un solo tenant por despliegue (ADR-0001, ADR-0006). Nunca activar multi-tenancy ni `DatabaseTenancyBootstrapper`
- Cada tabla de negocio lleva `tenant_id`, FK e índices compuestos que empiezan por `tenant_id`
- Modelos usan `BelongsToTenant` + `TenantScope`
- Contexto tenant: `app(TenantContext::class)` y `TenantContext::run()`
- Jobs `TenantAware` que inicializan el contexto antes de tocar datos
- Todo `Rule::unique`/`Rule::exists` filtrado por `TenantContext::id()`
- Cada endpoint nuevo requiere prueba de aislamiento (tenant A no lee tenant B)

### 3. Dinero → `rules/money.md`

- Montos en centavos enteros (`*_cents`, `bigint`) con cast a `integer`; nunca `float`
- Sin `* 0.15` ni matemática de punto flotante para impuestos/retenciones
- Value Object `Money` (centavos) validado al construirse

### 4. Integración fiscal / SRI → `rules/fiscal-sri.md`

- Credenciales SRI cifradas AES-256-GCM con `SRI_CREDENTIALS_KEY`
- Sin secretos, tokens, claves, XML real ni PII en código, fixtures, logs ni capturas
- Robot SRI vía AWS Lambda; cambios fiscales requieren visto bueno del contador
- Nunca inventar reglas fiscales: tarifas, códigos de retención y topes salen de catálogos y `docs/fiscal-signoff.md`
- Nunca llamadas HTTP externas dentro de una transacción; jobs de SRI idempotentes

### 5. Estilo y estándares de código → `rules/style.md`

- `declare(strict_types=1);` en todo `.php`; PSR-12 vía Pint; PHPStan/Larastan nivel 8
- Nombres en inglés en código; textos de UI y mensajes al usuario en español (i18n)
- Sin `dd()`, `dump()`, `var_dump()`, `ray()` en código versionado
- Sin `.env` commiteado; usar `config()` para secretos

### 6. Rendimiento de base de datos → `rules/db-performance.md`

- `with()` para evitar N+1; `Model::preventLazyLoading()` en desarrollo
- Seleccionar solo columnas necesarias; evitar `SELECT *`
- `chunk()`/`chunkById()` para grandes volúmenes; `cursor()` para lectura eficiente en memoria
- Índices en columnas de `WHERE`, `ORDER BY`, `JOIN`; `withCount()` en lugar de cargar relaciones para contar
- Nunca consultar en Blade (el frontend es Vue 3)

### 7. Consultas avanzadas → `rules/advanced-queries.md`

- `addSelect()` con subconsultas en lugar de cargar has-many entero para un solo valor
- `whereIn` + `pluck()` sobre `whereHas` para mejor uso de índices
- Dos consultas simples pueden ganar a una compleja
- Índices compuestos que coincidan con el orden de `orderBy`

### 8. Eloquent → `rules/eloquent.md`

- Tipos de relación correctos con tipos de retorno
- Scopes locales para restricciones de consulta reutilizables
- Casts de atributos en `casts()`; fechas como Carbon
- `whereBelongsTo($model)` para consultas limpias
- Nunca nombres de tabla hardcodeados: `(new Model)->getTable()`

### 9. Validación y formularios → `rules/validation.md`

- Form Request classes, nunca validación inline
- `$request->validated()` únicamente; nunca `$request->all()`
- `Rule::when()` para validación condicional; `after()` en lugar de `withValidator()`
- Autorización vía policies (`$user->can(...)`, `Gate::authorize`)

### 10. Testing → `rules/testing.md`

- Pest; `LazilyRefreshDatabase` sobre `RefreshDatabase` para velocidad
- `assertModelExists()` sobre `assertDatabaseHas()`
- Estados y secuencias de factories sobre sobrescrituras manuales
- Fakes (`Event::fake()`, `Exceptions::fake()`, `Http::fake()`) siempre después del setup de factories
- Prueba de aislamiento de tenant en cada endpoint nuevo (A vs B)
- Sin `sleep()`, red real ni credenciales reales en tests

### 11. Configuración → `rules/config.md`

- `env()` solo dentro de archivos de `config/`
- `App::environment()` / `app()->isProduction()` para entornos
- Config, archivos de idioma y constantes sobre texto hardcodeado

### 12. Manejo de errores → `rules/error-handling.md`

- `report()`/`render()` en clases de excepción o en `bootstrap/app.php` siguiendo el patrón existente
- Excepciones de dominio explícitas (`FiscalDocumentTotalsMismatch`, `TenantMismatch`, ...)
- Respuesta HTTP en `problem+json` (RFC 9457) con `type`, `title`, `status`, `detail`, `errors`
- Nunca exponer stack traces ni mensajes internos en producción
- Contexto estructurado vía `context()` en excepciones

### 13. Colas y jobs → `rules/queue-jobs.md`

- `retry_after` debe superar el `timeout` del job; backoff exponencial `[1, 5, 10]`
- `ShouldBeUnique` para evitar duplicados; `WithoutOverlapping::untilProcessing()` para concurrencia
- Siempre implementar `failed()`; con `retryUntil()`, usar `$tries = 0`
- `RateLimited` para llamadas a APIs externas; `Bus::batch()` para jobs relacionados
- Jobs `TenantAware`; robot SRI vía AWS Lambda

### 14. Rutas y controladores → `rules/routing.md`

- Enlace de modelos implícito y vinculaciones con scope para recursos anidados
- `Route::resource()` o `apiResource()`
- Métodos bajo 10 líneas; extraer a actions/servicios
- Type-hint Form Requests para auto-validación
- Controladores delgados: invocan una Action y devuelven un JsonResource

### 15. HTTP Client → `rules/http-client.md`

- `timeout` y `connectTimeout` explícitos en cada request
- `retry()` con backoff exponencial para APIs externas
- Verificar estado de respuesta o usar `throw()`
- `Http::pool()` para requests concurrentes independientes
- `Http::fake()` y `preventStrayRequests()` en tests

### 16. Eventos, notificaciones y mail → `rules/events-notifications.md`, `rules/mail.md`

- Discovery de eventos sobre registro manual; `event:cache` en producción
- `ShouldDispatchAfterCommit` / `afterCommit()` dentro de transacciones
- Notificaciones y mailables en cola con `ShouldQueue`
- `assertQueued()` no `assertSent()` para mailables en cola

### 17. Programación de tareas → `rules/scheduling.md`

- `withoutOverlapping()` en tareas de duración variable
- `onOneServer()` en despliegues multi-servidor
- `runInBackground()` para tareas largas concurrentes
- `environments()` para restringir a entornos adecuados

### 18. Migraciones → `rules/migrations.md`

- Generar con `php artisan make:migration`; `constrained()` para FKs
- Nunca modificar migraciones ya ejecutadas en producción
- Índices en la migración, no como pensamiento posterior
- `down()` reversible por defecto; una preocupación por migración (sin mezclar DDL y DML)

### 19. Colecciones → `rules/collections.md`

- Mensajes de orden superior para operaciones simples de colección
- `cursor()` vs. `lazy()` según necesidades de la relación
- `lazyById()` al actualizar registros mientras se itera

### 20. Blade y vistas → `rules/blade-views.md`

- El frontend principal es Vue 3; usar Blade solo cuando el proyecto lo tenga establecido
- Componentes de Blade sobre `@include`; `@pushOnce` para scripts por componente

### 21. Frontend → `rules/frontend.md`

- Vue 3 (Composition API) + TypeScript + Tailwind. Sin React.
- `strict: true` en TypeScript; sin `any` (`unknown` + zod en los bordes)
- Componentes `<script setup lang="ts">`, props y emits tipados
- Estado de servidor con TanStack Query; Pinia solo para estado global de UI
- Acceso a API centralizado en `lib/api/`; nunca `fetch` suelto en componentes
- Formularios con vee-validate + zod; mensajes en español
- i18n: ningún texto hardcodeado en componentes; fechas `dd/mm/yyyy`; moneda USD

## Cómo aplicar

1. Identifica el tipo de archivo y selecciona las secciones relevantes (p. ej. migración → §18, controlador → §1, §3, §5, §6, §14).
2. Revisa archivos hermanos por patrones existentes —síguelos primero según "Consistencia primero".
3. Verifica la sintaxis de la API contra `docs/01-architecture.md` y la versión instalada de Laravel.
4. Si la tarea toca tenancy, dinero, colas, esquema o contrato de API, confirma que no se necesite un ADR nuevo (ver `docs/07-governance-and-best-practices.md` §5).
