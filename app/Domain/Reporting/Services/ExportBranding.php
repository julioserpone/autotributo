<?php

declare(strict_types=1);

namespace App\Domain\Reporting\Services;

use App\Domain\Fiscal\Models\TaxDeclaration;
use App\Domain\Tenancy\Models\Tenant;
use App\Domain\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Branding del estudio para PDF y Excel (F5-08).
 *
 * Lee `tenants.settings.branding` con valores por defecto seguros:
 * - `studio_name`: nombre del estudio (por defecto `tenants.name`);
 * - `logo_path`: archivo en el disco `public` del tenant;
 * - `logo_data_uri`: alternativa directa para pruebas o configuraciones
 *   externas (solo se aceptan data URI PNG/JPEG);
 * - `primary_color`: color hex de 6 dígitos;
 * - `responsible_name` / `responsible_title`: firma del responsable.
 */
final readonly class ExportBranding
{
    /**
     * @return array{studio_name: string, logo_data_uri: string|null, primary_color: string, responsible_name: string, responsible_title: string}
     */
    public function for(TaxDeclaration $declaration): array
    {
        $tenant = $this->tenantFor($declaration);
        $settings = $tenant instanceof Tenant && is_array($tenant->settings) ? $tenant->settings : [];
        $branding = is_array($settings['branding'] ?? null) ? $settings['branding'] : [];

        $studioName = $this->stringValue($branding['studio_name'] ?? null)
            ?? ($tenant instanceof Tenant ? $tenant->name : null)
            ?? 'Estudio contable';

        $primaryColor = $this->stringValue($branding['primary_color'] ?? null) ?? '#1d4ed8';

        if (! preg_match('/^#[0-9a-fA-F]{6}$/', $primaryColor)) {
            $primaryColor = '#1d4ed8';
        }

        $responsibleName = $this->stringValue($branding['responsible_name'] ?? null);
        $approver = $declaration->approver;

        if ($responsibleName === null && $approver !== null) {
            $responsibleName = $approver->name;
        }

        $responsibleName ??= $studioName;
        $responsibleTitle = $this->stringValue($branding['responsible_title'] ?? null) ?? 'Responsable contable';
        $logo = $this->resolveLogo($branding);

        return [
            'studio_name' => $studioName,
            'logo_data_uri' => $logo,
            'primary_color' => $primaryColor,
            'responsible_name' => $responsibleName,
            'responsible_title' => $responsibleTitle,
        ];
    }

    private function tenantFor(TaxDeclaration $declaration): ?Tenant
    {
        try {
            $current = app(TenantContext::class)->current();

            if ($current instanceof Tenant) {
                return $current;
            }
        } catch (Throwable) {
            // Sin contexto activo (comandos, pruebas unitarias): se busca por id.
        }

        return Tenant::query()->find($declaration->tenant_id);
    }

    /**
     * @param  array<string, mixed>  $branding
     */
    private function resolveLogo(array $branding): ?string
    {
        $dataUri = $this->stringValue($branding['logo_data_uri'] ?? null);

        if ($dataUri !== null && preg_match('#^data:image/(png|jpe?g);base64,[A-Za-z0-9+/=\s]+$#', $dataUri) === 1) {
            return preg_replace('/\s+/', '', $dataUri) ?? $dataUri;
        }

        $path = $this->stringValue($branding['logo_path'] ?? null);

        if ($path === null) {
            return null;
        }

        try {
            $disk = Storage::disk('public');

            if (! $disk->exists($path)) {
                return null;
            }

            $contents = $disk->get($path);

            if ($contents === null || $contents === '') {
                return null;
            }

            $mime = $disk->mimeType($path);
            $normalized = in_array($mime, ['image/png', 'image/jpeg', 'image/jpg'], true) ? $mime : 'image/png';

            return sprintf('data:%s;base64,%s', $normalized, base64_encode($contents));
        } catch (Throwable) {
            return null;
        }
    }

    private function stringValue(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }
}
