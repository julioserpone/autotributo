# Validación y formularios

Reglas para Form Requests y validación de entrada. Fuente de verdad: `docs/ai/01-architecture-and-coding-standards.md` (§3) y `docs/07-governance-and-best-practices.md`.

## Reglas

- Usar clases Form Request, nunca validación inline en controladores.
- Autorización vía policies: `$user->can(...)` o `Gate::authorize()` en `authorize()`.
- Usar `$request->validated()` únicamente; nunca `$request->all()`.
- Usar `Rule::when()` para validación condicional.
- Usar `after()` en lugar de `withValidator()`.
- Todo `Rule::unique`/`Rule::exists` filtrado por `TenantContext::id()` (ver `rules/tenancy.md`).
- Array de reglas `['required', 'email']` para código nuevo; seguir la convención del archivo hermano.

## Ejemplo

```php
public function authorize(): bool
{
    $user = $this->user();
    return $user instanceof User && $user->can('create', Company::class);
}

public function rules(): array
{
    return [
        'ruc' => [
            'required',
            'string',
            'size:13',
            Rule::unique('companies', 'ruc')->where(
                fn (Builder $query): Builder => $query->where(
                    'tenant_id',
                    app(TenantContext::class)->id(),
                ),
            ),
        ],
        'total_cents' => ['required', 'integer', 'min:0'],
    ];
}
```
