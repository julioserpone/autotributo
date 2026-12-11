<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)->in('Feature');

// La suite corre en orden aleatorio (phpunit.xml): un archivo de Feature que
// toque la base de datos sin `RefreshDatabase` deja filas commiteadas y hace
// fallar a los tests que corran después (tenants, tablas de retenciones y
// catálogos duplicados). Se aplica a todo el directorio para que olvidarlo no
// dependa de la suerte del orden.
uses(RefreshDatabase::class)->in('Feature');
