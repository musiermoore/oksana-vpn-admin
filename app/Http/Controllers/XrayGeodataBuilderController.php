<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\DTOs\Geodata\GeodataBuilderData;
use App\Http\Requests\Geodata\SaveGeodataBuilderRequest;
use App\Models\XrayGeodataBuilder;
use App\Models\XrayGeodataVersion;
use App\Repositories\GeodataBuilderRepository;
use App\Services\Geodata\GeodataBuildService;
use App\Services\Geodata\GeodataCompiler;
use App\Services\Geodata\GeodataSources;
use App\Services\Geodata\OksanaGeodataPreset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

final class XrayGeodataBuilderController extends Controller
{
    public function __construct(
        private readonly GeodataBuilderRepository $repository,
        private readonly GeodataBuildService $builds,
    ) {}

    public function create(): Response
    {
        $this->admin();

        return $this->form(null);
    }

    public function store(SaveGeodataBuilderRequest $request): RedirectResponse
    {
        /** @var GeodataBuilderData $data */
        $data = $request->toData();
        $builder = $this->repository->save($data);

        return redirect()->route('xray-geodata.builders.edit', $builder)->with('success', 'Конструктор создан.');
    }

    public function edit(XrayGeodataBuilder $xrayGeodataBuilder): Response
    {
        $this->admin();

        return $this->form($xrayGeodataBuilder);
    }

    public function update(SaveGeodataBuilderRequest $request, XrayGeodataBuilder $xrayGeodataBuilder): RedirectResponse
    {
        /** @var GeodataBuilderData $data */
        $data = $request->toData();
        $this->repository->save($data, $xrayGeodataBuilder);

        return redirect()->back()->with('success', 'Настройки сохранены. Соберите новую версию.');
    }

    public function build(XrayGeodataBuilder $xrayGeodataBuilder): RedirectResponse
    {
        $this->admin();
        try {
            $this->builds->build($xrayGeodataBuilder);

            return redirect()->back()->with('success', 'Геоданные собраны и проверены Xray.');
        } catch (RuntimeException $exception) {
            return redirect()->back()->withErrors(['build' => $exception->getMessage()]);
        }
    }

    public function publish(Request $request, XrayGeodataBuilder $xrayGeodataBuilder, string $version): RedirectResponse
    {
        $this->admin();
        $request->validate(['confirm_publication' => ['accepted']]);
        $record = $xrayGeodataBuilder->versions()->where('version', $version)->firstOrFail();
        try {
            $this->builds->publish($xrayGeodataBuilder, $record);

            return redirect()->back()->with('success', 'Версия опубликована и доступна для выбора в конфигурациях.');
        } catch (RuntimeException $exception) {
            return redirect()->back()->withErrors(['publish' => $exception->getMessage()]);
        }
    }

    public function source(string $sourceKey, GeodataCompiler $compiler): JsonResponse
    {
        $this->admin();
        abort_unless(isset(GeodataSources::CATALOG[$sourceKey]), 404);
        try {
            return response()->json(Cache::remember('geodata-source-catalog:'.$sourceKey, now()->addMinutes(15), fn (): array => $compiler->inspectSource($sourceKey)));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function manifest(XrayGeodataBuilder $xrayGeodataBuilder, string $version): JsonResponse
    {
        $this->admin();
        $record = $xrayGeodataBuilder->versions()->where('version', $version)->firstOrFail();

        return response()->json($record->manifest);
    }

    private function admin(): void
    {
        abort_unless(auth()->user()?->is_admin, 403);
    }

    private function form(?XrayGeodataBuilder $builder): Response
    {
        return $this->inertia('XrayGeodata/Builder', [
            'resource' => $builder?->only(['id', 'name', 'description', 'sources', 'categories', 'auto_update', 'published_version', 'last_built_at', 'last_error']),
            'catalog' => collect(GeodataSources::CATALOG)->map(fn (array $source, string $key): array => [...$source, 'catalog_url' => route('xray-geodata.builders.source', $key)])->all(),
            'preset' => OksanaGeodataPreset::definition(),
            'submit_url' => $builder ? route('xray-geodata.builders.update', $builder) : route('xray-geodata.builders.store'),
            'build_url' => $builder ? route('xray-geodata.builders.build', $builder) : null,
            'versions' => $builder ? $builder->versions()->latest('id')->limit(30)->get()->map(fn (XrayGeodataVersion $version): array => $this->versionPayload($builder, $version))->values() : [],
            'published_manifest' => $builder?->published_version
                ? $builder->versions()->where('version', $builder->published_version)->value('manifest')
                : null,
        ]);
    }

    private function versionPayload(XrayGeodataBuilder $builder, XrayGeodataVersion $version): array
    {
        return [
            'version' => $version->version,
            'created_at' => $version->created_at?->toIso8601String(),
            'published_at' => $version->published_at?->toIso8601String(),
            'categories' => $version->manifest['categories'],
            'category_hashes' => $version->manifest['category_hashes'] ?? [],
            'files' => $version->manifest['files'],
            'manifest_url' => route('xray-geodata.builders.manifest', [$builder, $version->version]),
            'publish_url' => route('xray-geodata.builders.publish', [$builder, $version->version]),
        ];
    }

}
