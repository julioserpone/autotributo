# Rendimiento de base de datos

Reglas para consultas eficientes en PostgreSQL 16. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§2.5).

## Reglas

- Cargar relaciones con `with()` para evitar consultas N+1.
- Habilitar `Model::preventLazyLoading()` en desarrollo.
- Seleccionar solo las columnas necesarias; evitar `SELECT *`.
- Usar `chunk()` / `chunkById()` para grandes volúmenes de datos.
- Usar `cursor()` para iteración de solo lectura eficiente en memoria.
- Indexar columnas usadas en `WHERE`, `ORDER BY` y `JOIN`.
- Usar `withCount()` en lugar de cargar relaciones solo para contar.
- Revisar `EXPLAIN (ANALYZE, BUFFERS)` antes de agregar un índice.
- Nunca consultar en Blade (el frontend de Autotributo es Vue 3).

## Ejemplo

```php
// Bien: carga anticipada para evitar N+1
$documents = FiscalDocument::with('lines')->where('tenant_id', $tenantId)->get();

// Bien: solo columnas necesarias
$rucs = Company::where('tenant_id', $tenantId)->pluck('ruc');

// Mal
Company::all()->each(fn ($c) => $c->lines);  // N+1
```
