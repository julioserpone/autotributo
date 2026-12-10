# Rutas y controladores

Reglas para definición de rutas y controladores HTTP. Fuente de verdad: `docs/01-architecture.md` y `docs/07-governance-and-best-practices.md` (§2.2).

## Reglas

- Usar enlace de modelos implícito (implicit route model binding).
- Usar vinculaciones con scope (`scoped`) para recursos anidados.
- Preferir `Route::resource()` o `apiResource()`.
- Métodos de controlador bajo 10 líneas; extraer lógica a actions/servicios.
- Type-hint Form Requests para auto-validación.
- Controladores delgados: invocan una Action y devuelven un JsonResource.
- Nunca devolver modelos Eloquent crudos en la respuesta.

## Ejemplo

```php
public function store(StoreCompanyRequest $request, CreateCompany $action): CompanyResource
{
    $company = $action->handle($request->validated(), $request->user());
    return new CompanyResource($company);
}
```
