<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Support\QamsAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AccountAccessController extends Controller
{
    public function index(Request $request, QamsAccess $access): View
    {
        $administrator = $this->requireAdministrator($access);
        $search = trim((string) $request->query('search', ''));
        $accounts = User::query()
            ->when($search !== '', fn ($query) => $query->where(function ($query) use ($search) {
                $query->where('name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            }))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('personal.access.switch-account', [
            'administrator' => $administrator,
            'accounts' => $accounts,
            'search' => $search,
            'isImpersonating' => $access->isImpersonating(),
        ]);
    }

    public function switch(Request $request, User $user, QamsAccess $access): RedirectResponse
    {
        $administrator = $this->requireAdministrator($access);

        if ($user->is($administrator)) {
            auth()->login($administrator);
            $request->session()->forget('qams.impersonator_id');
            $request->session()->regenerate();

            return redirect()->route('dashboard-analytics')
                ->with('status', 'Returned to your administrator account.');
        }

        if (! $request->session()->has('qams.impersonator_id')) {
            $request->session()->put('qams.impersonator_id', $administrator->id);
        }

        auth()->login($user);
        $request->session()->regenerate();

        return redirect()->route('dashboard-analytics')
            ->with('status', 'Viewing QAMS as '.$user->name.'.');
    }

    public function stop(Request $request, QamsAccess $access): RedirectResponse
    {
        $administrator = $this->requireAdministrator($access);
        auth()->login($administrator);
        $request->session()->forget('qams.impersonator_id');
        $request->session()->regenerate();

        return redirect()->route('dashboard-analytics')
            ->with('status', 'Returned to your administrator account.');
    }

    private function requireAdministrator(QamsAccess $access): User
    {
        $administrator = $access->administrator();
        abort_unless($administrator, 403);

        return $administrator;
    }
}
