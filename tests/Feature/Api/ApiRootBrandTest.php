<?php

declare(strict_types=1);

it('names the brand of the deployment at the API root', function (): void {
    config(['brand.name' => 'Zelta']);

    $this->getJson('/api')
        ->assertOk()
        ->assertJsonPath('message', 'Zelta API')
        ->assertJsonPath('version', 'v1');
});
