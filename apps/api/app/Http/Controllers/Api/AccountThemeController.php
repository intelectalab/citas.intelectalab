<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class AccountThemeController extends Controller
{
    public function update(Request $request)
    {
        $validated = $request->validate([
            'theme' => ['required', Rule::in(['light', 'dark'])],
        ], [
            'theme.required' => 'Elige el tema claro u oscuro.',
            'theme.in'       => 'Elige el tema claro u oscuro.',
        ]);

        $account = $request->user();

        if (Schema::hasColumn($account->getTable(), 'theme')) {
            $account->forceFill(['theme' => $validated['theme']])->save();
        }

        return response()->json(['theme' => $validated['theme']]);
    }
}
