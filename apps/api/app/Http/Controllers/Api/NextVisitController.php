<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ResolvesTenant;
use App\Http\Controllers\Controller;
use App\Support\Access;
use App\Support\NextVisit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class NextVisitController extends Controller
{
    use ResolvesTenant;

    public function show(Request $request, string $sale)
    {
        $tenant = $this->currentTenant($request, ['settings', 'activeSubscription.plan']);
        $user = $request->user();
        $row = DB::table('sales as s')->where('s.tenant_id', $tenant->id)->where('s.id', $sale)->select('s.*')->first();
        abort_unless($row !== null, 404);
        Access::assertBranch($user, $row->branch_id);
        Access::outOfScopeIf(!DB::table('sales as s')->where('s.id', $sale)->tap(fn ($q) => SalesController::onlyOwn($q, $user))->exists(), 'Con tu rol solo puedes ver las ventas de tus propias citas.');

        return response()->json(NextVisit::forSale($tenant, $row, $user));
    }
}
