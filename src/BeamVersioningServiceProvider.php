<?php

namespace Splicewire\Beam\Versioning;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Route as RouteInstance;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Splicewire\Beam\Versioning\Http\VersionsController;
use Throwable;

/**
 * Wires the one thing this package adds to a host: the `Route::recordVersions()` macro. The raw
 * versioning mechanism (Versionable, Version, VersionStore) is bound by rushing/laravel-versioning's
 * own provider — this package is strictly the HTTP + DTO tier over it (ADR-0092 vendor seam).
 */
class BeamVersioningServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/beam/versioning.php', 'beam.versioning');
    }

    public function boot(): void
    {
        // Standalone hosts use Laravel; a composed Beam host retains sole namespace ownership.
        $allocator = 'Splicewire\\Beam\\Localization\\TextNamespaces';
        if ($this->app->bound($allocator) && $this->app->make($allocator)->namespaceOf('splicewire/laravel-beam-versioning') !== null) {
            $this->app->make($allocator)->ownerOfPackage('splicewire/laravel-beam-versioning');
        } else {
            $this->loadTranslationsFrom(__DIR__.'/../lang', 'beam-versioning');
        }

        $this->registerWriteRefusalRenderer();
        $this->bootRecordVersionsMacro();
        $this->registerBeamManifests();
    }

    /** Host exception maps run before renderable callbacks, preserving more specific refusals. */
    private function registerWriteRefusalRenderer(): void
    {
        $refusal = 'Rushing\\Versioning\\Exceptions\\VersionWriteRefused';
        // Older supported versioning pins do not carry this exception.
        if (! class_exists($refusal)) {
            return;
        }

        $this->callAfterResolving(ExceptionHandler::class, static function (ExceptionHandler $handler) use ($refusal): void {
            if (! method_exists($handler, 'renderable')) {
                return;
            }

            $handler->renderable(static function (Throwable $exception) use ($refusal): ?JsonResponse {
                if (! $exception instanceof $refusal) {
                    return null;
                }

                $error = VersioningError::VersionWriteRefused;

                return new JsonResponse([
                    'success' => false,
                    'message' => $error->message(),
                    'data' => null,
                    'code' => $error->code(),
                ], 409);
            });
        });
    }

    /**
     * Self-register into beam-core's install + doctor manifests (B2-2). This package publishes
     * nothing and migrates nothing — its whole surface is the macro — so install enrollment is
     * presence census, and the doctor audit asserts the macro actually registered. Bound-guarded:
     * without beam-core the bindings simply don't exist and this is a no-op.
     */
    private function registerBeamManifests(): void
    {
        if ($this->app->bound('Splicewire\\Beam\\Install\\BeamInstallManifest')) {
            $this->app->make('Splicewire\\Beam\\Install\\BeamInstallManifest')->register(
                package: 'splicewire/laravel-beam-versioning',
                publishTags: [],
                migrates: false,
            );
        }

        if ($this->app->bound('Splicewire\\Beam\\Doctor\\BeamDoctorManifest')) {
            $this->app->make('Splicewire\\Beam\\Doctor\\BeamDoctorManifest')->register(
                'splicewire/laravel-beam-versioning',
                Doctor\RecordVersionsMacroAudit::class,
            );
        }
    }

    /**
     * Register `Route::recordVersions($resource, $modelClass, abilities: [...], via: ...)`, which
     * registers the versions REST routes for any Versionable model:
     *
     *   GET  {resource}/{id}/versions               → index   (list, newest-first, HEAD flagged)
     *   GET  {resource}/{id}/versions/{ref}         → show    (one version WITH its frozen snapshot)
     *   POST {resource}/{id}/versions               → store   (mint a labelled snapshot)
     *   POST {resource}/{id}/versions/{ref}/restore → restore (roll forward)
     *
     * Config rides each route's `defaults` as a plain array (no closures) so the macro survives
     * `route:cache`. `abilities` defaults to `view`/`update` — Composition's current contract — so
     * migrating an existing hand-rolled controller is a one-liner. `via` names an optional method on
     * the model that returns the Versionable to snapshot (e.g. `versionable` for a morph-aliased
     * record); omit it when the model is itself Versionable.
     *
     * `data` preserves legacy bare `returns` / `returnsMany` action values for existing callers.
     * Beam's RouteActionMetadataReader reads namespaced `beam.*` keys, so these bare values do not
     * override its response types. The controller's `#[ResponseFromData]` attributes declare the
     * complete response bodies; list cardinality belongs to the envelope's `data` field.
     */
    private function bootRecordVersionsMacro(): void
    {
        if (Route::hasMacro('recordVersions')) {
            return;
        }

        Route::macro('recordVersions', function (
            string $resource,
            string $modelClass,
            array $abilities = [],
            ?string $via = null,
            string $idConstraint = 'uuid',
            ?string $data = null,
        ): void {
            /** @var Router $this */
            $abilities = array_merge(['view' => 'view', 'mutate' => 'update'], $abilities);

            $config = [
                'resource' => $resource,
                'model' => $modelClass,
                'abilities' => $abilities,
                'via' => $via,
            ];

            // The OpenAPI `operationId` each of the four routes declares (api-surface-coherence 36/78).
            // A macro puts ONE controller method on N routes, so a title-derived id collides across every
            // resource that records versions; the mount is the only party that knows the resource, so it
            // declares. Written straight into `action['beam']['operationId']` — the one key beam's
            // `RouteMetadataReader::operationId()` reads and `->beam()->operationId()` writes — rather than
            // through the proxy, because this package does not depend on beam and must stay mountable
            // without it. `embeds` → `embedsVersionsIndex` / `embedsVersionsShow` / `embedsVersionsStore` / `embedsVersionsRestore`.
            $declared = function (RouteInstance $route, string $operation) use ($resource): RouteInstance {
                $route->action['beam']['operationId'] = Str::camel(str_replace('/', ' ', $resource)).'Versions'.ucfirst($operation);

                return $route;
            };

            $withId = function (RouteInstance $route) use ($idConstraint): RouteInstance {
                return $idConstraint === 'uuid' ? $route->whereUuid('id') : $route;
            };

            // Preserve legacy bare action values. The full-body controller attributes remain canonical.
            $typed = function (RouteInstance $route, bool $many = false) use ($data): RouteInstance {
                if ($data !== null) {
                    $route->action['returns'] = $data;
                    if ($many) {
                        $route->action['returnsMany'] = true;
                    }
                }

                return $route;
            };

            $declared($typed($withId($this->get("{$resource}/{id}/versions", [VersionsController::class, 'index'])), many: true), 'index')
                ->defaults('_versions', $config)
                ->name("{$resource}.versions.index");

            // Not through `$typed`: `$data` is a host's legacy bare `returns` for a version ROW, and this route
            // returns a row WITH its snapshot. The controller's `#[ResponseFromData]` declares the whole body.
            $declared($withId($this->get("{$resource}/{id}/versions/{ref}", [VersionsController::class, 'show'])), 'show')
                ->defaults('_versions', $config)
                ->name("{$resource}.versions.show");

            $declared($typed($withId($this->post("{$resource}/{id}/versions", [VersionsController::class, 'store']))), 'store')
                ->defaults('_versions', $config)
                ->name("{$resource}.versions.store");

            $declared($typed($withId($this->post("{$resource}/{id}/versions/{ref}/restore", [VersionsController::class, 'restore']))), 'restore')
                ->defaults('_versions', $config)
                ->name("{$resource}.versions.restore");
        });
    }
}
