# Tenancy (single-DB, tenant-ready)

Aislamiento de datos por tenant en una sola base de datos. Fuente de verdad: `AGENTS.md` (§Tenancy), `docs/01-architecture.md` (§4), `docs/07-governance-and-best-practices.md` y ADR-0001 / ADR-0006.

## Reglas obligatorias

- **Una sola BD, un solo tenant por despliegue.** No activar multi-tenancy ni `DatabaseTenancyBootstrapper` (está OFF).
- No usar `database/migrations/landlord|tenant` ni DBs/schemas por tenant.
- Cada tabla de negocio conserva `tenant_id`, su FK e índices compuestos que empiezan por `tenant_id`.
- Los modelos usan el trait `BelongsToTenant` + el scope global `TenantScope`.
- Contexto tenant: `app(TenantContext::class)` y `TenantContext::run()`.
- Los jobs deben ser `TenantAware` e inicializar el contexto antes de tocar datos.
- Todo `Rule::unique`/`Rule::exists` debe filtrar por `TenantContext::id()`:

```php
Rule::unique('companies', 'ruc')->where(
    fn (Builder $query): Builder => $query->where(
        'tenant_id',
        app(TenantContext::class)->id(),
    ),
),
```

## Pruebas

- Cada endpoint nuevo requiere una prueba de aislamiento de tenant: un tenant autenticado como A no debe poder leer ni modificar recursos de tenant B.
- Nunca mezclar datos de tenants distintos en un mismo test sin aislamiento explícito.

## Prohibido

- Consultas sin `tenant_id` sobre tablas de negocio.
- Suponer que `tenant_id` ya está seteado sin llamar a `TenantContext::run()`.
- Commitear datos de producción ni replicar tenants reales en local.
