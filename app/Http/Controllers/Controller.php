<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Routing\Controller as BaseController;
use OpenApi\Attributes as OA;

#[OA\Info(
    version: '1.0.0',
    description: 'LedgerLeap API for LLM integration',
    title: 'LedgerLeap API'
)]
#[OA\Server(
    url: '{scheme}://{host}/{tenant}',
    description: 'Tenant in the path (recommended)',
    variables: [
        new OA\ServerVariable(serverVariable: 'scheme', default: 'https', enum: ['https', 'http']),
        new OA\ServerVariable(serverVariable: 'host', description: 'Domain of the LedgerLeap server', default: 'ledgerleap.example.com'),
        new OA\ServerVariable(serverVariable: 'tenant', description: 'ID of the tenant to access', default: 'demo-tenant'),
    ]
)]
#[OA\Server(
    url: '{scheme}://{host}',
    description: 'Tenant domain',
    variables: [
        new OA\ServerVariable(serverVariable: 'scheme', default: 'https', enum: ['https', 'http']),
        new OA\ServerVariable(serverVariable: 'host', description: 'Domain of the tenant to access', default: 'demo-tenant.example.com'),
    ]
)]
#[OA\SecurityScheme(
    securityScheme: 'sanctum',
    type: 'http',
    description: 'Enter token in format (Bearer <token>). Token abilities: read:* reads only, * reads and writes. mcp:* is for the MCP server and does not open the content endpoints. The ETL endpoints need etl:*.',
    bearerFormat: 'JWT',
    scheme: 'bearer'
)]
class Controller extends BaseController
{
    use AuthorizesRequests;
    use ValidatesRequests;
}
