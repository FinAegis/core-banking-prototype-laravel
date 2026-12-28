<?php

use Behat\Config\Config;
use Behat\Config\Extension;
use Behat\Config\Filter\TagFilter;
use Behat\Config\Formatter\PrettyFormatter;
use Behat\Config\Formatter\ProgressFormatter;
use Behat\Config\GherkinOptions;
use Behat\Config\Profile;
use Behat\Config\Suite;
use Behat\MinkExtension\ServiceContainer\MinkExtension;

return (new Config())
    ->withProfile((new Profile('default'))
        ->withFormatter(new PrettyFormatter(paths: false))
        ->withFormatter(new ProgressFormatter())
        ->withGherkinOptions((new GherkinOptions())
            ->withCacheDir(false))
        ->withExtension(new Extension(MinkExtension::class, [
            'base_url' => '%env(BEHAT_BASE_URL)%',
            'sessions' => [
                'default' => [
                    'browserkit_http' => null,
                ],
            ],
        ]))
        ->withSuite((new Suite('acceptance'))
            ->withContexts(
                'FeatureContext',
                'LaravelFeatureContext'
            )
            ->withPaths(features: 'features')
            ->withFilter(new TagFilter('~@web&&~@wip&&~@api')))
        ->withSuite((new Suite('api'))
            ->withContexts('ApiContext')
            ->withPaths(features: 'features/api'))
        ->withSuite((new Suite('web'))
            ->withContexts(
                'WebContext',
                'SubproductContext'
            )
            ->withPaths(features: 'features')
            ->withFilter(new TagFilter('@web'))))
    ->withProfile((new Profile('ci'))
        ->withFormatter(new ProgressFormatter(timer: false))
        ->withSuite((new Suite('acceptance'))
            ->withContexts(
                'FeatureContext',
                'LaravelFeatureContext'
            )
            ->withPaths(features: 'features')
            ->withFilter(new TagFilter('~@web&&~@skip&&~@wip&&~@api'))));
