<?php

use App\Http\Middleware\EnsureImpersonatorMayReturn;

return [
    // Each action sets its own redirect; this is only the package fallback.
    'redirect_to' => '/',

    // The leave route sends the impersonator back only while that account may still impersonate.
    'leave_middleware' => ['web', EnsureImpersonatorMayReturn::class],

    'route_prefix' => null,

    'allow_soft_deleted' => false,

    'banner' => [
        // The banner view is overridden in resources/views/vendor/filament-impersonate and renders in the
        // page flow, so the style, fixed and position options of the package are not used.
        'render_hook' => 'panels::content.before',
        'style' => 'auto',
        'fixed' => false,
        'position' => 'top',
        'styles' => [
            'light' => ['text' => '#1f2937', 'background' => '#f3f4f6', 'border' => '#e8eaec'],
            'dark' => ['text' => '#f3f4f6', 'background' => '#1f2937', 'border' => '#374151'],
        ],
    ],
];
