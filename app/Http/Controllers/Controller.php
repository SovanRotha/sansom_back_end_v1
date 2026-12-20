<?php

namespace App\Http\Controllers;

use App\Models\Scopes\OwnerScope;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;

abstract class Controller
{
    /** Banks and currencies are shared, so changing one that others use would change their accounts. */
    protected function refuseWhenOthersUseIt(Request $request, HasMany $accounts): void
    {
        $user = $request->user();

        abort_if(
            ! $user->isAdmin() && $accounts->withoutGlobalScope(OwnerScope::class)->where('user_id', '!=', $user->id)->exists(),
            403,
            'Other people use this too, so only an admin can change it.',
        );
    }
}
