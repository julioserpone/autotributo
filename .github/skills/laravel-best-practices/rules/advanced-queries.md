# Consultas avanzadas

Patrones de consulta para rendimiento y complejidad moderada. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§2.5).

## Reglas

- Usar `addSelect()` con subconsultas en lugar de cargar una relación has-many entera para obtener un solo valor.
- Relaciones dinámicas mediante FK de subconsulta + `belongsTo`.
- Usar agregados condicionales (`CASE WHEN` en `selectRaw`) en lugar de múltiples consultas de conteo.
- Usar `setRelation()` para evitar consultas N+1 circulares.
- Preferir `whereIn` + `pluck()` sobre `whereHas` para mejor uso de índices.
- Dos consultas simples pueden ganar a una consulta compleja.
- Índices compuestos que coincidan con el orden de las columnas de `orderBy`.
- Usar subconsultas correlacionadas en `orderBy` para ordenar por has-many (evitar joins).
