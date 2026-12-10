# HTTP Client

Reglas para llamadas HTTP salientes (robot SRI, APIs externas). Fuente de verdad: `docs/10-sri-integration.md`.

## Reglas

- `timeout` y `connectTimeout` explícitos en cada request.
- `retry()` con backoff exponencial para llamadas a APIs externas.
- Comprobar el estado de la respuesta o usar `throw()`.
- `Http::pool()` para requests concurrentes e independientes.
- `Http::fake()` y `preventStrayRequests()` en tests.
- Nunca llamadas HTTP externas dentro de una transacción de base de datos.

## Ejemplo

```php
$response = Http::timeout(10)
    ->retry(3, 1000)
    ->post('https://api.sri.gob.ec/...', $payload);

$response->throw();
$data = $response->json();
```
