# Eloquent

Patrones para modelos Eloquent. Fuente de verdad: `docs/01-architecture.md` (§2) y `docs/ai/01-architecture-and-coding-standards.md`.

## Reglas

- Usar el tipo de relación correcto con tipos de retorno declarados.
- Definir `$fillable` o `$guarded` en cada modelo (asignación masiva segura).
- Usar scopes locales para restricciones de consulta reutilizables.
- Usar scopes globales con moderación y documentar su existencia.
- Casts de atributos en el método `casts()`.
- Cast columns de fecha; usar instancias de Carbon en plantillas.
- Usar `whereBelongsTo($model)` para consultas limpias.
- Nunca hardcodear nombres de tabla: usar `(new Model)->getTable()` o consultas Eloquent.
- Aplicar `BelongsToTenant` + `TenantScope` en modelos de negocio (ver `rules/tenancy.md`).

## Ejemplo

```php
public function lines(): HasMany
{
    return $this->hasMany(FiscalDocumentLine::class, 'fiscal_document_id');
}

public function scopeByTenant(Builder $query, int $tenantId): Builder
{
    return $query->where('tenant_id', $tenantId);
}
```
