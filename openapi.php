<?php
declare(strict_types=1);

// Query-free document endpoint for clients that register a description URL.
// Always dispatch the existing authenticated, read-only OpenAPI command.
$_GET=['command'=>'openapi'];
require __DIR__.'/api.php';
