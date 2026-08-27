<?php

declare(strict_types=1);

use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Liberu\Ecommerce\Recommendations\Api\Http\Controllers\Controller;
use Liberu\Ecommerce\Recommendations\Api\Http\Failure;
use Liberu\Ecommerce\Recommendations\Api\Http\Scope;
use Liberu\Ecommerce\Recommendations\Api\OpenApi;
use Liberu\Ecommerce\Recommendations\Enums\ExclusionReason;
use Liberu\Ecommerce\Recommendations\Enums\RefusalReason;
use Liberu\Ecommerce\Recommendations\Enums\SignalKind;
use Liberu\Ecommerce\Recommendations\Enums\Strategy;

/**
 * Every route this package registers, as `METHOD /path` relative to the mount.
 *
 * `HEAD` is dropped: Laravel synthesises one per `GET` and OpenAPI cannot
 * describe it, so requiring an operation for it would fail parity over a routing
 * detail rather than over anything anybody wrote.
 *
 * @return array<string, RoutingRoute>
 */
function routed(): array
{
    $prefix = 'api/recommendations';
    $routes = [];

    foreach (Route::getRoutes() as $route) {
        if (! str_starts_with($route->uri(), $prefix)) {
            continue;
        }

        $path = '/'.ltrim(substr($route->uri(), strlen($prefix)), '/');

        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }

            $routes[strtolower($method).' '.rtrim($path, '/')] = $route;
        }
    }

    return $routes;
}

/** @return array<string, array<string, mixed>> */
function documented(): array
{
    $operations = [];

    foreach (OpenApi::document()['paths'] as $path => $item) {
        foreach ($item as $method => $operation) {
            if ($method === 'parameters') {
                continue;
            }

            $operations[$method.' '.$path] = $operation;
        }
    }

    return $operations;
}

it('ships a valid OpenAPI 3.1 document', function () {
    $document = OpenApi::document();
    $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/module.json'), true);

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['info']['version'])->toBe($manifest['version'])
        ->and($document['paths'])->not->toBeEmpty();
});

it('documents every route it registers', function () {
    expect(array_values(array_diff(array_keys(routed()), array_keys(documented()))))->toBe([]);
});

it('registers a route for every operation it documents', function () {
    expect(array_values(array_diff(array_keys(documented()), array_keys(routed()))))->toBe([]);
});

it('documents the same ability the controller enforces', function () {
    $mismatched = [];
    $routes = routed();

    foreach (documented() as $key => $operation) {
        $controller = $routes[$key]->getController();

        expect($controller)->toBeInstanceOf(Controller::class);

        $enforced = $controller->scopes()[$routes[$key]->getActionMethod()] ?? null;
        $declared = $operation['security'][0]['bearer'][0] ?? null;

        if ($enforced !== $declared) {
            $mismatched[$key] = ['documented' => $declared, 'enforced' => $enforced];
        }
    }

    expect($mismatched)->toBe([]);
});

it('documents only abilities this package publishes', function () {
    foreach (documented() as $operation) {
        expect(Scope::all())->toContain($operation['security'][0]['bearer'][0]);
    }
});

it('gives every operation an identifier, a summary, a description and a tag', function () {
    $ids = [];
    $tags = array_column(OpenApi::document()['tags'], 'name');

    foreach (documented() as $key => $operation) {
        expect($operation)->toHaveKeys(['operationId', 'summary', 'description', 'tags', 'responses'], $key)
            ->and($tags)->toContain($operation['tags'][0]);

        $ids[] = $operation['operationId'];
    }

    expect(array_unique($ids))->toHaveCount(count($ids));
});

it('documents 401 and 403 on every operation, because every one is authenticated and scoped', function () {
    foreach (documented() as $key => $operation) {
        $statuses = array_map(strval(...), array_keys($operation['responses']));

        // `toContain` is variadic: a second argument is another needle and not a
        // message. One argument, always.
        expect($statuses)->toContain('401')
            ->and($statuses)->toContain('403');
    }
});

it('describes no way to update anything and no way to delete anything', function () {
    foreach (array_keys(documented()) as $key) {
        [$method] = explode(' ', $key, 2);

        expect($method)->toBeIn(['get', 'post'], $key);
    }
});

/*
 * Every code a caller can receive, published as an enum, and it is exactly the
 * union of the base controller's four credential refusals, its validation
 * failure, the two exceptions this surface maps, and the code every
 * `RefusalReason` produces. A reason added to the domain fails here as well as
 * in the failure map.
 */
it('publishes exactly the error codes this surface can produce', function () {
    $expected = ['unauthenticated', 'insufficient_scope', 'actor_has_no_tenant', 'actor_has_no_subject', 'validation_failed'];

    foreach (Failure::exceptions() as $mapping) {
        $expected[] = $mapping['code'];
    }

    foreach (RefusalReason::cases() as $reason) {
        $expected[] = Failure::refusal($reason)['code'];
    }

    $expected = array_values(array_unique($expected));
    sort($expected);

    $documented = OpenApi::document()['components']['schemas']['Error']['properties']['error']['properties']['code']['enum'];
    sort($documented);

    expect($documented)->toBe($expected);
});

it('classifies every documented failure', function () {
    $error = OpenApi::document()['components']['schemas']['Error'];

    expect($error['properties']['error']['required'])->toContain('resubmittable');
});

it('promises no wait anywhere, because nothing here is transient', function () {
    $prose = strtolower((string) json_encode(OpenApi::document()));

    expect($prose)->not->toContain('try again')
        ->not->toContain('shortly')
        ->not->toContain('retry-after');

    foreach (OpenApi::document()['components']['responses'] as $response) {
        expect($response)->not->toHaveKey('headers');
    }

    foreach (documented() as $key => $operation) {
        $statuses = array_map(strval(...), array_keys($operation['responses']));

        expect($statuses)->not->toContain('429')
            ->and($statuses)->not->toContain('423');
    }
});

/*
 * No request accepts a merchant identifier — not in a path, not in a query
 * string, not in a body. One storefront's credential must not be able to file a
 * signal into another business or read another business's placement.
 */
it('accepts no merchant identifier in any request', function () {
    $tells = ['tenant_id', 'team_id', 'store_id', 'merchant_id'];

    foreach (OpenApi::document()['components']['parameters'] as $parameter) {
        expect($tells)->not->toContain($parameter['name']);
    }

    foreach (documented() as $key => $operation) {
        foreach ($operation['parameters'] ?? [] as $parameter) {
            expect($tells)->not->toContain($parameter['name'] ?? '');
        }
    }

    foreach (OpenApi::document()['components']['schemas'] as $name => $schema) {
        if (! str_ends_with((string) $name, 'Request')) {
            continue;
        }

        foreach (array_keys($schema['properties'] ?? []) as $property) {
            expect($tells)->not->toContain($property);
        }
    }
});

/*
 * The merchant leaves on exactly the two person-wide answers, and both are
 * person-wide by the domain's own design. A subject-access answer that will not
 * say whose row it is cannot be acted on; every other shape derives the merchant
 * from the credential, and echoing it back would read as though a caller could
 * have chosen it.
 */
it('publishes the merchant on the person-wide answers and on nothing else', function () {
    $carrying = [];

    foreach (OpenApi::document()['components']['schemas'] as $name => $schema) {
        foreach ($schema['properties'] ?? [] as $property) {
            if (array_key_exists('tenant_id', $property['items']['properties'] ?? [])) {
                $carrying[] = (string) $name;
            }
        }

        if (array_key_exists('tenant_id', $schema['properties'] ?? [])) {
            $carrying[] = (string) $name;
        }
    }

    expect(array_values(array_unique($carrying)))->toBe(['SubjectRecord']);
});

/*
 * The decision recorded rather than copied. A signal's natural key is the
 * occurrence it came from, and a placement and a run are records of attempts
 * that a retry is meant to repeat rather than suppress.
 */
it('offers no idempotency key, having reasoned it through', function () {
    $prose = strtolower((string) json_encode(OpenApi::document()));

    expect($prose)->not->toContain('idempotency-key')
        ->and($prose)->not->toContain('idempotency_key');

    expect(OpenApi::document()['info']['description'])->toContain('no idempotency key');
    expect(documented()['post /signals']['description'])->toContain('natural key');
});

/*
 * The shaping fact of this whole package, on the wire. An empty placement is not
 * a smaller placement; it is one that has to say which of five operational
 * states it is in, and the document publishes those five by name rather than
 * leaving a reader to discover the difference.
 */
it('publishes an empty placement as a named precondition rather than as an empty array', function () {
    $schemas = OpenApi::document()['components']['schemas'];
    $refusals = $schemas['PlacementRefusal']['enum'];

    expect($refusals[0])->toBeNull()
        ->and(array_slice($refusals, 1))->toBe([
            RefusalReason::NoSignalSourceBound->value,
            RefusalReason::NoSignalsRecorded->value,
            RefusalReason::NoGenerationRun->value,
            RefusalReason::NoAffinitiesForAnchor->value,
            RefusalReason::AllCandidatesExcluded->value,
        ]);

    expect($schemas['Placement']['required'])->toContain('refusal')
        ->toContain('excluded')
        ->toContain('explanation');

    expect(OpenApi::document()['info']['description'])->toContain('never an empty array');
});

/*
 * Both 200-carried enums are subsets of the domain's, and together they are
 * exactly the list the failure map keeps. A reason that moved from one side of
 * that line to the other fails here.
 */
it('keeps the 200-carried refusals in step with the failure map', function () {
    $schemas = OpenApi::document()['components']['schemas'];

    $published = array_values(array_filter(array_merge(
        $schemas['PlacementRefusal']['enum'],
        $schemas['RunFailure']['enum'],
    ), static fn (mixed $value): bool => $value !== null));

    $carried = array_map(static fn (RefusalReason $reason): string => $reason->value, Failure::carriedOnSuccess());

    sort($published);
    sort($carried);

    expect(array_values(array_unique($published)))->toBe($carried);
});

/*
 * An unbound seam is a fact the answer carries. It removes exactly the claim it
 * controls, and the placement records that the claim went unevaluated rather
 * than quietly returning a shorter list.
 */
it('publishes an unchecked exclusion as a flag rather than as a silently shorter list', function () {
    $explanation = OpenApi::document()['components']['schemas']['Explanation'];

    expect($explanation['required'])->toBe([
        'candidates_examined', 'catalogue_checked', 'cart_checked', 'by_strategy', 'exclusions',
    ])->and($explanation['properties']['catalogue_checked']['description'])->toContain('**not** evaluated');

    expect(OpenApi::document()['components']['schemas']['ExcludedCandidate']['allOf'][1]['required'])
        ->toBe(['excluded_for']);
});

/*
 * Every closed set the domain publishes is published here with the same members,
 * so a case added to one of them fails parity rather than reaching a client as
 * an undocumented string.
 */
it('publishes the domain\'s closed sets with the domain\'s own members', function () {
    $schemas = OpenApi::document()['components']['schemas'];

    expect($schemas['Strategy']['enum'])->toBe(array_column(Strategy::cases(), 'value'))
        ->and($schemas['SignalKind']['enum'])->toBe(array_column(SignalKind::cases(), 'value'))
        ->and($schemas['ExclusionReason']['enum'])->toBe(array_column(ExclusionReason::cases(), 'value'));
});

/*
 * The anonymity floor is on every run answer, succeeded or failed, because an
 * operator who cannot see what it withheld has to infer it from an empty table —
 * which is the inference this module exists to make unnecessary.
 */
it('publishes the anonymity floor and what it withheld on every run', function () {
    $run = OpenApi::document()['components']['schemas']['RunReport'];

    expect($run['required'])->toContain('withheld_below_floor')
        ->toContain('k_anonymity_floor')
        ->toContain('failure');

    expect($run['properties']['withheld_below_floor']['description'])->toContain('floor working');
});

it('names every path parameter its route declares', function () {
    $paths = OpenApi::document()['paths'];

    foreach (documented() as $key => $operation) {
        [, $path] = explode(' ', $key, 2);

        preg_match_all('/\{([a-z]+)\}/', $path, $matches);

        $declared = array_map(
            static fn (array $parameter): string => basename((string) ($parameter['$ref'] ?? $parameter['name'] ?? '')),
            array_merge($paths[$path]['parameters'] ?? [], $operation['parameters'] ?? []),
        );

        foreach ($matches[1] as $name) {
            expect($declared)->toContain($name);
        }
    }
});
