<?php

declare(strict_types=1);

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Facade;
use Modules\LibrarySystem\Services\ScholarlyCitationVerificationService;

it('keeps unpublished bibliography metadata local unless an operator opts in to citation lookups', function (): void {
    $previousContainer = Container::getInstance();
    $previousFacadeApp = Facade::getFacadeApplication();
    $container = new Container;
    $config = new Repository;
    $http = (new Factory)->preventStrayRequests()->fake([
        'https://api.crossref.org/works/*' => Factory::response(['message' => ['title' => ['Synthetic citation']]]),
    ]);

    $container->instance('config', $config);
    $container->instance(Factory::class, $http);
    Container::setInstance($container);
    Facade::clearResolvedInstance(Factory::class);
    Facade::setFacadeApplication($container);

    try {
        $service = new ScholarlyCitationVerificationService;
        $references = [['raw' => 'Synthetic unpublished DOI', 'doi' => '10.1000/test']];

        expect($service->verifyReferences($references))->toBe([
            'total' => 1,
            'verified' => 0,
            'unverified' => 0,
            'retracted' => 0,
            'items' => [],
        ]);
        $http->assertNothingSent();

        $config->set('librarysystem.research_integrity.external_citation_lookup', true);
        expect($service->verifyReferences($references)['verified'])->toBe(1);
        $http->assertSentCount(1);
    } finally {
        Facade::clearResolvedInstance(Factory::class);
        Facade::setFacadeApplication($previousFacadeApp);
        Container::setInstance($previousContainer);
    }
});