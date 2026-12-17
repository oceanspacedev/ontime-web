<?php

namespace App\Filament\Concerns;

use Filament\Resources\Resource;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use ReflectionMethod;

/**
 * Filament 5's HasAuthorization forwards legacy canCreate(), canEdit() and canView() overrides
 * into get*AuthorizationResponse(), but skips canDelete() and canDeleteAny(). Because this
 * application puts resource authorization in can*() methods rather than model policies, this
 * trait keeps DeleteAction and DeleteBulkAction aligned with every resource's canDelete*() rules.
 */
trait EnforcesResourceDeleteAuthorization
{
    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        $response = parent::getDeleteAuthorizationResponse($record);

        if ($response->denied()) {
            return $response;
        }

        if ((new ReflectionMethod(static::class, 'canDelete'))->getDeclaringClass()->getName() === Resource::class) {
            return $response;
        }

        return static::canDelete($record) ? $response : Response::deny();
    }

    public static function getDeleteAnyAuthorizationResponse(): Response
    {
        $response = parent::getDeleteAnyAuthorizationResponse();

        if ($response->denied()) {
            return $response;
        }

        if ((new ReflectionMethod(static::class, 'canDeleteAny'))->getDeclaringClass()->getName() === Resource::class) {
            return $response;
        }

        return static::canDeleteAny() ? $response : Response::deny();
    }
}
