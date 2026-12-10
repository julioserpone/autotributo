# Colas y jobs

Reglas para jobs de cola. Fuente de verdad: `docs/07-governance-and-best-practices.md` (§2.2) y `docs/10-sri-integration.md`.

## Reglas

- `retry_after` debe superar el `timeout` del job; usar backoff exponencial `[1, 5, 10]`.
- `ShouldBeUnique` para evitar duplicados; `WithoutOverlapping::untilProcessing()` para concurrencia.
- Siempre implementar `failed()`; con `retryUntil()`, usar `$tries = 0`.
- `RateLimited` para llamadas a APIs externas; `Bus::batch()` para jobs relacionados.
- Un job ejecuta una unidad idempotente; no transportar payloads grandes.
- Jobs que tocan datos deben ser `TenantAware` e inicializar el contexto tenant (ver `rules/tenancy.md`).
- El robot SRI corre en AWS Lambda; registrar `run_id` y `fiscal_document_id`.
- Nunca llamar a APIs externas dentro de una transacción de base de datos.
