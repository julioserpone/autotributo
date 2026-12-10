# Migraciones

Reglas para migraciones de base de datos. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§2.5).

## Reglas

- Generar migraciones con `php artisan make:migration`.
- Usar `constrained()` para claves foráneas.
- **Nunca** modificar migraciones ya ejecutadas en producción.
- Agregar índices en la migración, no como pensamiento posterior.
- Espejar los valores por defecto de columna en los `$attributes` del modelo.
- `down()` reversible por defecto; usar migraciones de corrección hacia adelante para cambios intencionalmente irreversibles.
- Una preocupación por migración: nunca mezclar DDL y DML.
- Nombrar migraciones por intención (p. ej. `create_fiscal_document_relations_table`).
