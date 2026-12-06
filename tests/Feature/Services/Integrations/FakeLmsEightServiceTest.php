<?php

declare(strict_types=1);

use App\Services\Fakes\FakeLmsEightService;
use App\Services\Provisioning\AccessWindow;
use Illuminate\Support\Facades\Cache;

it('shares grants and revocations across E2E clients and drops grants with the reset store', function (): void {
    config(['cache.stores.e2e' => ['driver' => 'array']]);
    Cache::forgetDriver('e2e');
    $environment = app()->environment();
    app()->instance('env', 'e2e');

    try {
        $worker = new FakeLmsEightService();
        $reader = new FakeLmsEightService();
        $window = new AccessWindow(null, null);
        $worker->grantCourseAccess('nc1', '88', $window, 'grant');
        $worker->grantCourseAccess('nc1', '89', $window, 'grant');

        expect(array_column($reader->listActiveCourses('nc1', 'read'), 'id'))->toBe(['88', '89']);

        $reader->revokeCourseAccess('nc1', '88', 'revoke');
        expect(array_column($worker->listActiveCourses('nc1', 'read'), 'id'))->toBe(['89']);

        Cache::store('e2e')->flush();
        expect($worker->listActiveCourses('nc1', 'read'))->toBe([]);
    } finally {
        app()->instance('env', $environment);
    }
});
