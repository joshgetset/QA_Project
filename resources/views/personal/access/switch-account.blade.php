@extends('layouts/contentNavbarLayout')

@section('title', 'Switch Account')

@section('content')
    <div class="qams-detail-header flex-wrap mb-4">
        <div>
            <h4 class="qams-ces-section-title mb-1">Change Role Access</h4>
            <p class="text-body-secondary mb-0">View QAMS with the permissions of another account.</p>
        </div>
        @if ($isImpersonating)
            <form method="POST" action="{{ route('access.stop') }}">
                @csrf
                <button type="submit" class="btn btn-outline-primary">Return to administrator</button>
            </form>
        @endif
    </div>

    @if ($isImpersonating)
        <div class="alert alert-warning" role="status">You are viewing the app as {{ auth()->user()->name }}. Account changes made in this session will use that account.</div>
    @endif

    <section class="card">
        <div class="card-header">
            <h5 class="card-title mb-1">Select an account</h5>
            <p class="text-body-secondary small mb-0">Switching only changes your current session. It does not change account roles or stored data.</p>
        </div>
        <div class="card-body pt-0">
            <form method="GET" action="{{ route('access.switcher') }}" class="mb-3">
                <label for="account-search" class="form-label">Search accounts</label>
                <div class="input-group">
                    <input id="account-search" name="search" value="{{ $search }}" class="form-control" type="search" placeholder="Name or email">
                    <button class="btn btn-primary" type="submit">Search</button>
                </div>
            </form>
            <div class="table-responsive">
                <table class="table align-middle mb-0">
                    <thead><tr><th scope="col">Account</th><th scope="col">Email</th><th scope="col" class="text-end">Action</th></tr></thead>
                    <tbody>
                        @forelse ($accounts as $account)
                            <tr>
                                <th scope="row">{{ $account->name }}</th>
                                <td>{{ $account->email }}</td>
                                <td class="text-end">
                                    @if (auth()->id() === $account->id)
                                        <span class="badge bg-label-secondary">Current account</span>
                                    @else
                                        <form method="POST" action="{{ route('access.switch', $account) }}">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-primary">View as this account</button>
                                        </form>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="3" class="text-body-secondary">No accounts found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if ($accounts->hasPages())
                <div class="pt-3">{{ $accounts->links('pagination::bootstrap-5') }}</div>
            @endif
        </div>
    </section>
@endsection
