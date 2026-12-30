<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Exceptions\ApiException;
use App\Models\Event;
use App\Models\User;
use Illuminate\Http\Request;

trait AuthorizesEventBooks
{
    /** Event accounting is visible to the hosting host or a platform admin. */
    private function guardBooks(Request $request, Event $event): User
    {
        $user = $request->user();

        if (! $user->isAdmin() && $event->host_id !== $user->id) {
            throw ApiException::forbidden(
                'Only the event host or an admin can access event accounts.'
            );
        }

        return $user;
    }

    private function guardAdmin(Request $request): User
    {
        $user = $request->user();

        if (! $user->isAdmin()) {
            throw ApiException::forbidden('Admin access required.');
        }

        return $user;
    }
}
