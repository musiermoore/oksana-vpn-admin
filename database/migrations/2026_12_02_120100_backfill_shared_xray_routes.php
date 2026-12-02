<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            DB::table('xray_custom_configs')->select('id', 'xray_routing_ids')->chunkById(100, function ($configs): void {
                $inlineRoutes = DB::table('xray_custom_config_routes')
                    ->whereIn('xray_custom_config_id', $configs->pluck('id'))
                    ->orderBy('sort_order')->orderBy('id')->get()->groupBy('xray_custom_config_id');
                $selectedIds = $configs->mapWithKeys(fn (object $config): array => [
                    $config->id => array_map('intval', json_decode($config->xray_routing_ids ?? '[]', true) ?? []),
                ]);
                $managedIds = DB::table('xray_routings')->whereIn('id', $selectedIds->flatten()->unique())
                    ->orderBy('sort_order')->orderBy('id')->pluck('id');

                foreach ($configs as $config) {
                    $links = [];
                    foreach ($managedIds->intersect($selectedIds[$config->id]) as $id) {
                        $links[] = $this->link($config->id, $id, count($links), 'targeted');
                    }
                    foreach ($inlineRoutes->get($config->id, []) as $route) {
                        $links[] = $this->link($config->id, $this->storeInlineRoute($route), count($links), 'grouped');
                    }
                    DB::table('xray_custom_config_routing')->insertOrIgnore($links);
                }
            });
        });
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::table('xray_custom_config_routing')->whereIn('mode', ['targeted', 'grouped'])->delete();
            DB::table('xray_routings')->where('source', 'custom_site')->where('source_key', 'like', 'legacy:%')->delete();
        });
    }

    private function storeInlineRoute(object $route): int
    {
        $target = match ($route->target_type) {
            'direct' => ['outboundTag' => 'direct'],
            'block', 'blocked' => ['outboundTag' => 'block'],
            'outbound' => ['outboundTag' => (string) $route->target_tag],
            default => ['balancerTag' => (string) $route->target_tag],
        };
        $rule = ['type' => 'field', ...json_decode($route->rules, true, 512, JSON_THROW_ON_ERROR), ...$target];

        return DB::table('xray_routings')->insertGetId([
            'name' => $route->name,
            'source' => 'custom_site',
            'source_key' => 'legacy:'.$route->id,
            'outbound' => null,
            'rules' => json_encode([$rule], JSON_THROW_ON_ERROR),
            'is_active' => $route->is_active,
            'created_at' => $route->created_at,
            'updated_at' => $route->updated_at,
        ]);
    }

    private function link(int $configId, int $routingId, int $order, string $mode): array
    {
        return [
            'xray_custom_config_id' => $configId,
            'xray_routing_id' => $routingId,
            'sort_order' => $order,
            'mode' => $mode,
        ];
    }
};
