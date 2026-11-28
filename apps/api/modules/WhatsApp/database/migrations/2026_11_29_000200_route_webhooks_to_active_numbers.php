<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Webhook routing finds only active numbers: a disconnected number (DisconnectNumber) stops receiving at once,
 * whatever the provider still sends.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->routes("and n.status = 'active'");
    }

    public function down(): void
    {
        $this->routes('');
    }

    private function routes(string $onlyActive): void
    {
        DB::statement(<<<SQL
            create or replace function whatsapp_webhook_route(p_number uuid)
            returns table (workspace_id uuid, provider varchar)
            language sql stable security definer set search_path = pg_catalog, public
            as \$\$ select n.workspace_id, n.provider from whatsapp_numbers n where n.id = p_number {$onlyActive} \$\$
            SQL);
        DB::statement(<<<SQL
            create or replace function whatsapp_webhook_route_external(p_provider varchar, p_external varchar)
            returns table (workspace_id uuid, number_id uuid)
            language sql stable security definer set search_path = pg_catalog, public
            as \$\$ select n.workspace_id, n.id from whatsapp_numbers n where n.provider = p_provider and n.external_id = p_external {$onlyActive} \$\$
            SQL);
    }
};
